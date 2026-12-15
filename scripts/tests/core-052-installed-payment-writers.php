<?php

declare(strict_types=1);

use Faoxima\Cron\Jobs\CroncardJob;
use Faoxima\Cron\Services\CryptoCheck;
use Faoxima\Orders\Checkout\Settlement as CheckoutSettlement;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Recovery;
use Faoxima\Payments\Fulfillment\Settlement;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Settlement\Confirmation;

require_once __DIR__ . '/core-051-installed-payment-bootstrap.php';

const CORE052_DATABASE = 'faoxima_core_052_installed_payment_writers';
const CORE052_TOKEN = '55555555555555555555555555555555';

function core052Report(PDO $pdo, string $order): array
{
    $read = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order=?');
    $read->execute([$order]);
    return $read->fetch(PDO::FETCH_ASSOC);
}

function core052Seed(PDO $pdo, string $order, string $status, string $method = 'sandbox', string $operation = '0|0'): void
{
    $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,price,direct_payment_done,
            Payment_Method,time,at_updated,crypto_currency,crypto_wallet_to,crypto_amount,crypto_tx_hash,crypto_hash_at)
        VALUES (?,'101',?,?,1300,0,?,?,?,'TRX','fixture-recipient',1,?,?)")
        ->execute([$order, $operation, $status, $method, (string) (time() - 600), date('Y/m/d H:i:s', time() - 420), hash('sha256', $order), time() - 1]);
}

