<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Recovery;
use Faoxima\Payments\Settlement\Confirmation;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Panels\ManagePanel;

require_once __DIR__ . '/core-050-paid-credential-boundaries.php';

const CORE051_DATABASE = 'faoxima_core_051_installed_payment_bootstrap';

final class Core051TraceDb extends PDO
{
    public int $ddl = 0;
    public int $dml = 0;
    public int $statements = 0;

    private function recordSql(string $query): void
    {
        ++$this->statements;
        $this->ddl += (int) (preg_match('/\A\s*(?:CREATE|ALTER|DROP|TRUNCATE|RENAME)\b/i', $query) === 1);
        $this->dml += (int) (preg_match('/\A\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $query) === 1);
    }

    public function exec(string $statement): int|false
    {
        $this->recordSql($statement);
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->recordSql($query);
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->recordSql($query);
        return parent::prepare($query, $options);
    }
}

function core051Db(string $user, string $password): Core051TraceDb
{
    return new Core051TraceDb((string) getenv('FAOXIMA_TEST_DSN'), $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function core051Worker(array $account, string $action, string $order): array
{
    $env = getenv();
    $env['CORE051_WORKER_USER'] = $account[0];
    $env['CORE051_WORKER_PASSWORD'] = $account[1];
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $action, $order], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', 'php://stderr', 'a'],
    ], $pipes, null, $env);
    core043Check(is_resource($process), 'Start an isolated PHP worker.');
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($process) === 0, 'Worker exited successfully.');
    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
}

function core051Order(PDO $pdo, string $order): void
{
    $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,price,direct_payment_done)
        VALUES (?,'101','0|0','waiting',1300,0)")->execute([$order]);
}

