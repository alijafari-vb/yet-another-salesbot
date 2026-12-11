<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Orders\Accounting\RecordedWalletEvidence as Review;
use Faoxima\Payments\Fulfillment\WalletSchema;

require_once dirname(__DIR__, 2) . '/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class SnapshotProbe extends PDO
{
    public array $steps = [];
    public ?string $failure = null;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->steps[] = [$query === 'SHOW GRANTS' ? 'grants' : 'schema', $this->inTransaction()];
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->steps[] = ['aggregate', $this->inTransaction()];
        if ($this->failure === 'read' || $this->failure === 'overflow') {
            $error = new PDOException('private raw read diagnostic');
            $error->errorInfo = [$this->failure === 'overflow' ? '22003' : 'HY000', 0];
            throw $error;
        }
        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        $this->steps[] = [$statement, $this->inTransaction()];
        return parent::exec($statement);
    }

    public function rollBack(): bool
    {
        $this->steps[] = ['rollback', $this->inTransaction()];
        $rolledBack = parent::rollBack();
        if ($this->failure === 'rollback') {
            throw new PDOException('private raw rollback diagnostic');
        }
        return $rolledBack;
    }
}

function cli(array $options, string $password = ''): array
{
    $script = dirname(__DIR__) . '/wallet-accounting-review.php';
    $env = getenv();
    $env['FAOXIMA_WALLET_REVIEW_PASSWORD'] = $password;
    $process = proc_open([PHP_BINARY, $script, ...$options], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start wallet accounting review CLI');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    same('', $stderr, 'CLI diagnostics stay private');
    if (strlen($stdout) > 8192) {
        throw new RuntimeException('CLI output exceeded the fixture report budget');
    }
    return [$exit, $stdout];
}

function report(array $options, string $password, int $exit, string $state, ?string $reason): array
{
    [$actualExit, $output] = cli($options, $password);
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    same([$exit, 1, 'recorded_wallet_ledger', 'legacy_recorded_units', $state, $reason], [
        $actualExit, $report['schema_version'], $report['source'], $report['unit'], $report['state'], $report['reason'],
    ], 'Versioned CLI status and exit');
    foreach (['fixture-secret', 'fixture_order_', 'fixture_customer_', 'raw read diagnostic', 'raw rollback diagnostic'] as $private) {
        same(false, str_contains($output, $private), 'CLI suppresses private source values and diagnostics');
    }
    if ($state === 'unavailable') {
        same([null, []], [$report['summary'], $report['categories']], 'Unavailable output carries no partial sums');
    }
    return $report;
}

$dsn = getenv('FAOXIMA_TEST_DSN');
$db = 'faoxima_core_034_wallet_accounting_review';
if ($dsn !== "mysql:host=127.0.0.1;dbname=$db;charset=utf8mb4") {
    throw new InvalidArgumentException('Use the isolated CORE-034 wallet review loopback fixture.');
}
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$admin = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'), $options);
same([], $admin->query('SHOW FULL TABLES')->fetchAll(), 'Wallet review fixture schema must start empty');

$walletDdl = WalletSchema::walletDefinition()['table'];
$userDdl = 'CREATE TABLE `user` (id VARCHAR(500) PRIMARY KEY, Balance INT NOT NULL DEFAULT 0) ENGINE=InnoDB';
$restore = [
    $userDdl,
    "INSERT INTO `user` (id, Balance) VALUES ('fixture_customer_user', 2000)",
    $walletDdl,
    <<<'SQL'
        INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, description, id_order, ref_id)
        VALUES ('fixture_customer_user','credit',9223372036854775807,2147483647,'admin_credit','fixture-secret','fixture_order_1','fixture-secret'),
               ('fixture_customer_user','credit',9223372036854775807,NULL,'admin_credit',NULL,NULL,NULL),
               ('fixture_customer_user','credit',1,-2147483648,'purchase',NULL,NULL,NULL),
               ('fixture_customer_user','debit',9223372036854775807,2147483648,'purchase',NULL,NULL,NULL),
               ('fixture_customer_orphan','debit',7,-2147483649,'fixture-secret',NULL,NULL,NULL),
               ('fixture_customer_user','debit',0,NULL,'refund',NULL,NULL,NULL),
               ('fixture_customer_user','credit',-3,0,'CHECKOUT',NULL,NULL,NULL)
        SQL,
    <<<'SQL'
        INSERT IGNORE INTO wallet_ledger (id_user, direction, amount, balance_after, category)
        VALUES ('fixture_customer_user','unrecognized',9,0,'admin_credit')
        SQL,
];
$admin->exec($restore[0]);
$admin->exec($restore[2]);
$user = 'core034_' . bin2hex(random_bytes(6));
$account = "'$user'@'%'";
$password = 'fixture-secret-' . bin2hex(random_bytes(16));
$admin->exec("CREATE USER $account IDENTIFIED BY " . $admin->quote($password));

