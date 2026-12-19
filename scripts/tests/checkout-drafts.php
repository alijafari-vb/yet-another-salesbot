<?php

declare(strict_types=1);

use Faoxima\Core\Cron\Schedules;
use Faoxima\Cron\Services\PaymentExpirer;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\Schema;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function requireDraft(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$pdo->exec(Schema::tableDdl());
$pdo->exec("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,created_at,updated_at)
    VALUES ('legacy','42','getconfigafterpay','getconfigafterpay|same',1000,1,1)");
$legacy = Checkout::fetch($pdo, 'legacy', '42');
requireDraft($legacy !== null, 'The legacy checkout is readable');
requireDraft(class_exists(CheckoutDrafts::class), 'Seller-scoped drafts are required before enabling a second seller');

$now = 1700000000;
requireDraft(CheckoutDrafts::expireDue($pdo, $now) === 0, 'Legacy installs without the draft table continue to run');
$pdo->exec(CheckoutDrafts::tableDdl());

$reference = 'same-native-reference';
$operation = 'getconfigafterpay|same';
$first = CheckoutDrafts::open($pdo, 21, '42', $reference, $operation, 1000, $now);
$second = CheckoutDrafts::open($pdo, 22, '42', $reference, $operation, 2000, $now);
$otherCustomer = CheckoutDrafts::open($pdo, 21, '43', $reference, $operation, 3000, $now + 10);
requireDraft($first !== null && $second !== null && $otherCustomer !== null, 'An external reference can occur in two stores and two customer scopes');
$firstId = (int) $first['id'];
$secondId = (int) $second['id'];
requireDraft($firstId !== $secondId && $firstId !== (int) $otherCustomer['id'], 'Each draft has a separate durable ID');
requireDraft(CheckoutDrafts::find($pdo, 22, '42', $firstId) === null
    && CheckoutDrafts::find($pdo, 21, '43', $firstId) === null
    && CheckoutDrafts::find($pdo, 21, '42', $firstId) === $first,
    'Reading a known draft ID requires both the seller and the customer');

$replay = CheckoutDrafts::open($pdo, 21, '42', $reference, $operation, 1000, $now + 10);
requireDraft($replay === $first && CheckoutDrafts::open($pdo, 21, '42', $reference, $operation, 999, $now) === null
    && CheckoutDrafts::open($pdo, 21, '42', $reference, 'getconfigafterpay|different', 1000, $now) === null,
    'Replay preserves the amount, target and expiry, and conflicts cannot replace the original draft');
$deadline = (int) $first['expires_at'];
$pdo->beginTransaction();
requireDraft(CheckoutDrafts::lockActive($pdo, 22, '42', $firstId, $now) === null
    && CheckoutDrafts::lockActive($pdo, 21, '43', $firstId, $now) === null
    && CheckoutDrafts::lockActive($pdo, 21, '42', $firstId, $deadline - 1) === $first
    && CheckoutDrafts::lockActive($pdo, 21, '42', $firstId, $deadline) === null,
    'A lock enforces both owners and refuses a draft at its deadline before the worker runs');
$pdo->commit();

requireDraft(!CheckoutDrafts::expire($pdo, 22, $firstId, $deadline), 'A queued expiry with the wrong seller is ignored');
requireDraft(CheckoutDrafts::find($pdo, 21, '42', $firstId)['expired_at'] === null, 'A misrouted job leaves the draft unchanged');
requireDraft(CheckoutDrafts::expireDue($pdo, $deadline - 1) === 0, 'The worker does not expire drafts early');
requireDraft(Schedules::rx_cron_job_work_available('payment_expire', $pdo) === true,
    'The existing payment-expire scheduler wakes for due drafts');
requireDraft(CheckoutDrafts::expireDue($pdo, $deadline) === 2 && CheckoutDrafts::expireDue($pdo, $deadline) === 0,
    'The cron service expires precisely the two due drafts, and rerunning is harmless');
requireDraft((int) CheckoutDrafts::find($pdo, 21, '42', $firstId)['expired_at'] === $deadline
    && (int) CheckoutDrafts::find($pdo, 22, '42', $secondId)['expired_at'] === $deadline
    && CheckoutDrafts::find($pdo, 21, '43', (int) $otherCustomer['id'])['expired_at'] === null,
    'The worker preserves the draft created later');
$pdo->exec(CheckoutDrafts::tableDdl());
$expiredReplay = CheckoutDrafts::open($pdo, 21, '42', $reference, $operation, 1000, $deadline + 1);
requireDraft((int) $expiredReplay['expired_at'] === $deadline, 'Installer replay and same-reference retries cannot reopen a draft');
$pdo->exec("CREATE TABLE cron_runtime_state (job_key VARCHAR(255) PRIMARY KEY,last_run BIGINT UNSIGNED NOT NULL,
    unit VARCHAR(20) NOT NULL,value INT UNSIGNED NOT NULL,enabled TINYINT NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE Payment_report (
    id INT PRIMARY KEY, id_order VARCHAR(40), id_user VARCHAR(200), id_invoice VARCHAR(200),
    Payment_Method VARCHAR(20), price INT, time VARCHAR(24), message_id INT, payment_Status VARCHAR(20),
    crypto_currency VARCHAR(10), atlaspay_gateway_mode VARCHAR(20), payment_processing_version INT,
    atlaspay_local_state VARCHAR(20), tronado_local_state VARCHAR(20), tonpay_gateway_mode VARCHAR(20),
    dec_not_confirmed VARCHAR(40), at_updated VARCHAR(24), report_message_id INT, private_receipt_targets TEXT
) ENGINE=InnoDB DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO Payment_report (id,id_order,id_user,id_invoice,Payment_Method,time,payment_Status)
    VALUES (1,'old-payment','42','getconfigafterpay|same','rialit','2000/01/01 00:00:00','Unpaid')");
(new PaymentExpirer($pdo))->run();
requireDraft(CheckoutDrafts::find($pdo, 21, '43', (int) $otherCustomer['id'])['expired_at'] !== null
    && $pdo->query('SELECT payment_Status FROM Payment_report WHERE id=1')->fetchColumn() === 'Unpaid',
    'Running the actual cron service expires due drafts without applying their expiry to a legacy payment');
requireDraft(Checkout::fetch($pdo, (string) $firstId, '42') === null && Checkout::fetch($pdo, 'legacy', '42') === $legacy,
    'Seller drafts never become eligible for existing checkout and old orders retain their behavior');

echo "2.1 checkout drafts: seller and customer scope, idempotency, cron isolation and legacy compatibility passed.\n";