function core051CheckUnavailable(Core051TraceDb $pdo, string $order, string $label): void
{
    $pdo->ddl = $pdo->dml = 0;
    $claim = Claims::claim($pdo, $order);
    $begin = Claims::begin($pdo, $order, null);
    $recovery = Recovery::recover($pdo, $order);
    $confirmation = Confirmation::recordPaid($pdo, $pdo, $order);
    core043Check(($claim['reason'] ?? '') === 'schema_unavailable' && ($begin['result']['reason'] ?? '') === 'fulfillment_schema_unavailable'
        && ($recovery['reason'] ?? '') === 'schema_unavailable' && ($confirmation['reason'] ?? '') === 'schema_unavailable'
        && $pdo->ddl === 0 && $pdo->dml === 0 && !$pdo->inTransaction(),
        "$label stops both paths before mutation. " . json_encode([$claim, $begin, $pdo->ddl, $pdo->dml]));
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(PHP_SAPI === 'cli'
    && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=' . CORE051_DATABASE . ';charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated CORE-051 loopback database.');
$mode = $argv[1] ?? '';

if ($mode === '--worker') {
    $pdo = core051Db((string) getenv('CORE051_WORKER_USER'), (string) getenv('CORE051_WORKER_PASSWORD'));
    $order = $argv[3];
    $start = hrtime(true);
    if ($argv[2] === 'begin') {
        $result = Claims::begin($pdo, $order, null);
    } else {
        $result = Claims::claim($pdo, $order);
        if ($argv[2] === 'dispatch' && $result['status'] === 'claimed') {
            $GLOBALS['ManagePanel'] = new ManagePanel();
            $context = ['payment' => ['order_id' => $order], 'fulfillment' => ['token' => $result['token']],
                'presentation' => ['language' => [], 'renewal_keyboard' => null, 'keyboard' => null,
                    'request_user' => '101', 'templates' => []]];
            $result = core046Dispatch($pdo, $context);
        }
    }
    unset($result['token'], $result['record'], $result['report']);
    echo json_encode(['result' => $result, 'ddl' => $pdo->ddl, 'dml' => $pdo->dml,
        'milliseconds' => (hrtime(true) - $start) / 1e6], JSON_THROW_ON_ERROR);
    return;
}

core043Check(in_array($mode, ['', '--benchmark'], true), 'Expected the test or benchmark mode.');
$admin = [(string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD')];
$pdo = core051Db(...$admin);
$fixture = new Core041RebeccaFixture();
$accounts = [];
try {
    $panel = core050InstallFixture($pdo, $fixture->origin);
    $runtime = ['core051_' . bin2hex(random_bytes(6)), bin2hex(random_bytes(16))];
    $account = $pdo->quote($runtime[0]) . "@'%'";
    $pdo->exec("CREATE USER $account IDENTIFIED BY " . $pdo->quote($runtime[1]));
    $accounts[] = $account;
    $pdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON ' . CORE051_DATABASE . ".* TO $account");

    if ($mode === '--benchmark') {
        foreach (['claim', 'begin'] as $action) {
            foreach (['setup' => $admin, 'dml-only' => $runtime] as $principal => $login) {
                $totals = ['success' => 0, 'ddl' => 0, 'dml' => 0];
                $latencies = [];
                for ($i = 0; $i < 12; ++$i) {
                    $order = "$action-$principal-$i";
                    core051Order($pdo, $order);
                    $worker = core051Worker($login, $action, $order);
                    $totals['success'] += (int) (($worker['result']['status'] ?? '') === 'claimed' || ($worker['result']['proceed'] ?? false));
                    $totals['ddl'] += $worker['ddl'];
                    $totals['dml'] += $worker['dml'];
                    $latencies[] = $worker['milliseconds'];
                }
                sort($latencies);
                printf("CORE-051 %s %s n=12 success=%d ddl=%d dml=%d median_ms=%.2f\n",
                    $action, $principal, $totals['success'], $totals['ddl'], $totals['dml'], ($latencies[5] + $latencies[6]) / 2);
            }
        }
        return;
    }

    $limited = core051Db(...$runtime);
    try {
        $limited->exec('CREATE TABLE permission_probe (id INT)');
        throw new RuntimeException('Runtime principal unexpectedly has DDL permission.');
    } catch (PDOException $error) {
        core043Check((int) ($error->errorInfo[1] ?? 0) === 1142, 'The SQL server denied real CREATE privilege.');
    }
    $limited->beginTransaction();
    try {
        core043Check(Schema::verifyInstalled($limited, true) && $limited->inTransaction(),
            'Read-only readiness preserves the caller-owned transaction.');
        $maintenance = core051Db(...$admin);
        $maintenance->exec('SET SESSION lock_wait_timeout=1');
        try {
            $maintenance->exec('ALTER TABLE payment_fulfillment ADD COLUMN fixture_lock_probe INT NULL');
            throw new RuntimeException('An installed definition changed before the claim transaction closed.');
        } catch (PDOException $error) {
            core043Check((int) ($error->errorInfo[1] ?? 0) === 1205,
                'The readiness read pins the installed table against concurrent DDL.');
        }
    } finally {
        $limited->rollBack();
    }

    core051Order($pdo, 'first-claim');
    $fresh = core051Worker($runtime, 'claim', 'first-claim');
    $competing = core051Worker($runtime, 'claim', 'first-claim');
    core043Check($fresh['result']['status'] === 'claimed' && $fresh['ddl'] === 0 && $fresh['dml'] === 2
        && in_array($competing['result']['status'], ['busy', 'not_eligible'], true)
        && $competing['ddl'] === 0 && $competing['dml'] === 0, 'Fresh workers honor one active payment claim with no request DDL.');
    $replay = core051Worker($runtime, 'begin', 'first-claim');
    core043Check(($replay['result']['result']['status'] ?? '') === 'already_processing' && $replay['dml'] === 0 && $replay['ddl'] === 0,
        'A fresh begin cannot displace the active claim.');

    core051Order($pdo, 'bound-report');
    core043Check(Claims::claim($limited, 'bound-report')['status'] === 'claimed', 'The second payment has an ordinary typed claim.');
    $bound = Store::fetch($limited, 'bound-report');
    $pdo->exec("UPDATE payment_fulfillment SET payment_report_id=payment_report_id+100 WHERE id_order='bound-report'");
    $limited->dml = $limited->ddl = 0;
    $wrong = Claims::begin($limited, 'bound-report', $bound['processing_token']);
    core043Check(($wrong['result']['reason'] ?? '') === 'payment_identity_changed' && $limited->dml === 0 && $limited->ddl === 0,
        'An otherwise valid token cannot continue a journal bound to a different payment row.');

    core051Order($pdo, 'drift-control');
    $pdo->exec('RENAME TABLE payment_fulfillment TO parked_journal');
    try {
        core051CheckUnavailable($limited, 'drift-control', 'Absent journal');
    } finally {
        $pdo->exec('RENAME TABLE parked_journal TO payment_fulfillment');
    }
    $pdo->exec('ALTER TABLE payment_fulfillment DROP COLUMN completed_at');
    core051CheckUnavailable($limited, 'drift-control', 'Incomplete journal on a previously ready connection');
    $pdo->exec('ALTER TABLE payment_fulfillment ADD COLUMN completed_at INT UNSIGNED NULL');
    $pdo->exec('ALTER TABLE payment_fulfillment MODIFY lease_expires_at INT NULL');
    core051CheckUnavailable($limited, 'drift-control', 'Incompatible lease column');
    $pdo->exec('ALTER TABLE payment_fulfillment MODIFY lease_expires_at INT UNSIGNED NULL');
    $pdo->exec('ALTER TABLE payment_fulfillment DROP INDEX uniq_pf_id_order, ADD INDEX uniq_pf_id_order (id_order)');
    core051CheckUnavailable($limited, 'drift-control', 'Missing uniqueness with the original index name');
    $pdo->exec('ALTER TABLE payment_fulfillment DROP INDEX uniq_pf_id_order, ADD UNIQUE INDEX uniq_pf_id_order (id_order)');
    $pdo->exec('ALTER TABLE Payment_report DROP INDEX idx_pr_id_order, ADD INDEX idx_pr_id_order (id_order(8))');
    core051CheckUnavailable($limited, 'drift-control', 'Incorrect report index prefix');
    $pdo->exec('ALTER TABLE Payment_report DROP INDEX idx_pr_id_order');
    core051CheckUnavailable($limited, 'drift-control', 'Absent report index');
    core043Check(Schema::ensureSchema($pdo) && Schema::verifyInstalled($limited, true),
        'Explicit setup restores the existing index definition, separate from runtime.');
    $pdo->exec('ALTER TABLE payment_fulfillment ENGINE=MyISAM');
    core051CheckUnavailable($limited, 'drift-control', 'Nontransactional journal');
    $pdo->exec('ALTER TABLE payment_fulfillment ENGINE=InnoDB');
    $pdo->exec('ALTER TABLE Payment_report DROP COLUMN at_updated');
    $limited->dml = $limited->ddl = 0;
    core043Check((Claims::claim($limited, 'drift-control')['reason'] ?? '') === 'schema_unavailable'
        && $limited->dml === 0 && $limited->ddl === 0, 'A partial payment report fails before attempting claim writes.');
    $pdo->exec('ALTER TABLE Payment_report ADD COLUMN at_updated VARCHAR(200)');
    core043Check($pdo->query("SELECT payment_Status FROM Payment_report WHERE id_order='drift-control'")->fetchColumn() === 'waiting'
        && Store::fetch($pdo, 'drift-control') === null, 'Every failed readiness check preserves the original payment and journal.');

    $blind = ['core051_' . bin2hex(random_bytes(6)), bin2hex(random_bytes(16))];
    $account = $pdo->quote($blind[0]) . "@'%'";
    $pdo->exec("CREATE USER $account IDENTIFIED BY " . $pdo->quote($blind[1]));
    $accounts[] = $account;
    $pdo->exec('GRANT SELECT ON ' . CORE051_DATABASE . ".Payment_report TO $account");
    core051CheckUnavailable(core051Db(...$blind), 'drift-control', 'Inaccessible journal under native grants');

    $GLOBALS['ManagePanel'] = new ManagePanel();
    $numeric = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'installed-invoice', 'installed-owner', $numeric);
    $providerPath = '/api/users/by-id/' . $numeric;
    $fixture->set([$providerPath => core044Json(200, core046Live($invoice, $numeric))]);
    core050Payment($pdo, $invoice, 'cold-dispatch', 'cancelled');
    $pdo->exec("DELETE FROM payment_fulfillment WHERE id_order='cold-dispatch'");
    $pdo->exec("UPDATE Payment_report SET payment_Status='waiting' WHERE id_order='cold-dispatch'");
    $paid = core051Worker($runtime, 'dispatch', 'cold-dispatch');
    $paidReplay = core051Worker($runtime, 'dispatch', 'cold-dispatch');
    core043Check(($paid['result']['status'] ?? '') === 'refunded' && $paid['ddl'] === 0
        && ($paidReplay['result']['status'] ?? '') === 'already_completed' && $paidReplay['ddl'] === 0 && $paidReplay['dml'] === 0
        && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='credit'")->fetchColumn() === 1
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 101300
        && core046PaymentState($pdo, 'cold-dispatch')['state'] === 'failed'
        && $fixture->calls() === [['GET', $providerPath]],
        'A fresh DML-only worker dispatches once and preserves the exact provider and wallet effects. ' . json_encode([$paid, $paidReplay]));
    echo "CORE-051 installed payment bootstrap passed\n";
} finally {
    $fixture->stop();
    foreach ($accounts as $account) {
        $pdo->exec("DROP USER IF EXISTS $account");
    }
}
