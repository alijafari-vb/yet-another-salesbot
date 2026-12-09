<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\Schema;

$root = dirname(__DIR__, 2);
require_once $root . '/src/bootstrap.php';

// table.php gives configured credentials precedence over the runner environment.
$config = (string) file_get_contents($root . '/config.php');
foreach (['dbname', 'usernamedb', 'passworddb', 'dbhost'] as $setting) {
    $pattern = '/^\h*\$' . $setting . '\h*=([^\r\n]*);\h*$/m';
    if (preg_match_all($pattern, $config, $matches) !== 1 || trim($matches[1][0]) !== "''") {
        throw new RuntimeException('Run this fixture from a checkout with unconfigured database credentials.');
    }
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
if (!preg_match('/\Amysql:host=([a-z0-9.-]+);dbname=(faoxima_core_002_[a-z0-9_]+);charset=utf8mb4\z/i', $dsn, $connection)) {
    throw new RuntimeException('Use a disposable, empty faoxima_core_002_* database over the default MySQL port.');
}
[, $host, $database] = $connection;
$user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$password = (string) getenv('FAOXIMA_TEST_DB_PASSWORD');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$pdo = new PDO($dsn, $user, $password, $options);
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The migration fixture requires an empty database.');
}
echo 'CORE-002 fixtures on PHP ', PHP_VERSION, ' / ', $pdo->query('SELECT VERSION()')->fetchColumn(), PHP_EOL;

