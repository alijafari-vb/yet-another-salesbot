<?php

declare(strict_types=1);

use Faoxima\Admin\Security\LoginAttempts;
use Faoxima\Services\Subscriptions\InvoiceDeletion;
use Faoxima\Services\Subscriptions\RelocationPolicy;
use Faoxima\Services\Subscriptions\TrafficTrend;
use Faoxima\Telegram\Runtime\WebhookDelivery;
use Faoxima\Wallet\Balance\Balances;
use Faoxima\Wallet\Ledger\Ledger;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function expect(bool $value, string $what): void
{
    if (!$value) {
        throw new RuntimeException($what);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT)");
$pdo->exec("INSERT INTO user VALUES ('10', 1000), ('20', 800), ('30', 75), ('40', 0)");
$pdo->exec("CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TEMPORARY TABLE wallet_ledger (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10),
    amount BIGINT, balance_after BIGINT, category VARCHAR(30), description VARCHAR(500), id_order VARCHAR(64),
    ref_table VARCHAR(50), ref_id VARCHAR(100))");
$ref = 'abababababababababababababababab';
expect(Ledger::adjustByAdmin($pdo, '10', '99', 'debit', 125, 'Fixture', $ref), 'Adjustment was applied');
expect(!Ledger::adjustByAdmin($pdo, '10', '99', 'debit', 125, 'Fixture', $ref), 'Retry must replay');
expect((int) $pdo->query("SELECT Balance FROM user WHERE id = '10'")->fetchColumn() === 875, 'Replay must not mutate balance');

$debtRef = str_repeat('2', 32);
expect(Ledger::adjustByAdmin($pdo, '30', '99', 'debit', 100, 'Debt fixture', $debtRef), 'The administrator can debit more than the positive balance');
expect(!Ledger::adjustByAdmin($pdo, '30', '99', 'debit', 100, 'Debt fixture', $debtRef)
    && (int) Balances::read($pdo, '30') === -25, 'A replay does not add the same debt twice');
$entry = $pdo->query("SELECT amount, balance_after, category, description, ref_id FROM wallet_ledger WHERE id_order = '$debtRef'")->fetch(PDO::FETCH_ASSOC);
expect((int) $entry['amount'] === 100 && (int) $entry['balance_after'] === -25
    && $entry['category'] === 'admin_debit' && $entry['description'] === 'Debt fixture' && $entry['ref_id'] === '99',
    'The ledger tracks the full debit, negative balance, reason and administrator');
expect(Ledger::adjustByAdmin($pdo, '30', '99', 'debit', 20, 'Increase debt', str_repeat('3', 32))
    && (int) Balances::read($pdo, '30') === -45, 'Further debits increase existing debt');
expect(Ledger::adjustByAdmin($pdo, '30', '99', 'credit', 10, 'Repay debt', str_repeat('4', 32))
    && (int) Balances::read($pdo, '30') === -35, 'An admin credit reduces existing debt');
expect(Ledger::adjustByAdmin($pdo, '40', '99', 'debit', 1, 'Starting from zero', str_repeat('5', 32))
    && (int) Balances::read($pdo, '40') === -1, 'Administrative debits work at zero');
expect(!Balances::charge($pdo, '40', 1)['ok'] && !Balances::charge($pdo, '20', 801)['ok']
    && (int) Balances::read($pdo, '20') === 800, 'Regular wallet charges retain their balance guard');

$sqlMode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$pdo->exec("SET SESSION sql_mode = ''");
try {
    Ledger::adjustByAdmin($pdo, '40', '99', 'debit', 2147483648, 'Overflow fixture', str_repeat('6', 32));
    throw new LogicException('Out-of-range adjustment unexpectedly succeeded');
} catch (RuntimeException $error) {
    expect($error->getMessage() === 'balance_out_of_range', 'The adjustment rejects a database-clamped balance');
} finally {
    $pdo->prepare('SET SESSION sql_mode = ?')->execute([$sqlMode]);
}
expect((int) Balances::read($pdo, '40') === -1 && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_user = '40'")->fetchColumn() === 1,
    'Overflow is rejected without changing the balance or creating a ledger row');

$pdo->exec("CREATE TEMPORARY TABLE Payment_report (id INT PRIMARY KEY, id_user VARCHAR(40), id_order VARCHAR(64), price INT,
    payment_Status VARCHAR(30), direct_payment_done INT, id_invoice VARCHAR(200))");
$pdo->exec("CREATE TEMPORARY TABLE payment_fulfillment (id_order VARCHAR(64), state VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(64) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(64), Status VARCHAR(30),
    price_product INT, uuid TEXT, user_info TEXT)");
$pdo->exec("CREATE TEMPORARY TABLE service_other (id INT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(64), type VARCHAR(30),
    status VARCHAR(30), value TEXT, price INT)");
$pdo->exec("CREATE TEMPORARY TABLE cancel_service (id INT PRIMARY KEY, id_user VARCHAR(40), id_invoice VARCHAR(64), status VARCHAR(30))");
$pdo->exec("INSERT INTO invoice VALUES ('live', '10', 'paid-account', 'active', 90, 'fixture-link', '{}'),
    ('abandoned', '10', 'abandoned-account', 'unpaid', 90, NULL, '{}'),
    ('foreign', '20', 'foreign-account', 'unpaid', 90, NULL, '{}')");
$pdo->exec("INSERT INTO service_other VALUES (123, '10', 'paid-account', 'change_location', 'review', '{\"invoice_id\":\"live\"}', 90)");
expect(InvoiceDeletion::selected($pdo, ['live', 'abandoned', 'foreign'], '10') === 1, 'Only the owner’s unfulfilled draft can be deleted');
expect((int) $pdo->query("SELECT COUNT(*) FROM invoice")->fetchColumn() === 2, 'Live and foreign orders survive');

$pdo->exec("ALTER TABLE wallet_ledger ADD CONSTRAINT reject_fixture_credit CHECK (id_user <> '10' OR direction <> 'credit')");
try {
    Ledger::adjustByAdmin($pdo, '10', '99', 'credit', 125, 'Fixture', str_repeat('1', 32));
    throw new LogicException('Ledger write unexpectedly succeeded');
} catch (RuntimeException $error) {
    expect($error->getMessage() === 'adjustment_failed', 'Ledger failure is recognized');
}
expect((int) $pdo->query("SELECT Balance FROM user WHERE id = '10'")->fetchColumn() === 875, 'Ledger failure rolls the balance back');
$pdo->exec("ALTER TABLE wallet_ledger ADD CONSTRAINT reject_fixture_debt CHECK (balance_after >= -50)");
try {
    Ledger::adjustByAdmin($pdo, '30', '99', 'debit', 20, 'Rejected debt fixture', str_repeat('7', 32));
    throw new LogicException('Ledger debt check unexpectedly succeeded');
} catch (RuntimeException $error) {
    expect($error->getMessage() === 'adjustment_failed', 'A failed debt ledger write is recognized');
}
expect((int) Balances::read($pdo, '30') === -35, 'A failed ledger write also rolls back the debt');

$pdo->exec("CREATE TEMPORARY TABLE admin_login_attempt (client_key CHAR(64), window_started INT, attempts SMALLINT, PRIMARY KEY (client_key, window_started))");
for ($n = 0; $n < 12; $n++) {
    expect(LoginAttempts::admit($pdo, '192.0.2.10', 1000), 'Login attempt inside the defined window');
}
expect(!LoginAttempts::admit($pdo, '192.0.2.10', 1000), 'Login limit holds for the rest of the window');
expect(LoginAttempts::admit($pdo, '192.0.2.11', 1000) && LoginAttempts::admit($pdo, '192.0.2.10', 1800), 'Clients and windows are isolated');

$pdo->exec('CREATE TEMPORARY TABLE processed_updates (update_id BIGINT PRIMARY KEY, processed_at INT)');
$lock = WebhookDelivery::begin($pdo, '101');
expect(is_string($lock), 'New update is locked');
WebhookDelivery::release($pdo, $lock);
$lock = WebhookDelivery::begin($pdo, '101');
expect(is_string($lock), 'An interrupted update is retryable');
WebhookDelivery::complete($pdo, '101');
WebhookDelivery::release($pdo, $lock);
expect(WebhookDelivery::begin($pdo, '101') === null, 'A completed update deduplicates');

$source = ['name_panel' => 'old', 'url_panel' => 'https://old.example', 'type' => 'rebecca'];
$target = ['name_panel' => 'new', 'url_panel' => 'https://new.example', 'status' => 'active', 'agent' => 'all', 'priceChangeloc' => 2500];
$customer = ['id' => '10', 'agent' => 'f', 'pricediscount' => 20, 'limitchangeloc' => 1];
expect(RelocationPolicy::allows($source, $target, $customer, false), 'Eligible destination is available');
expect(!RelocationPolicy::allows($source, ['hide_user' => '["10"]'] + $target, $customer, false), 'Hidden destination is unavailable');
expect(RelocationPolicy::quote([], $customer, $target)['price'] === 2000, 'Disabled quota does not change the configured price');
expect(RelocationPolicy::quote(['statuslimitchangeloc' => 1, 'limitnumber' => '{"all":5,"free":2}'], $customer, $target)['price'] === 0,
    'A remaining free move has zero cost');

$base = 1700000000;
$data = ['status' => 'active', 'used_traffic' => 100, 'data_limit' => 1000, 'expire' => $base + 86400];
$first = TrafficTrend::sample($data, [], $base);
$second = TrafficTrend::sample(['used_traffic' => 400] + $data, ['traffic_sample' => $first], $base + 21600);
expect($second['estimated_at'] === $base + 64800, 'Forecast is based on usage rate and remaining traffic');
$reset = TrafficTrend::sample(['used_traffic' => 5] + $data, ['traffic_sample' => $second], $base + 22000);
expect($reset['estimated_at'] === null, 'A counter reset invalidates the forecast');

echo "Invoice protection, atomic wallet, login, webhook receipt, relocation policy and usage forecast passed.\n";