function core052Worker(array $login, string $action, string $order, string $root): array
{
    $env = getenv();
    $env['CORE052_WORKER_USER'] = $login[0];
    $env['CORE052_WORKER_PASSWORD'] = $login[1];
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $action, $order, $root], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'php://stderr', 'a'],
    ], $pipes, null, $env);
    core043Check(is_resource($process), 'Start isolated payment writer.');
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($process) === 0, "Writer $action exited successfully.");
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function core052Journal(PDO $pdo, string $order, string $state, string $operation = 'wallet', int $lease = 120): void
{
    $report = core052Report($pdo, $order);
    $pdo->prepare('INSERT INTO payment_fulfillment
        (id_order,payment_report_id,operation_type,state,processing_token,lease_expires_at,attempt_count,created_at,updated_at)
        VALUES (?,?,?,?,?,?,1,?,?)')->execute([$order, $report['id'], $operation, $state, CORE052_TOKEN, time() + $lease, time() - 120, time() - 120]);
}

function core052CardRuntime(string $root): void
{
    $source = dirname(__DIR__, 2);
    foreach (['src/Cron/Jobs', 'src/Cron/Runtime', 'cronbot'] as $dir) {
        mkdir("$root/$dir", 0700, true);
    }
    foreach (['cronbot/_init.php', 'text.json', 'src/Cron/Jobs/CroncardJob.php',
        'src/Cron/Runtime/CronRuntime.php', 'src/Cron/Runtime/TaskState.php', 'src/Cron/Runtime/CronBatches.php'] as $file) {
        copy("$source/$file", "$root/$file");
    }
    // The real cron boot, job and sweep use a seeded PDO and the existing Telegram test double.
    foreach (['config.php', 'botapi.php', 'panels.php', 'function.php', 'keyboard.php', 'jdf.php'] as $file) {
        touch("$root/$file");
    }
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(PHP_SAPI === 'cli'
    && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=' . CORE052_DATABASE . ';charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated CORE-052 loopback database.');
date_default_timezone_set('Asia/Tehran');
define('RX_APP_RUNTIME_LOADED', true);

if (($argv[1] ?? '') === '--worker') {
    [, , $action, $order, $root] = $argv;
    $pdo = core051Db((string) getenv('CORE052_WORKER_USER'), (string) getenv('CORE052_WORKER_PASSWORD'));
    define('REFACTORED_LEGACY_ROOT', $root);
    chdir("$root/cronbot");
    if ($action === 'card') {
        foreach (['CronRuntime', 'TaskState', 'CronBatches'] as $class) {
            require "$root/src/Cron/Runtime/$class.php";
        }
        require "$root/src/Cron/Jobs/CroncardJob.php";
    }
    $report = $action !== 'card' ? core052Report($pdo, $order) : null;
    $crypto = new CryptoCheck($pdo, [], null, $root);
    $pdo->ddl = $pdo->dml = $pdo->statements = 0;
    $start = hrtime(true);
    $result = match ($action) {
        'checkout' => CheckoutSettlement::gateFulfillment($pdo, $report, CORE052_TOKEN)['code'],
        'confirm' => Confirmation::recordPaid($pdo, $pdo, $order)['reason'] ?? 'paid',
        'recover' => Recovery::recover($pdo, $order)['reason'] ?? (Store::fetch($pdo, $order)['state'] ?? 'none'),
        'complete' => Settlement::complete($pdo, $order, CORE052_TOKEN, ['fixture' => true]),
        'crypto' => CryptoCheck::recordVerifiedPayment($pdo, $report, ['ok' => true, 'detail' => ['sender' => 'fixture-sender']]),
        'crypto-review' => $crypto->recoverVerified(),
        'crypto-sweep' => [$crypto->expireStaleUnpaid(), $crypto->expireStaleAwaitingHash(), $crypto->refundStuckPaid(), $crypto->retryStuckServiceCreation()],
        'card' => CroncardJob::run(),
    };
    echo json_encode(['result' => $result, 'ddl' => $pdo->ddl, 'dml' => $pdo->dml, 'statements' => $pdo->statements,
        'milliseconds' => (hrtime(true) - $start) / 1e6], JSON_THROW_ON_ERROR);
    return;
}

$benchmark = ($argv[1] ?? '') === '--benchmark';
$admin = core051Db((string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'));
$root = sys_get_temp_dir() . '/core052-' . bin2hex(random_bytes(6));
$fixture = new Core041RebeccaFixture();
core052CardRuntime($root);
$account = ['core052_' . bin2hex(random_bytes(6)), bin2hex(random_bytes(16))];
$principal = $admin->quote($account[0]) . "@'%'";
$admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($account[1]));
try {
    core050InstallFixture($admin, $fixture->origin);
    $admin->exec("ALTER TABLE Payment_report ADD time VARCHAR(24), ADD bottype VARCHAR(24), ADD message_id BIGINT,
        ADD crypto_currency VARCHAR(20), ADD crypto_network VARCHAR(20), ADD crypto_amount DECIMAL(30,9),
        ADD crypto_wallet_to VARCHAR(255), ADD crypto_tx_hash VARCHAR(100), ADD crypto_hash_at BIGINT,
        ADD crypto_sender_address VARCHAR(255), ADD crypto_last_error TEXT, ADD crypto_check_count INT DEFAULT 0");
    $admin->exec("CREATE TABLE crypto_verified_hashes (tx_hash VARCHAR(255) PRIMARY KEY,currency VARCHAR(20),network VARCHAR(20),
        wallet_to VARCHAR(255),sender_address VARCHAR(255),amount_coin DECIMAL(30,9),amount_irr BIGINT,
        order_id VARCHAR(191),user_id VARCHAR(64),verification_source VARCHAR(40)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $admin->exec("ALTER TABLE setting ADD timeauto_not_verify INT DEFAULT 0, ADD card_verify_status VARCHAR(24)");
    $admin->exec("CREATE TABLE PaySetting (NamePay VARCHAR(60) PRIMARY KEY, ValuePay VARCHAR(190))");
    $admin->exec("INSERT INTO PaySetting VALUES ('trust_mode_active','off'),('Exception_auto_cart','[]'),('autoconfirmcart','onautoconfirm'),('chashbackcart','0')");
    $admin->exec("INSERT INTO topicid VALUES ('paymentreport','')");
    $admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON " . CORE052_DATABASE . ".* TO $principal");
    $limited = core051Db(...$account);
    $GLOBALS['pdo'] = $limited;
    try {
        $limited->exec('CREATE TABLE permission_probe (id INT)');
        throw new RuntimeException('Runtime principal unexpectedly has DDL permission.');
    } catch (PDOException $error) {
        core043Check((int) $error->errorInfo[1] === 1142, 'The SQL server denied runtime CREATE.');
    }

    $tests = [
        'checkout' => ['processing', 'sandbox', 'getconfigafterpay|fixture', 'settled'],
        'confirm' => ['waiting', 'sandbox', '0|0', 'paid'],
        'recover' => ['processing', 'sandbox', '0|0', 'reconciling'],
        'complete' => ['processing', 'sandbox', '0|0', 'completed'],
        'crypto' => ['AwaitingHash', 'arze digital offline', '0|0', true],
        'card' => ['waiting', 'cart to cart', '0|0', null],
    ];
    $seed = static function (string $action, string $order) use ($tests, $admin): void {
        [$status, $method, $operation] = $tests[$action];
        core052Seed($admin, $order, $status, $method, $operation);
        if ($action === 'crypto') {
            $admin->prepare("UPDATE Payment_report SET bottype='fixture-crypto' WHERE id_order=?")->execute([$order]);
        }
        if ($action === 'checkout') {
            core052Journal($admin, $order, 'claimed', 'getconfigafterpay');
            $admin->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,external_amount,status,payment_order_id,created_at,updated_at)
                VALUES (?,'101','getconfigafterpay',?,1300,1300,'confirmed',?,?,?)")
                ->execute([substr(hash('sha256', $order), 0, 16), $operation, $order, time(), time()]);
        } elseif ($action === 'recover') {
            core052Journal($admin, $order, 'applying', lease: -1);
        } elseif ($action === 'complete') {
            core052Journal($admin, $order, 'claimed');
        }
    };
    foreach ($tests as $action => [, , , $expected]) {
        $samples = [];
        for ($i = 0; $i < ($benchmark ? 12 : 1); ++$i) {
            $order = "$action-$i";
            $seed($action, $order);
            $result = core052Worker($account, $action, $order, $root);
            $result['ok'] = $result['result'] === $expected
                && ($action !== 'card' || (int) core052Report($admin, $order)['direct_payment_done'] === 1);
            if (!$benchmark) {
                core043Check($result['ok'] && $result['ddl'] === 0 && $result['dml'] > 0,
                    "Cold DML-only $action reaches the actual paid entry. " . json_encode($result));
            }
            $samples[] = $result;
        }
        $times = array_column($samples, 'milliseconds');
        sort($times);
        $median = ($times[intdiv(count($times) - 1, 2)] + $times[intdiv(count($times), 2)]) / 2;
        printf("CORE-052 %s n=%d success=%d ddl=%d dml=%d statements=%d median_ms=%.2f\n", $action, count($samples),
            array_sum(array_column($samples, 'ok')), array_sum(array_column($samples, 'ddl')),
            array_sum(array_column($samples, 'dml')), array_sum(array_column($samples, 'statements')), $median);
    }
    if ($benchmark) {
        return;
    }

    foreach ($tests as $action => $expected) {
        $seed($action, "$action-drift");
    }
    core052Seed($admin, 'expire-drift', 'Unpaid', 'arze digital offline');
    $admin->exec("UPDATE Payment_report SET time='1700000000' WHERE id_order='expire-drift'");
    core052Seed($admin, 'legacy-refund', 'paid', 'arze digital offline', 'getconfigafterpay|fixture-service-missing');
    $admin->exec("UPDATE Payment_report SET at_updated=DATE_SUB(NOW(), INTERVAL 7 MINUTE) WHERE id_order='legacy-refund'");
    $snapshot = static fn (): array => [
        $admin->query('SELECT * FROM Payment_report ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $admin->query('SELECT * FROM checkout_order ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $admin->query('SELECT id,Balance FROM user ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $admin->query('SELECT * FROM wallet_ledger ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $admin->query('SELECT * FROM crypto_verified_hashes ORDER BY tx_hash')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $eligibilityCases = [
        'refusal' => ['confirmed', 300, 'claimed', false],
        'unknown' => ['confirmed', 999999, 'reconciling', null],
        'exception' => ['cancelled', 300, 'claimed', new RuntimeException('Related fixture data is unavailable.')],
    ];
    foreach ($eligibilityCases as $case => [$status, $wallet, $state, $decision]) {
        $order = "checkout-eligibility-$case";
        $seed('checkout', $order);
        $admin->prepare('UPDATE checkout_order SET status=?, wallet_amount=?, final_price=external_amount+? WHERE payment_order_id=?')
            ->execute([$status, $wallet, $wallet, $order]);
        $admin->prepare('UPDATE payment_fulfillment SET state=? WHERE id_order=?')->execute([$state, $order]);
        $payment = core052Report($admin, $order);
        $record = Store::fetch($admin, $order);
        $before = $snapshot();
        $invocations = [];
        $limited->ddl = $limited->dml = 0;
        $result = CheckoutSettlement::gateFulfillment(
            $limited, $payment, CORE052_TOKEN, purchaseEligibility: static function (
                PDO $pdo, array $current, array $checkout, array $lease, string $phase
            ) use ($limited, $decision, &$invocations): mixed {
                $invocations[] = [$pdo === $limited && $pdo->inTransaction(), $current['id'], $checkout['payment_order_id'], $lease['id'], $phase];
                if ($decision instanceof RuntimeException) {
                    throw $decision;
                }
                return $decision;
            }
        );
        core043Check($invocations === [[true, $payment['id'], $order, $record['id'], $state === 'claimed' ? 'fresh' : 'reconcile']]
            && ($result['action'] ?? '') === 'review' && ($result['code'] ?? '') === 'checkout_purchase_eligibility_unverified'
            && $result['checkout']['payment_order_id'] === $order && !$limited->inTransaction() && $limited->ddl === 0 && $limited->dml === 0
            && $snapshot() === $before && Store::fetch($admin, $order) === $record,
            "Purchase eligibility $case preserves the payment, checkout, lease and ledger.");
    }

    $order = 'checkout-eligibility-accepted';
    $seed('checkout', $order);
    $admin->prepare('UPDATE checkout_order SET wallet_amount=300, final_price=1600 WHERE payment_order_id=?')->execute([$order]);
    $payment = core052Report($admin, $order);
    $balanceBefore = (int) $admin->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn();
    $accept = static fn (PDO $pdo, array $current, array $checkout, array $record, string $phase): bool =>
        $pdo->inTransaction() && $current['id_order'] === $checkout['payment_order_id'] && $phase === 'fresh';
    $first = CheckoutSettlement::gateFulfillment($limited, $payment, CORE052_TOKEN, purchaseEligibility: $accept);
    $replay = CheckoutSettlement::gateFulfillment($limited, $payment, CORE052_TOKEN);
    core043Check(($first['code'] ?? '') === 'settled' && ($replay['code'] ?? '') === 'resumed'
        && (int) $admin->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === $balanceBefore - 300
        && (int) $admin->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_order='checkout-eligibility-accepted'
            AND direction='debit' AND amount=300")->fetchColumn() === 1,
        'An eligible purchase debits exactly once and the original call without a callback still resumes the checkout.');

    // A repeat confirmation can arrive while a paid receipt is still being processed or reviewed.
    foreach (['processing', 'reconciling', 'manual_review'] as $status) {
        $order = 'confirmation-repeat-' . $status;
        core052Seed($admin, $order, 'waiting');
        $claim = Claims::claim($limited, $order);
        core043Check($claim['status'] === 'claimed', 'Start the ordinary receipt fulfillment.');
        if ($status === 'reconciling') {
            Settlement::reconcileLater($limited, $order, $claim['token'], 'fixture_observation_unavailable');
        } elseif ($status === 'manual_review') {
            Settlement::manualReview($limited, $order, $claim['token'], 'fixture_observation_unconfirmed');
        }
        $original = core052Report($admin, $order);
        $journal = Store::fetch($admin, $order);
        $limited->ddl = $limited->dml = 0;
        $replay = Confirmation::recordPaid($limited, $limited, $order);
        core043Check($original['payment_Status'] === $status && $replay['ok'] && !$replay['transitioned']
            && $limited->ddl === 0 && $limited->dml === 0 && core052Report($admin, $order) === $original
            && Store::fetch($admin, $order) === $journal,
            "Repeated confirmation preserves an existing $status report and its journal without another payment transition.");
    }

    $before = $snapshot();
    $admin->exec('RENAME TABLE payment_fulfillment TO fixture_saved_fulfillment');
    $admin->exec('CREATE TABLE payment_fulfillment (id INT PRIMARY KEY) ENGINE=InnoDB');
    foreach ([true, false] as $partial) {
        if (!$partial) {
            $admin->exec('DROP TABLE payment_fulfillment');
        }
        foreach ([...array_keys($tests), 'crypto-review', 'crypto-sweep'] as $action) {
            $order = isset($tests[$action]) ? "$action-drift" : 'crypto-drift';
            $result = core052Worker($account, $action, $order, $root);
            core043Check($result['ddl'] === 0 && $result['dml'] === 0 && $snapshot() === $before,
                "$action leaves the database untouched on absent or incomplete journal. " . json_encode($result));
        }
    }
    core043Check(str_contains((string) file_get_contents("$root/cronbot/error_log"), '[croncard] payment_fulfillment is unavailable'),
        'Actual card cron reaches its installed readiness gate before processing payments.');
    $admin->exec('RENAME TABLE fixture_saved_fulfillment TO payment_fulfillment');
    $admin->exec('ALTER TABLE Payment_report DROP INDEX idx_pr_id_order');
    $archive = core052Report($admin, 'confirm-drift');
    $limited->beginTransaction();
    $limited->exec("UPDATE Payment_report SET dec_not_confirmed='outer transaction' WHERE id_order='confirm-drift'");
    $result = Confirmation::recordPaid($admin, $limited, 'confirm-drift');
    core043Check(($result['reason'] ?? '') === 'schema_unavailable' && $limited->inTransaction()
        && core052Report($limited, 'confirm-drift')['dec_not_confirmed'] === 'outer transaction',
        'Joined confirmation rejects drift on the actual writer before touching the status or caller work.');
    $limited->rollBack();
    core043Check(core052Report($admin, 'confirm-drift') === $archive, 'The caller retains control of rollback.');
    $admin->exec('ALTER TABLE Payment_report ADD INDEX idx_pr_id_order (id_order)');

    $old = Store::fetch($admin, 'recover-0');
    core043Check($old['state'] === 'reconciling' && $old['processing_token'] !== CORE052_TOKEN
        && !Settlement::markApplying($limited, 'recover-0', CORE052_TOKEN)
        && Settlement::complete($limited, 'recover-0', CORE052_TOKEN) === 'not_owner'
        && Store::fetch($admin, 'recover-0') === $old,
        'Recovery hands unknown work to the new lease for observation only. The previous owner cannot apply or complete it.');
    $admin->exec("UPDATE Payment_report SET payment_Status='expire' WHERE id_order='card-drift'");
    $same = $snapshot();
    $replay = core052Worker($account, 'crypto', 'crypto-0', $root);
    $cardReplay = core052Worker($account, 'card', 'card-0', $root);
    core043Check($replay['result'] === false && $replay['dml'] === 0 && $cardReplay['dml'] === 0 && $snapshot() === $same
        && (int) $admin->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_order='card-0' AND direction='credit'")->fetchColumn() === 1,
        'Confirmed crypto evidence and card wallet credits replay without a duplicate. ' . json_encode([$replay, $cardReplay]));
    $admin->prepare("UPDATE payment_fulfillment SET updated_at=?,attempt_count=? WHERE id_order='crypto-0'")
        ->execute([time() - 120, RX_PF_MAX_ATTEMPTS]);
    core052Worker($account, 'crypto-review', 'crypto-0', $root);
    core043Check(core052Report($admin, 'crypto-0')['payment_Status'] === 'manual_review'
        && Store::fetch($admin, 'crypto-0')['state'] === 'manual_review'
        && (int) $admin->query('SELECT COUNT(*) FROM crypto_verified_hashes')->fetchColumn() === 1,
        'Verified recovery preserves one evidence row and moves budget exhaustion to support review.');
    core052Worker($account, 'crypto-sweep', 'legacy-refund', $root);
    $refunded = $snapshot();
    $repeatedSweep = core052Worker($account, 'crypto-sweep', 'legacy-refund', $root);
    core043Check(core052Report($admin, 'expire-drift')['payment_Status'] === 'expire'
        && str_contains((string) core052Report($admin, 'legacy-refund')['dec_not_confirmed'], 'auto-refund')
        && (int) $admin->query("SELECT SUM(amount) FROM wallet_ledger WHERE id_order='legacy-refund' AND category='refund'")->fetchColumn() === 1300
        && $repeatedSweep['dml'] === 0 && $snapshot() === $refunded,
        'Legacy crypto expiry and the known 1,300-toman refund persist once and replay without ledger changes.');
    echo "CORE-052 installed payment writers passed\n";
} finally {
    $fixture->stop();
    $admin->exec("DROP USER $principal");
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}