$failures = [];
$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) {
        $failures[] = $label;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

function migrate(string $host, string $database, string $user, string $password): array
{
    $root = dirname(__DIR__, 2);
    // Keep the real runner and SQL. Refuse external HTTP, including the legacy webhook call.
    $env = array_replace(getenv(), [
        'DB_HOST' => $host, 'DB_NAME' => $database, 'DB_USER' => $user, 'DB_PASS' => $password,
        'RX_INSTALL_ROOT' => $root, 'RX_INSTALL_RUNNER_KEY' => bin2hex(random_bytes(24)),
        'https_proxy' => 'http://127.0.0.1:1', 'HTTPS_PROXY' => 'http://127.0.0.1:1',
        'http_proxy' => 'http://127.0.0.1:1', 'no_proxy' => '', 'NO_PROXY' => '',
    ]);
    $log = tmpfile();
    if ($log === false) {
        throw new RuntimeException('Cannot open runner fixture log.');
    }
    try {
        $runner = proc_open([PHP_BINARY, $root . '/installer/includes/migration_runner.php'],
            [1 => $log, 2 => $log], $pipes, $root, $env);
        if (!is_resource($runner)) {
            throw new RuntimeException('Cannot start the installer migration runner.');
        }
        $exit = proc_close($runner);
        rewind($log);
        $output = (string) stream_get_contents($log);
        if (!preg_match('/^RX_INSTALL_RESULT:([A-Za-z0-9+\/=]+)$/m', $output, $matched)) {
            throw new RuntimeException('Missing migration runner result: ' . substr($output, -2500));
        }
        return [$exit, json_decode(base64_decode($matched[1], true), true, 512, JSON_THROW_ON_ERROR)];
    } finally {
        fclose($log);
    }
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return $stmt->fetchColumn() !== false;
}

function checkoutRows(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM checkout_order ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

[$exit, $result] = migrate($host, $database, $user, $password);
check($exit === 0 && $result['ok'] === true, 'Fresh installer migration succeeds in one pass');
check(columnExists($pdo, 'invoice', 'pricing_snapshot'), 'Fresh database has invoice.pricing_snapshot on first success');

$pdo->exec("INSERT INTO checkout_order
    (checkout_id, id_user, operation, op_key, final_price, wallet_amount, external_amount, status,
     reservation_state, reservation_expires_at, wallet_state, settle_order_id, expires_at, created_at, updated_at)
    VALUES
    ('pending', '10', 'purchase', 'p1', 120, 20, 100, 'awaiting_choice', 'none', NULL, 'none', NULL, 2000000000, 1700000000, 1700000000),
    ('reserved', '10', 'purchase', 'p2', 120, 20, 100, 'awaiting_payment', 'reserved', 2000000000, 'none', NULL, 2000000000, 1700000000, 1700000000),
    ('captured', '10', 'purchase', 'p3', 120, 20, 100, 'completed', 'captured', 2000000000, 'debited', 'paid-1', 2000000000, 1700000000, 1700000000),
    ('released', '10', 'purchase', 'p4', 120, 20, 100, 'cancelled', 'released', NULL, 'none', NULL, 1700000050, 1700000000, 1700000000),
    ('expired', '10', 'purchase', 'p5', 120, 20, 100, 'awaiting_payment', 'reserved', 1700000050, 'none', NULL, 1700000050, 1700000000, 1700000000)");
$rows = checkoutRows($pdo);
if (columnExists($pdo, 'invoice', 'pricing_snapshot')) {
    $pdo->exec('ALTER TABLE invoice DROP COLUMN pricing_snapshot');
}
$pdo->exec("INSERT INTO invoice (id_invoice, notifctions, price_product) VALUES ('old-invoice', '{}', '120')");
$pdo->exec('ALTER TABLE checkout_order DROP INDEX idx_ck_user_res');
[$exit, $result] = migrate($host, $database, $user, $password);
check($exit === 0 && $result['ok'] === true && columnExists($pdo, 'invoice', 'pricing_snapshot'),
    'Upgrade adds invoice.pricing_snapshot to the existing invoice table');
$invoice = $pdo->query("SELECT price_product, pricing_snapshot FROM invoice WHERE id_invoice = 'old-invoice'")->fetch(PDO::FETCH_ASSOC);
check($invoice === ['price_product' => '120', 'pricing_snapshot' => null], 'Upgrade preserves existing invoice data and leaves the new snapshot null');
$pdo->exec("UPDATE invoice SET pricing_snapshot = '{\"price\":120}' WHERE id_invoice = 'old-invoice'");
$index = $pdo->query("SHOW INDEX FROM checkout_order WHERE Key_name = 'idx_ck_user_res'")->fetchAll(PDO::FETCH_ASSOC);
check(array_column($index, 'Column_name') === ['id_user', 'reservation_state'], 'Upgrade creates the missing reservation index');
check(checkoutRows($pdo) === $rows, 'Installer upgrade preserves every checkout field, including active and expired reservations');
[$exit, $result] = migrate($host, $database, $user, $password);
check($exit === 0 && $result['ok'] === true && checkoutRows($pdo) === $rows, 'Repeated installer initialization preserves identical checkout rows');
check($pdo->query("SELECT pricing_snapshot FROM invoice WHERE id_invoice = 'old-invoice'")->fetchColumn() === '{"price":120}',
    'Repeated installer initialization preserves persisted pricing snapshots');

// Restore fixture values on the unfixed base so the lazy path is independently tested.
$pdo->exec("UPDATE checkout_order SET reservation_state = 'reserved', reservation_expires_at = CASE checkout_id
    WHEN 'reserved' THEN 2000000000 ELSE 1700000050 END WHERE checkout_id IN ('reserved', 'expired')");
check(Schema::ensureSchema($pdo), 'Complete checkout schema is ready at runtime');
check(checkoutRows($pdo) === $rows, 'Runtime initialization preserves every checkout field');
check(Schema::ensureSchema($pdo) && checkoutRows($pdo) === $rows, 'Repeated runtime readiness preserves identical checkout rows');

$pdo->exec('ALTER TABLE checkout_order DROP COLUMN resolution');
$pdo->exec('CREATE TEMPORARY TABLE core002_tx_marker (id INT) ENGINE=InnoDB');
$pdo->beginTransaction();
$pdo->exec('INSERT INTO core002_tx_marker VALUES (1)');
check(!Schema::ensureSchema($pdo), 'Previously ready connection fails closed on a missing column inside a transaction');
check($pdo->inTransaction() && !columnExists($pdo, 'checkout_order', 'resolution'), 'Runtime readiness issues no DDL inside a transaction');
if ($pdo->inTransaction()) {
    $pdo->rollBack();
}
check((int) $pdo->query('SELECT COUNT(*) FROM core002_tx_marker')->fetchColumn() === 0, 'Caller rollback undoes its insert');

$limitedUser = 'core002_' . bin2hex(random_bytes(6));
$limitedPassword = bin2hex(random_bytes(16));
$account = $pdo->quote($limitedUser) . "@'%'";
$pdo->exec("CREATE USER $account IDENTIFIED BY " . $pdo->quote($limitedPassword));
try {
    $pdo->exec("GRANT SELECT ON `$database`.checkout_order TO $account");
    $limited = new PDO($dsn, $limitedUser, $limitedPassword, $options);
    check(!Schema::ensureSchema($limited) && !columnExists($pdo, 'checkout_order', 'resolution'),
        'A different connection without ALTER privileges cannot report incomplete schema ready');
} finally {
    unset($limited);
    $pdo->exec("DROP USER $account");
}
check(Schema::ensureSchema($pdo) && columnExists($pdo, 'checkout_order', 'resolution'),
    'The same connection can retry readiness and repair a missing supported column outside its transaction');

$pdo->beginTransaction();
check(Schema::ensureSchema($pdo) && $pdo->inTransaction(), 'A complete checkout schema can be verified within the caller transaction');
$pdo->rollBack();

$otherDatabase = $database . '_alt';
$pdo->exec("CREATE DATABASE `$otherDatabase`");
try {
    $pdo->exec("USE `$otherDatabase`");
    $pdo->beginTransaction();
    check(!Schema::ensureSchema($pdo) && $pdo->inTransaction() && !columnExists($pdo, 'checkout_order', 'id'),
        'Switching databases on a ready connection cannot mask a missing checkout table or create it inside a transaction');
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    check(Schema::ensureSchema($pdo) && columnExists($pdo, 'checkout_order', 'id') && checkoutRows($pdo) === [],
        'Runtime initializes the selected empty database outside a transaction');
} finally {
    $pdo->exec("USE `$database`");
    $pdo->exec("DROP DATABASE `$otherDatabase`");
}

$reservationIndex = "SHOW INDEX FROM checkout_order WHERE Key_name = 'idx_ck_user_res'";
if ($pdo->query($reservationIndex)->fetchColumn() !== false) {
    $pdo->exec('ALTER TABLE checkout_order DROP INDEX idx_ck_user_res');
}
$pdo->exec('ALTER TABLE checkout_order ADD INDEX idx_ck_user_res (reservation_state, id_user)');
check(!Schema::ensureSchema($pdo), 'A reservation index in the wrong column order does not satisfy readiness');
$pdo->exec('ALTER TABLE checkout_order DROP INDEX idx_ck_user_res');
$pdo->beginTransaction();
check(!Schema::ensureSchema($pdo) && $pdo->inTransaction(), 'A missing reservation index cannot be created inside a transaction');
if ($pdo->inTransaction()) {
    $pdo->rollBack();
}
check(Schema::ensureSchema($pdo), 'Missing reservation index can be repaired outside the transaction');
$pdo->exec('ALTER TABLE checkout_order MODIFY reservation_expires_at INT NULL');
check(!Schema::ensureSchema($pdo), 'A signed reservation expiry does not satisfy readiness');

$pdo->exec('ALTER TABLE invoice MODIFY pricing_snapshot VARCHAR(100) NULL');
[$exit, $result] = migrate($host, $database, $user, $password);
check($exit !== 0 && $result['ok'] === false && str_contains((string) $result['message'], 'invoice.pricing_snapshot'),
    'Installer runner reports failure for an incompatible pricing_snapshot definition');
$pdo->exec('ALTER TABLE invoice MODIFY pricing_snapshot TEXT NULL');

$pdo->exec('ALTER TABLE checkout_order DROP COLUMN reservation_expires_at');
[$exit, $result] = migrate($host, $database, $user, $password);
check($exit !== 0 && $result['ok'] === false && str_contains((string) $result['message'], 'checkout_order'),
    'Installer runner reports failure for a missing required checkout column');

if ($failures !== []) {
    throw new RuntimeException(count($failures) . ' migration readiness checks failed.');
}
echo "CORE-002 migration readiness, reservation preservation and rollback passed ($checks checks).\n";
