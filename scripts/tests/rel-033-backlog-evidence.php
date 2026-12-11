<?php

declare(strict_types=1);

use Faoxima\Cron\Monitoring\PanelHealth;
use Faoxima\Cron\Monitoring\PanelHealthOverview;
use Faoxima\Services\Renewal\ReservationStore;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

const BACKLOG_DB = 'faoxima_rel_033_backlog_evidence';

final class BacklogFixtureConnection extends PDO
{
    public array $queries = [];

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

function backlogSame(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

function backlogConnect(): BacklogFixtureConnection
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . BACKLOG_DB . ';charset=utf8mb4\z/', $dsn, $match)
        || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
        || $user === false || $user === '') {
        throw new RuntimeException('Use the empty ' . BACKLOG_DB . ' fixture database on loopback.');
    }
    return new BacklogFixtureConnection($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
}

// Frozen baseline listing at 0428edaf158d033255edaf58e486bc2cbce2a13a.
function backlogBaseline(PDO $pdo): array
{
    $statuses = ReservationStore::unresolvedSql();
    return $pdo->query("SELECT p.code_panel, p.name_panel, p.type, p.status, h.checked_at, h.successful_at, h.reachable,
            COALESCE(q.renewals, 0) AS renewals, COALESCE(i.delivery_waiting, 0) AS delivery_waiting
            FROM marzban_panel p
            LEFT JOIN panel_health h ON h.panel_code = CONVERT(p.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            LEFT JOIN (SELECT code_panel, COUNT(*) AS renewals FROM queued_renewal
                WHERE status IN ($statuses) GROUP BY code_panel) q
                ON CONVERT(q.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            LEFT JOIN (SELECT Service_location, COUNT(*) AS delivery_waiting FROM invoice
                WHERE Status IN ('unpaid', 'pending') GROUP BY Service_location) i
                ON CONVERT(i.Service_location USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.name_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            ORDER BY p.status = 'active' DESC, p.name_panel")->fetchAll(PDO::FETCH_ASSOC);
}

function backlogLegacyProjection(array $rows): array
{
    $ageKeys = [];
    foreach (['renewal', 'order'] as $queue) {
        foreach (['oldest', 'unknown_times', 'invalid_times', 'future_times'] as $name) {
            $ageKeys[$queue . '_' . $name] = true;
        }
    }
    return array_map(static fn (array $row): array => array_diff_key($row, $ageKeys), $rows);
}

function backlogExpected(string $state, ?int $seconds, ?array $counts): array
{
    return compact('state', 'seconds', 'counts');
}

function backlogCounts(int $unknown, int $invalid, int $future): array
{
    return compact('unknown', 'invalid', 'future');
}

function backlogRead(BacklogFixtureConnection $pdo, int $snapshot, int $queries = 1): array
{
    $pdo->queries = [];
    $result = PanelHealth::listing($pdo, $snapshot);
    backlogSame(count($pdo->queries), $queries, 'Fixed query budget, including exceptional fallback');
    backlogSame(array_values(array_filter($pdo->queries, static fn (string $sql): bool => !str_starts_with($sql, 'SELECT '))), [], 'All statements are SELECT');
    return $result;
}

function backlogScale(BacklogFixtureConnection $pdo, int $snapshot, int $count, int $repetitions, bool $explain): void
{
    $series = "SELECT a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n AS n
        FROM backlog_digits a CROSS JOIN backlog_digits b CROSS JOIN backlog_digits c
        CROSS JOIN backlog_digits d CROSS JOIN backlog_digits e";
    $good = gmdate('Y/m/d H:i:s', $snapshot + 12600 - 90000);
    $future = gmdate('Y/m/d H:i:s', $snapshot + 12600 + 100);
    $pdo->exec("INSERT INTO queued_renewal (code_panel,status,created_at,legacy,payment_ref)
        SELECT IF(MOD(n, 2)=0, 'a', 'b'), IF(MOD(n, 7)=0, 'completed', 'retry'),
          CASE MOD(n, 13) WHEN 0 THEN NULL WHEN 1 THEN '2025/02/30 12:00:00' WHEN 2 THEN '$future' ELSE '$good' END,
          MOD(n, 23)=0, IF(MOD(n, 19)=0, 'web-admin:fixture', NULL) FROM ($series) s WHERE n < $count");
    $pdo->exec("INSERT INTO invoice (Status,Service_location,time_sell)
        SELECT IF(MOD(n, 5)=0, 'paid', 'pending'), IF(MOD(n, 2)=0, 'Alpha', 'Bravo'),
          CASE MOD(n, 11) WHEN 0 THEN NULL WHEN 1 THEN 'unsupported' WHEN 2 THEN $snapshot+100 ELSE $snapshot-99000 END
          FROM ($series) s WHERE n < $count");
    $pdo->query('ANALYZE TABLE queued_renewal, invoice')->fetchAll();
    $times = [[], []];
    $peaks = [0, 0];
    $pdo->exec('START TRANSACTION READ ONLY');
    try {
        for ($round = 0; $round < $repetitions + 2; $round++) {
            $rows = $sql = [];
            for ($offset = 0; $offset < 2; $offset++) {
                $side = ($round + $offset) % 2;
                $pdo->queries = [];
                memory_reset_peak_usage();
                $startMemory = memory_get_usage();
                $start = hrtime(true);
                $rows[$side] = $side === 0 ? backlogBaseline($pdo) : backlogRead($pdo, $snapshot);
                $elapsed = (hrtime(true) - $start) / 1e6;
                $sql[$side] = $pdo->queries[0];
                if ($round >= 2) {
                    $times[$side][] = $elapsed;
                    $peaks[$side] = max($peaks[$side], memory_get_peak_usage() - $startMemory);
                }
            }
            backlogSame(backlogLegacyProjection($rows[1]), $rows[0], 'Scale preserves all original row values, order, and types');
        }
        $plans = array_map(static fn (string $query): array => $pdo->query('EXPLAIN ' . $query)->fetchAll(PDO::FETCH_ASSOC), $sql);
        foreach ($plans as $plan) {
            foreach (['invoice', 'queued_renewal'] as $source) {
                backlogSame(count(array_filter($plan, static fn (array $row): bool => $row['table'] === $source)), 1, 'One scan node for ' . $source);
            }
        }
    } finally {
        $pdo->exec('ROLLBACK');
    }
    foreach ($times as &$samples) {
        sort($samples);
    }
    unset($samples);
    $median = intdiv($repetitions, 2);
    $tail = (int) ceil($repetitions * 0.95) - 1;
    printf("%d fixture rows per queue, %d repetitions: TIME median/p95 baseline %.2f/%.2f ms, candidate %.2f/%.2f ms, PHP peak baseline %d B, candidate %d B.\n",
        $count, $repetitions, $times[0][$median], $times[0][$tail], $times[1][$median], $times[1][$tail], $peaks[0], $peaks[1]);
    if ($explain) {
        echo json_encode(['rows_added_per_queue' => $count, 'baseline' => $plans[0], 'candidate' => $plans[1]], JSON_THROW_ON_ERROR), "\n";
    }
}

if (PHP_SAPI !== 'cli' || $argc > 3 || array_diff(array_slice($argv, 1), ['--benchmark', '--explain']) !== []) {
    exit(2);
}
$pdo = backlogConnect();
backlogSame($pdo->query('SELECT DATABASE()')->fetchColumn(), BACKLOG_DB, 'Exact fixture database');
backlogSame($pdo->query('SHOW FULL TABLES')->fetchColumn(), false, 'Fixture database must be empty');
$snapshot = (new DateTimeImmutable('2025-03-01T10:00:00Z'))->getTimestamp();
$wall = static fn (int $offset): string => gmdate('Y/m/d H:i:s', $snapshot + 12600 + $offset);
try {
    $ddl = [
        'marzban_panel' => 'code_panel VARCHAR(20), name_panel VARCHAR(50), type VARCHAR(30), status VARCHAR(30)',
        'panel_health' => 'panel_code VARCHAR(20) PRIMARY KEY, checked_at INT, successful_at INT, reachable TINYINT',
        'queued_renewal' => 'code_panel VARCHAR(20) CHARACTER SET latin1, status VARCHAR(200), created_at VARCHAR(200), legacy TINYINT, payment_ref VARCHAR(191), INDEX idx_qr_status_next (status(50))',
        'invoice' => 'Status VARCHAR(200), Service_location VARCHAR(50) CHARACTER SET latin1, time_sell VARCHAR(200), INDEX idx_invoice_status (Status(60))',
        'backlog_digits' => 'n INT PRIMARY KEY',
    ];
    foreach ($ddl as $table => $fields) {
        $pdo->exec("CREATE TABLE $table ($fields) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    backlogSame(backlogRead($pdo, $snapshot), [], 'No panels');
    $pdo->exec("INSERT INTO marzban_panel VALUES ('a','Alpha','fixture','active'), ('b','Bravo','fixture','active'),
        ('c','Clean','fixture','inactive'), ('d','Delta','fixture','active')");
    $pdo->exec("INSERT INTO panel_health VALUES ('A'," . ($snapshot - 60) . ', NULL, 1)');
    $renewal = $pdo->prepare('INSERT INTO queued_renewal VALUES (?, ?, ?, ?, ?)');
    foreach ([
        ['A','pending',$wall(-3000),0,null], ['a','processing',$wall(-20),0,null], ['a','retry',$wall(1),0,null],
        ['a','reconciling','2025/02/30 10:00:00',0,null], ['a','retry',null,0,null],
        ['a','pending',$wall(-900000),1,null], ['a','pending',$wall(-800000),0,'web-admin:fixture'],
        ['a','completed',$wall(-1000000),0,null], ['a','failed',$wall(-1000000),0,null], ['a','cancelled',$wall(-1000000),0,null],
        ['b','pending','0',0,null], ['b','retry','1403/12/10 10:00:00',0,null], ['b','processing','2022/09/20 09:00:00',0,null],
        ['b','retry',(string) ($snapshot - 5),0,null], ['b','reconciling',$wall(1),0,null],
        ['d','pending',$wall(0),0,null], ['unknown-panel','pending',$wall(-2000000),0,null],
    ] as $row) {
        $renewal->execute($row);
    }
    $invoice = $pdo->prepare('INSERT INTO invoice VALUES (?, ?, ?)');
    foreach ([
        ['unpaid','ALPHA',(string) ($snapshot-120)], ['pending','Alpha',(string) ($snapshot-40)],
        ['pending','Alpha',null], ['unpaid','Alpha',(string) ($snapshot+1)], ['unpaid','Alpha',"123456789\n"],
        ['unpaid','Alpha','1740823200000'], ['pending','Alpha','1.7408232e9'], ['pending','Alpha','۰۱۷۴۰۸۲۳۲۰۰'],
        ['pending','Alpha',' '], ['paid','Alpha',(string) ($snapshot-99999)], ['delivered','Alpha',(string) ($snapshot-99999)],
        ['pending','Bravo','2025/03/01 13:30:00'], ['unpaid','Bravo','0'], ['unpaid','Bravo','0000000000'],
        ['pending','Delta',(string) $snapshot], ['pending','unknown-panel',(string) ($snapshot-222222)],
    ] as $row) {
        $invoice->execute($row);
    }
    $expectedStates = [
        'a' => [backlogExpected('known', 120, backlogCounts(2, 4, 1)), backlogExpected('known', 3000, backlogCounts(3, 1, 1))],
        'b' => [backlogExpected('unknown', null, backlogCounts(1, 2, 0)), backlogExpected('unknown', null, backlogCounts(2, 2, 1))],
        'c' => [backlogExpected('empty', null, backlogCounts(0, 0, 0)), backlogExpected('empty', null, backlogCounts(0, 0, 0))],
        'd' => [backlogExpected('known', 0, backlogCounts(0, 0, 0)), backlogExpected('known', 0, backlogCounts(0, 0, 0))],
    ];
    foreach (['+00:00', '+03:30', '-07:00'] as $zone) {
        $pdo->exec("SET time_zone = '$zone'");
        $pdo->exec('START TRANSACTION READ ONLY');
        try {
            $list = backlogRead($pdo, $snapshot);
            backlogSame(backlogLegacyProjection($list), backlogBaseline($pdo), 'Exact baseline SQL result values, order and collation');
            $view = PanelHealthOverview::present($list, $snapshot);
            backlogSame($view['snapshot'], $snapshot, 'One observation clock');
            backlogSame(array_column(array_column($view['panels'], 'panel'), 'code_panel'), ['a','b','d','c'], 'Active and name sorting retained');
            foreach ($view['panels'] as $panel) {
                backlogSame([$panel['order_age'], $panel['renewal_age']], $expectedStates[$panel['panel']['code_panel']], 'Independent evidence semantics at timezone ' . $zone);
            }
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    $pdo->beginTransaction();
    $invoice->execute(['pending', 'Delta', '999999999']);
    $view = PanelHealthOverview::present(backlogRead($pdo, $snapshot), $snapshot);
    backlogSame($view['panels'][2]['order_age']['seconds'], $snapshot - 999999999, 'Nine-digit second ranks before ten-digit seconds');
    foreach ([
        '2024/02/29 01:02:03', '2025/01/31 00:00:00',
    ] as $stamp) {
        $renewal->execute(['d', 'pending', $stamp, 0, null]);
    }
    foreach (["2025/02/28 13:30:0é", '2025/02/29 13:30:00', '2025/04/31 13:30:00', '2025/02/28 24:00:00'] as $stamp) {
        $renewal->execute(['d', 'pending', $stamp, 0, null]);
    }
    $invoice->execute(['pending', 'Delta', "12345678é"]);
    $invoice->execute(['pending', 'Delta', "0\u{200D}"]);
    $invoice->execute(['pending', 'Delta', ' 0 ']);
    $view = PanelHealthOverview::present(backlogRead($pdo, $snapshot), $snapshot);
    $delta = $view['panels'][2];
    $leap = (new DateTimeImmutable('2024-02-28T21:32:03Z'))->getTimestamp();
    backlogSame($delta['renewal_age'], backlogExpected('known', $snapshot - $leap, backlogCounts(0, 4, 0)),
        'A valid leap day is retained, overflow dates and non-ASCII bytes remain invalid');
    backlogSame($delta['order_age'], backlogExpected('known', $snapshot - 999999999, backlogCounts(1, 2, 0)),
        'Byte length gates do not admit non-ASCII epochs or conflate malformed and missing markers');
    $pdo->rollBack();

    $pdo->exec('INSERT INTO backlog_digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $benchmark = in_array('--benchmark', $argv, true);
    backlogScale($pdo, $snapshot, $benchmark ? 5000 : 500, $benchmark ? 21 : 5, in_array('--explain', $argv, true));
    backlogScale($pdo, $snapshot, $benchmark ? 60000 : 2500, $benchmark ? 21 : 5, in_array('--explain', $argv, true));

    foreach ([['queued_renewal','payment_ref','renewal', 'order'], ['invoice','time_sell','order','renewal']] as [$table, $column, $missing, $other]) {
        $pdo->exec("ALTER TABLE $table DROP COLUMN $column");
        $list = backlogRead($pdo, $snapshot, 3);
        backlogSame(backlogLegacyProjection($list), backlogBaseline($pdo), 'Age-only column loss preserves legacy output');
        $alpha = PanelHealthOverview::present($list, $snapshot)['panels'][0];
        backlogSame($alpha[$missing . '_age'], backlogExpected('unavailable', null, null), 'Only missing source is unavailable');
        backlogSame($alpha[$other . '_age']['state'], 'known', 'Independent age source stays available');
        $pdo->exec("ALTER TABLE $table ADD COLUMN $column VARCHAR(200) NULL");
    }
    $pdo->exec('ALTER TABLE queued_renewal DROP COLUMN created_at');
    $pdo->exec('ALTER TABLE invoice DROP COLUMN time_sell');
    $list = backlogRead($pdo, $snapshot, 3);
    backlogSame($list, backlogBaseline($pdo), 'Both age sources missing restores exact original row shape');
    $pdo->exec('DROP TABLE panel_health');
    try {
        PanelHealth::listing($pdo, $snapshot);
        throw new RuntimeException('Required baseline source failure must still fail');
    } catch (PDOException $error) {
        backlogSame((string) $error->getCode(), '42S02', 'Required baseline source failure is not hidden');
    }
    printf("REL-033 PHP %s / SQL %s: exact baseline, separate age evidence, fallback, read-only plans and scale passed.\n",
        PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
} finally {
    foreach (['backlog_digits','invoice','queued_renewal','panel_health','marzban_panel'] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS `$table`");
    }
}