try {
    $admin->exec("GRANT SELECT ON `$db`.wallet_ledger TO $account");
    $admin->exec("GRANT SELECT ON `$db`.`user` TO $account");
    $cli = ['--disposable-restore', "--snapshot=$db", "--user=$user"];
    [$helpExit, $help] = cli(['--help']);
    same([0, true, true], [$helpExit, str_contains($help, '--disposable-restore'), str_contains($help, 'FAOXIMA_WALLET_REVIEW_PASSWORD')], 'Help needs no database');
    foreach ([
        ["--snapshot=$db", "--user=$user"], [...$cli, '--host=external.invalid'], [...$cli, '--port=65536'],
        [...$cli, '--socket=/tmp/fixture;host=external.invalid'], [...$cli, '--port=3306', '--socket=/tmp/fixture'],
        [...$cli, '--max-rows=0'], [...$cli, '--max-rows=100001'], [...$cli, "--snapshot=$db"],
    ] as $invalid) {
        report($invalid, $password, 2, 'unavailable', 'invalid_arguments');
    }
    report($cli, 'bad-password', 3, 'unavailable', 'snapshot_connection_failed');
    report([...$cli, '--socket=/nonexistent/core034.sock'], $password, 3, 'unavailable', 'snapshot_connection_failed');
    report(['--disposable-restore', "--snapshot=$db", '--user=' . getenv('FAOXIMA_TEST_DB_USER')],
        getenv('FAOXIMA_TEST_DB_PASSWORD'), 3, 'unavailable', 'read_only_account_required');

    $zero = ['row_count' => 0, 'credit' => '0', 'debit' => '0', 'net' => '0',
        'missing_balance_after' => 0, 'malformed_balance_after' => 0, 'malformed_movement' => 0];
    $empty = report($cli, $password, 0, 'available', null);
    same([$zero, []], [$empty['summary'], $empty['categories']], 'Empty restored schema');
    $admin->exec('RENAME TABLE `user` TO fixture_missing_user');
    report($cli, $password, 3, 'unavailable', 'unsupported_snapshot_schema');
    $admin->exec('RENAME TABLE fixture_missing_user TO `user`');
    $admin->exec('ALTER TABLE wallet_ledger MODIFY balance_after VARCHAR(40) NULL');
    report($cli, $password, 3, 'unavailable', 'unsupported_snapshot_schema');
    $admin->exec('ALTER TABLE wallet_ledger MODIFY balance_after BIGINT NULL');
    $admin->exec('ALTER TABLE wallet_ledger ENGINE=MyISAM');
    report($cli, $password, 3, 'unavailable', 'unsupported_snapshot_schema');
    $admin->exec('ALTER TABLE wallet_ledger ENGINE=InnoDB');

    foreach ([$restore[1], $restore[3], $restore[4]] as $statement) {
        $admin->exec($statement);
    }
    $snapshot = static fn (): array => [
        $admin->query('SELECT * FROM wallet_ledger ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $admin->query('SELECT * FROM `user`')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $before = $snapshot();
    $partial = report([...$cli, '--max-rows=8'], $password, 1, 'partial', 'incomplete_recorded_evidence');
    // Independent integer oracle using 2^63-1 = 9223372036854775807.
    same(['row_count' => 8, 'credit' => '18446744073709551615', 'debit' => '9223372036854775814',
        'net' => '9223372036854775801', 'missing_balance_after' => 2, 'malformed_balance_after' => 2,
        'malformed_movement' => 3], $partial['summary'], 'Source total oracle including malformed movements');
    $expectedCategories = [
        ['category' => 'admin_credit', 'row_count' => 3, 'credit' => '18446744073709551614', 'net' => '18446744073709551614', 'missing_balance_after' => 1, 'malformed_movement' => 1] + $zero,
        ['category' => 'other', 'row_count' => 2, 'debit' => '7', 'net' => '-7', 'malformed_balance_after' => 1, 'malformed_movement' => 1] + $zero,
        ['category' => 'purchase', 'row_count' => 2, 'credit' => '1', 'debit' => '9223372036854775807', 'net' => '-9223372036854775806', 'malformed_balance_after' => 1] + $zero,
        ['category' => 'refund', 'row_count' => 1, 'missing_balance_after' => 1, 'malformed_movement' => 1] + $zero,
    ];
    same(array_map(static fn (array $category): array => array_replace(['category' => ''] + $zero, $category), $expectedCategories),
        $partial['categories'], 'Expected bounded privacy-preserving category totals');
    report([...$cli, '--max-rows=7'], $password, 3, 'unavailable', 'aggregation_limit');

    $reader = new SnapshotProbe($dsn, $user, $password, $options);
    $steps = [
        ['grants', false],
        ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', false],
        ['START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY', false],
        ['schema', true],
        ['aggregate', true],
        ['rollback', true],
    ];
    foreach ([null => $partial, 'read' => Review::report('unavailable', 'snapshot_read_failed'),
        'overflow' => Review::report('unavailable', 'aggregation_overflow'),
        'rollback' => Review::report('unavailable', 'snapshot_cleanup_failed')] as $failure => $expected) {
        $reader->steps = [];
        $reader->failure = $failure === '' ? null : $failure;
        same($expected, Review::inspect($reader), 'Report with native connection and controlled failure point');
        same($steps, $reader->steps, 'Three read statements, same read-only snapshot, mandatory cleanup');
        same(false, $reader->inTransaction(), 'Snapshot leaves no open transaction');
    }
    $reader->failure = null;
    $reader->beginTransaction();
    same('unsupported_connection', Review::inspect($reader)['reason'], 'Caller transaction refused');
    same(true, $reader->inTransaction(), 'Caller transaction preserved');
    $reader->rollBack();
    try {
        $reader->exec('UPDATE `user` SET Balance=0');
        throw new RuntimeException('Fixture reader unexpectedly has writes');
    } catch (PDOException $error) {
        same(1142, (int) $error->errorInfo[1], 'Native account denies writes');
    }
    $admin->exec('START TRANSACTION READ ONLY');
    try {
        $admin->exec('UPDATE `user` SET Balance=0');
        throw new RuntimeException('Read-only transaction unexpectedly allowed writes');
    } catch (PDOException $error) {
        same(1792, (int) $error->errorInfo[1], 'Native transaction denies writes despite writer privileges');
    } finally {
        $admin->rollBack();
    }
    same($before, $snapshot(), 'Reports, failures and denied writes leave the restored rows byte-equivalent');

    $admin->exec("GRANT UPDATE ON `$db`.`user` TO $account");
    report($cli, $password, 3, 'unavailable', 'read_only_account_required');
    $admin->exec("REVOKE UPDATE ON `$db`.`user` FROM $account");
    $admin->exec("GRANT SELECT ON `$db`.`user` TO $account WITH GRANT OPTION");
    report($cli, $password, 3, 'unavailable', 'read_only_account_required');
    $admin->exec("REVOKE GRANT OPTION ON `$db`.`user` FROM $account");

    if (($argv[1] ?? null) === '--benchmark') {
        $admin->exec('TRUNCATE TABLE wallet_ledger');
        $digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4'
            . ' UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
        $admin->exec("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category)
            SELECT 'fixture_customer_user', 'credit', 9223372036854775807, 0, 'admin_credit'
            FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e");
        $millis = [];
        for ($round = 0; $round < 6; $round++) {
            $start = hrtime(true);
            [$exit, $output] = cli($cli, $password);
            $elapsed = (hrtime(true) - $start) / 1000000;
            $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
            same([0, 100000, '922337203685477580700000'], [$exit, $result['summary']['row_count'], $result['summary']['net']],
                'Hard cap retains exact 24-digit total');
            if ($round > 0) {
                $millis[] = $elapsed;
            }
        }
        sort($millis);
        printf("CLI 100000 rows: %.1f ms median (%.1f–%.1f), %d bytes\n", $millis[2], min($millis), max($millis), strlen($output));
        $admin->exec("INSERT INTO wallet_ledger (id_user,direction,amount,category) VALUES ('fixture_customer_user','credit',1,'other')");
        report($cli, $password, 3, 'unavailable', 'aggregation_limit');
    }
} finally {
    $admin->exec("DROP USER $account");
}

printf("CORE-034 restored-wallet review passed (PHP %s, %s).\n", PHP_VERSION, $admin->query('SELECT VERSION()')->fetchColumn());
