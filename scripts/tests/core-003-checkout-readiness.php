<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Orders\Checkout\Schema;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
if (!preg_match('/\Amysql:host=[a-z0-9.-]+;dbname=faoxima_core_003_[a-z0-9_]+;charset=utf8mb4\z/i', $dsn)) {
    throw new RuntimeException('Use an empty disposable faoxima_core_003_* database.');
}
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The checkout readiness fixture requires an empty database.');
}
echo 'CORE-003 fixtures on PHP ', PHP_VERSION, ' / ', $pdo->query('SELECT VERSION()')->fetchColumn(), PHP_EOL;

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

function expectUnavailable($pdo, string $message, string $label): void
{
    $entered = false;
    $error = null;
    try {
        Checkout::tx($pdo, static function (PDO $db) use (&$entered): void {
            $entered = true;
            $db->exec("UPDATE `user` SET Balance = Balance - 25 WHERE id = '41'");
        });
    } catch (RuntimeException $exception) {
        $error = $exception->getMessage();
    }
    check(!$entered && $error === $message, $label);
}

function balance(PDO $pdo): int
{
    return (int) $pdo->query("SELECT Balance FROM `user` WHERE id = '41'")->fetchColumn();
}

function checkoutColumnExists(PDO $pdo, string $column): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checkout_order' AND COLUMN_NAME = ?");
    $stmt->execute([$column]);
    return $stmt->fetchColumn() !== false;
}

$pdo->exec('CREATE TABLE `user` (id VARCHAR(30) PRIMARY KEY, Balance BIGINT NOT NULL) ENGINE=InnoDB');
$pdo->exec("INSERT INTO `user` VALUES ('41', 100)");
expectUnavailable(null, 'pdo_unavailable', 'Invalid PDO fails with the existing exception before the callback');

$pdo->beginTransaction();
$pdo->exec("UPDATE `user` SET Balance = 101 WHERE id = '41'");
expectUnavailable($pdo, 'checkout_schema_unavailable', 'Missing table in a caller transaction prevents callback entry');
check($pdo->inTransaction() && !checkoutColumnExists($pdo, 'id') && balance($pdo) === 101,
    'Missing-table rejection preserves the caller transaction, its data and the missing schema');
$pdo->rollBack();
check(balance($pdo) === 100, 'Caller still controls rollback after missing-table rejection');

$returned = Checkout::tx($pdo, static function (PDO $db) use ($pdo): array {
    $db->exec("UPDATE `user` SET Balance = 105 WHERE id = '41'");
    return [$db === $pdo, $db->inTransaction()];
});
check($returned === [true, true] && !$pdo->inTransaction() && balance($pdo) === 105 && checkoutColumnExists($pdo, 'id'),
    'Own transaction bootstraps checkout before entry, passes the same PDO and commits its callback');

$failure = new LogicException('checkout-fixture-callback');
$caught = null;
try {
    Checkout::tx($pdo, static function (PDO $db) use ($failure): void {
        $db->exec("UPDATE `user` SET Balance = 999 WHERE id = '41'");
        throw $failure;
    });
} catch (LogicException $exception) {
    $caught = $exception;
}
check($caught === $failure && !$pdo->inTransaction() && balance($pdo) === 105,
    'Own transaction rolls back and rethrows the original callback exception');

$pdo->exec('ALTER TABLE checkout_order DROP COLUMN resolution');
$pdo->beginTransaction();
$pdo->exec("UPDATE `user` SET Balance = 106 WHERE id = '41'");
expectUnavailable($pdo, 'checkout_schema_unavailable', 'Missing required column in a caller transaction prevents callback entry');
check($pdo->inTransaction() && !checkoutColumnExists($pdo, 'resolution') && balance($pdo) === 106,
    'Incomplete schema rejection neither repairs schema nor completes the transaction');
$pdo->rollBack();

check(Checkout::tx($pdo, static fn (PDO $db): bool => $db->inTransaction()) && checkoutColumnExists($pdo, 'resolution'),
    'Retry outside the caller transaction repairs the additive column before the callback');

$pdo->beginTransaction();
check(Checkout::tx($pdo, static function (PDO $db): string {
    $db->exec("UPDATE `user` SET Balance = 107 WHERE id = '41'");
    return 'caller-owned result';
}) === 'caller-owned result' && $pdo->inTransaction() && balance($pdo) === 107,
    'Ready caller-owned transaction returns callback value without committing');
$caught = null;
try {
    Checkout::tx($pdo, static function (PDO $db) use ($failure): void {
        $db->exec("UPDATE `user` SET Balance = 108 WHERE id = '41'");
        throw $failure;
    });
} catch (LogicException $exception) {
    $caught = $exception;
}
check($caught === $failure && $pdo->inTransaction() && balance($pdo) === 108,
    'Ready caller-owned transaction preserves the callback exception and pending writes');
$pdo->rollBack();
check(balance($pdo) === 105, 'Caller can roll back all writes in a ready caller-owned transaction');

$pdo->exec("INSERT INTO checkout_order (checkout_id, id_user, operation, op_key, final_price,
    wallet_amount, external_amount, expires_at, created_at, updated_at)
    VALUES ('checkout-fixture', '41', 'getextenduser', 'renew|fixture', 150, 25, 125, 0, 1, 1)");
$pdo->exec('ALTER TABLE checkout_order DROP INDEX idx_ck_user_res,
    ADD INDEX idx_ck_user_res (reservation_state, id_user)');
expectUnavailable($pdo, 'checkout_schema_unavailable', 'Wrong reservation index blocks a new checkout transaction');
check(!$pdo->inTransaction() && balance($pdo) === 105, 'Wrong schema does not start a transaction or change funds');

$pdo->beginTransaction();
expectUnavailable($pdo, 'checkout_schema_unavailable', 'Wrong reservation index blocks entry to a caller transaction');
check($pdo->inTransaction() && balance($pdo) === 105, 'Wrong schema does not change caller ownership or funds');
$pdo->rollBack();

$readCheckout = "SELECT wallet_choice, wallet_amount, external_amount FROM checkout_order WHERE checkout_id = 'checkout-fixture'";
$before = $pdo->query($readCheckout)->fetch(PDO::FETCH_ASSOC);
check(Checkout::select($pdo, 'checkout-fixture', '41', 'none') === ['ok' => false, 'code' => 'error']
    && $pdo->query($readCheckout)->fetch(PDO::FETCH_ASSOC) === $before,
    'Real checkout caller maps the exception to its existing error response and preserves checkout amounts');

$pdo->exec('ALTER TABLE checkout_order DROP INDEX idx_ck_user_res,
    ADD INDEX idx_ck_user_res (id_user, reservation_state)');
check(Schema::ensureSchema($pdo), 'Corrected reservation index satisfies the real schema guard');
$selected = Checkout::select($pdo, 'checkout-fixture', '41', 'none');
check($selected['ok'] && $selected['code'] === 'selected'
    && (int) $selected['checkout']['wallet_amount'] === 0 && (int) $selected['checkout']['external_amount'] === 150,
    'Real checkout caller continues to select wallet and external amounts on valid schema');

if ($failures !== []) {
    throw new RuntimeException(count($failures) . " of $checks checkout readiness assertions failed.");
}
echo "CORE-003 checkout readiness and transaction ownership passed ($checks assertions).\n";
