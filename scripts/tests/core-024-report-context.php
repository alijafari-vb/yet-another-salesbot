<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function reportSame(mixed $actual, mixed $expected, string $where): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($where . ': ' . var_export($actual, true));
    }
}

final class ReportFixturePdo extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }
}

function reportUsesCi(): bool
{
    return getenv('CORE024_DSN') === false && getenv('CORE024_UNAVAILABLE_DSN') === false;
}

function reportDatabase(bool $unavailable = false, bool $readOnly = true): ReportFixturePdo
{
    if (reportUsesCi()) {
        $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
        if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_024_report_context;charset=utf8mb4') {
            throw new RuntimeException('Use the dedicated loopback CI database for CORE-024.');
        }
        $user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
        $password = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
    } else {
        $key = $unavailable ? 'CORE024_UNAVAILABLE_DSN' : 'CORE024_DSN';
        $dsn = getenv($key) ?: '';
        if (!preg_match('~\Amysql:unix_socket=/[a-zA-Z0-9._/-]+;dbname=core024_[a-z0-9_]+;charset=utf8mb4\z~', $dsn)) {
            throw new RuntimeException('Use a disposable core024_ database over a local Unix socket.');
        }
        $user = getenv('CORE024_DB_USER') ?: 'root';
        $password = getenv('CORE024_DB_PASSWORD') ?: '';
    }

    $pdo = new ReportFixturePdo($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("SET time_zone = '+03:30'");
    if ($readOnly) {
        $pdo->exec('START TRANSACTION READ ONLY');
    }
    $pdo->queries = [];
    return $pdo;
}

function reportRequireFresh(ReportFixturePdo $pdo): void
{
    reportSame($pdo->query('SHOW FULL TABLES')->fetchColumn(), false, 'Fixture requires an empty database');
}

function reportSeedBase(ReportFixturePdo $pdo): void
{
    $schema = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    foreach ([
        'admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255), iplogin TEXT, last_ticket_seen INT)',
        'marzban_panel (type VARCHAR(50))',
        'support_message (id INT, Tracking VARCHAR(30), status VARCHAR(30))',
        'user (id VARCHAR(200) PRIMARY KEY, register VARCHAR(100), agent VARCHAR(5))',
        'invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(200), time_sell VARCHAR(200), Status VARCHAR(50),
            name_product VARCHAR(200), price_product VARCHAR(200), discount_amount VARCHAR(200), discount_code VARCHAR(200), Service_location VARCHAR(200))',
        'service_other (id INT PRIMARY KEY, id_user VARCHAR(200), type VARCHAR(50), status VARCHAR(50), time VARCHAR(200), price VARCHAR(200), value TEXT)',
        'cancel_service (id_invoice VARCHAR(200), id_user VARCHAR(200), status VARCHAR(50), resolved_at VARCHAR(100), refund_amount DECIMAL(20,2))',
        'Payment_report (id INT PRIMARY KEY, time VARCHAR(100), at_updated VARCHAR(100), id_user VARCHAR(200),
            Payment_Status VARCHAR(30), Payment_Method VARCHAR(50), price VARCHAR(30))',
        'wallet_ledger (id INT PRIMARY KEY, created_at DATETIME, id_user VARCHAR(200), direction VARCHAR(16), category VARCHAR(50), amount INT)',
        'admin_manual_sale (id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, subscription_id VARCHAR(64),
            customer_id VARCHAR(200), panel_name VARCHAR(50), created_at BIGINT, paid_at BIGINT NULL, amount INT, state VARCHAR(30))',
    ] as $table) {
        $pdo->exec("CREATE TABLE $table $schema");
    }
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','administrator','synthetic',NULL,0),
        ('102','fixture-support','support','synthetic',NULL,0), ('103','fixture-seller','seller','synthetic',NULL,0)");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('marzban')");
    $pdo->exec("INSERT INTO user VALUES ('2001','1750000000','f'), ('2002','1750000000','n'), ('2003',NULL,'n2')");
}

function reportSeedSources(ReportFixturePdo $pdo): void
{
    $schema = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec(Statistics::rx_stats_sales_history_schema());
    foreach ([
        'admin_manual_subscription (snapshot TEXT)',
        'admin_manual_sale_price (revision INT)',
        'admin_manual_sale_payment (id INT PRIMARY KEY, sale_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin, occurred_at BIGINT, amount INT, action VARCHAR(16))',
        'fx_activity (id INT PRIMARY KEY, occurred_at BIGINT, user_id VARCHAR(200), actor_kind VARCHAR(30), channel VARCHAR(30))',
    ] as $table) {
        $pdo->exec("CREATE TABLE $table $schema");
    }
    $purchase = $pdo->prepare("INSERT INTO invoice VALUES (?, '2001', ?, 'active', 'Fixture + & Plan', '12000.50', '0', '', 'Fixture East')");
    for ($i = 1; $i <= 25; ++$i) {
        $purchase->execute(['fixture-order-' . $i, (string) (1750000000 + $i)]);
    }
    $pdo->exec("INSERT INTO invoice VALUES ('fixture-other','2002','1750000050','active','Other Plan','4000','0','','')");
    $pdo->exec("INSERT INTO service_other VALUES (1,'2001','extend_user','paid','1750000050','3000','{\"invoice_id\":\"fixture-order-1\"}')");
    $pdo->exec("INSERT INTO cancel_service VALUES ('fixture-order-1','2001','accept','1750000051',2150)");
    $pdo->exec("INSERT INTO Payment_report VALUES (1,'1750000040',NULL,'2001','paid','cart to cart','4500.50'),
        (2,'1750000041',NULL,'2002','waiting','cart to cart','1000')");
    $pdo->exec("INSERT INTO wallet_ledger VALUES (1,FROM_UNIXTIME(1750000040),'2001','credit','fixture & credit',1200),
        (2,FROM_UNIXTIME(1750000041),'2001','debit','fixture & credit',300)");
    $pdo->exec("INSERT INTO admin_manual_sale VALUES ('fixture-manual-1','s1','2001','Fixture East',1750000040,1750000041,5000,'delivered'),
        ('fixture-manual-2','s2','2002','Fixture West',1750000040,NULL,2000,'delivered')");
    $pdo->exec("INSERT INTO admin_manual_sale_payment VALUES (1,'fixture-manual-1',1750000041,5000,'received'),
        (2,'fixture-manual-1',1750000042,-500,'reversed')");
    $pdo->exec("INSERT INTO fx_activity VALUES (1,1750000050,'2001','admin','web')");
}

final class ReportFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function reportSession(string $role): void
{
    [$id, $username, $rule] = match ($role) {
        'support' => ['102', 'fixture-support', 'support'],
        'seller' => ['103', 'fixture-seller', 'seller'],
        default => ['101', 'fixture-owner', 'administrator'],
    };
    Csrf::fx_session_start();
    PanelAccess::authenticate(['id_admin' => $id, 'username' => $username, 'rule' => $rule, 'password_hash' => 'synthetic']);
    $_SESSION['__faoxima_schema_ok'] = 1;
}

function reportPrepare(string $root): void
{
    $repo = dirname(__DIR__, 2);
    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) {
        throw new RuntimeException('Use a new fixture directory.');
    }
    foreach (['src', 'jdf.php', 'version'] as $name) {
        symlink($repo . '/' . $name, $root . '/' . $name);
    }
    foreach (['lib', 'css', 'js', 'fonts', 'logo'] as $name) {
        symlink($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    foreach (['reports.php', 'header.php'] as $name) {
        copy($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    file_put_contents($root . '/config.php', '<?php $pdo = reportDatabase(($_GET["fixture"] ?? "") === "unavailable"); $adminnumber = "101";');
    file_put_contents($root . '/.core024-fixture', '');
}

function reportPage(string $root): array
{
    global $pdo;
    if (!is_file($root . '/.core024-fixture')) {
        throw new RuntimeException('Missing synthetic fixture marker.');
    }
    class_alias(ReportFixtureAdGate::class, AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/reports.php';
    require $root . '/panel/reports.php';
    return $pdo->queries;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !is_file($root . '/.core024-fixture') || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(404);
        return true;
    }
    if ($path === '/fixture-session') {
        reportSession((string) ($_GET['role'] ?? 'admin'));
        header('Location: /panel/reports.php', true, 303);
        return true;
    }
    if ($path === '/panel/reports.php') {
        reportPage($root);
        return true;
    }
    if (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._-]+\z~', $path)) return false;
    http_response_code(404);
    return true;
}

$action = $argv[1] ?? '';
if ($action === '--init') {
    if (reportUsesCi()) {
        throw new RuntimeException('The standalone fixture requires two disposable socket databases.');
    }
    $normal = reportDatabase(readOnly: false);
    $unavailable = reportDatabase(unavailable: true, readOnly: false);
    if ($normal->query('SELECT DATABASE()')->fetchColumn() === $unavailable->query('SELECT DATABASE()')->fetchColumn()) {
        throw new RuntimeException('Use distinct databases for the standalone fixture.');
    }
    reportRequireFresh($normal);
    reportRequireFresh($unavailable);
    reportSeedBase($normal);
    reportSeedSources($normal);
    reportSeedBase($unavailable);
    exit;
}
if ($action === '--prepare-web') {
    if (reportUsesCi()) {
        throw new RuntimeException('The browser fixture requires the two standalone socket databases.');
    }
    reportPrepare($argv[2]);
    exit;
}
if ($action === '--inspect') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($argv[3], $_GET);
    session_save_path($argv[2] . '/sessions');
    reportSession('admin');
    ob_start();
    $queries = reportPage($argv[2] . '/web');
    $html = ob_get_clean();
    echo json_encode(['html' => $html, 'queries' => $queries, 'code' => http_response_code() ?: 200], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function reportInspect(string $root, string $query): string
{
    // Match the parent PHP runtime's PDO extension when it was loaded with a CLI flag.
    $extension = getenv('CORE024_PHP_MYSQL_EXTENSION');
    $args = $extension ? ['-d', 'extension=' . $extension] : [];
    $process = proc_open([PHP_BINARY, ...$args, '-d', 'error_reporting=E_ALL', __FILE__, '--inspect', $root, $query],
        [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch the report fixture.');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    reportSame(proc_close($process), 0, 'Fixture process status');
    return $output;
}

function reportDocument(string $html): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
}

function reportSignature(DOMXPath $doc, array $queries, bool $missingManual): array
{
    $links = array_map(static fn (DOMElement $a): string => $a->getAttribute('href'),
        iterator_to_array($doc->query('//a[@href][not(@data-report-return)]')));
    $capture = static fn (string $xpath): array => array_map(static fn (DOMElement $node): string => $node->C14N() ?: '',
        iterator_to_array($doc->query($xpath)));
    return [
        'queries' => $queries, 'links' => $links,
        'forms' => $capture('//form[@action="reports.php"]'),
        'metrics' => $missingManual ? [] : $capture('//main//a[contains(@class,"aw-metric")]'),
        'cohortMetrics' => $capture('//dl[@class="aw-cohorts__metrics"]'),
        'tables' => $capture('//main//table'),
    ];
}

$range = 'period=custom&from=2025-06-14&to=2025-06-16';
$sale = 'tab=sales&group_by=product&kind=purchase&dimension=Fixture+%2B+%26+Plan&' . $range;
$cases = [
    'sales-panel' => 'tab=sales&' . $range,
    'sales-product' => $sale,
    'jalali' => 'tab=sales&period=custom&' . http_build_query(['from' => '۱۴۰۴/۰۳/۲۴', 'to' => '۱۴۰۴/۰۳/۲۶']),
    'sales-records' => $sale . '&view=records&p=2',
    'sales-unassigned' => 'tab=sales&view=records&scope=unassigned&' . $range,
    'manual' => 'tab=manual_sales&manual_view=collected&' . $range,
    'manual-records' => 'tab=manual_sales&manual_view=unpaid&kind=unpaid&view=records&' . $range,
    'missing-manual' => 'tab=manual_sales&fixture=unavailable&' . $range,
    'payments' => 'tab=payments&kind=paid&dimension=cart+to+cart&' . $range,
    'wallet' => 'tab=wallet&view=records&scope=outgoing&' . $range,
    'users' => 'tab=users&view=records&scope=members&' . $range,
    'activity' => 'tab=activity&' . $range,
    'cohorts' => 'tab=cohorts&kind=unused&dimension=UNSHOWN-FIXTURE&' . $range,
    'missing-cohorts' => 'tab=cohorts&fixture=unavailable&' . $range,
    'empty-cohorts' => 'tab=cohorts&period=custom&from=2025-01-01&to=2025-01-02',
    'deny-cohort-records' => 'tab=cohorts&view=records&' . $range,
    'deny-cohort-csv' => 'tab=cohorts&download=csv&' . $range,
    'deny-cohort-record-csv' => 'tab=cohorts&download=records&' . $range,
    'empty' => 'tab=sales&dimension=Unknown+Fixture&view=records&' . $range,
    'empty-scope' => 'tab=payments&view=records&scope=outgoing&' . $range,
    'error' => 'tab=activity&fixture=unavailable&' . $range,
    'bad-date' => 'tab=wallet&period=custom&from=2025-02-31&to=2025-03-01',
];

$root = sys_get_temp_dir() . '/core024-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . '/sessions', 0700);
reportPrepare($root . '/web');
try {
    $signatures = array_fill_keys(array_keys($cases), []);
    $orderedCases = $cases;
    $unavailableCases = [];
    $ciDatabase = null;
    if (reportUsesCi()) {
        $ciDatabase = reportDatabase(readOnly: false);
        reportRequireFresh($ciDatabase);
        reportSeedBase($ciDatabase);
        // Assert missing sources against the actual incomplete schema before adding them.
        $unavailableCases = array_filter($cases, static fn (string $query): bool => str_contains($query, 'fixture=unavailable'));
        $orderedCases = $unavailableCases + $cases;
    }

    foreach ($orderedCases as $case => $query) {
        if ($ciDatabase !== null && !isset($unavailableCases[$case])) {
            reportSeedSources($ciDatabase);
            $ciDatabase = null;
        }
        $result = json_decode(reportInspect($root, $query), true, flags: JSON_THROW_ON_ERROR);
        $doc = reportDocument($result['html']);
        $signatures[$case] = reportSignature($doc, $result['queries'], $case === 'missing-manual') + ['code' => $result['code']];
        reportSame($result['code'], str_starts_with($case, 'deny-') ? 400 : 200, "$case original HTTP status");
        reportSame((bool) array_filter($result['queries'], static fn (string $sql): bool => preg_match('/\A(?:UPDATE|DELETE|INSERT|CREATE|ALTER)\b/i', $sql) === 1),
            false, "$case report fixture is read only");
        if ($action === '--capture') continue;
        $context = $doc->query('//section[@id="report-summary"]')->item(0);
        reportSame($context !== null, true, "$case context present");
        if ($case === 'jalali') {
            reportSame($doc->query('//*[@data-context="range"]')->item(0)->textContent, '۱۴۰۴/۰۳/۲۴ تا ۱۴۰۴/۰۳/۲۶', 'Persian input resolves and displays in Tehran');
        }
        if ($case === 'sales-records') {
            reportSame($doc->query('//table[@class="aw-table aw-records"]/tbody/tr')->length, 5, 'Second record page');
            reportSame($doc->query('//*[@data-context="dimension"]')->item(0)->textContent, 'Fixture + & Plan', 'Resolved encoded dimension');
            $url = $doc->query('//a[@data-report-return]')->item(0)->getAttribute('href');
            parse_str(parse_url($url, PHP_URL_QUERY), $params);
            reportSame($params, ['tab' => 'sales', 'kind' => 'purchase', 'dimension' => 'Fixture + & Plan', 'group_by' => 'product',
                'period' => 'custom', 'from' => '2025-06-14', 'to' => '2025-06-16'], 'Return retains resolved filters and drops record state');
        }
        if (str_starts_with($case, 'deny-') || in_array($case, ['cohorts', 'missing-cohorts', 'empty-cohorts'], true)) {
            reportSame($doc->query('//main//a[contains(@href,"download=") or contains(@href,"view=records")]')->length, 0, 'Cohorts remain aggregate-only');
        }
        if ($case === 'cohorts') {
            reportSame(str_contains($context->textContent, 'UNSHOWN-FIXTURE'), false, 'Cohort context has no dimension or person');
        }
        if ($case === 'missing-cohorts' || $case === 'empty-cohorts') {
            $notice = $case === 'missing-cohorts' ? 'منابع ثبت‌نام یا تاریخچهٔ خرید' : 'ثبت‌نامی با زمان معتبر پیدا نشد';
            reportSame(str_contains($doc->query('//main')->item(0)->textContent, $notice), true, "$case shows its own notice");
            reportSame($doc->query('//dl[@class="aw-cohorts__metrics"]')->length, $case === 'missing-cohorts' ? 0 : 1,
                "$case distinguishes unavailable evidence from observed zero");
        }
        if ($case === 'missing-manual') {
            $values = array_map(static fn (DOMElement $node): string => trim($node->textContent),
                iterator_to_array($doc->query('//main//a[contains(@class,"aw-metric")]//strong')));
            reportSame($values, ['—','—','—'], 'Unavailable source shows no numeric zeros');
        }
        if ($case === 'empty' || $case === 'empty-scope') {
            reportSame($doc->query('//a[@data-report-return]')->length, 1, 'Empty records still have a return path');
        }
        if ($case === 'bad-date') {
            reportSame($doc->query('//*[@data-context="range"]')->length, 0, 'Invalid date does not show applied range');
        }
    }

    foreach (['csv' => 'download=csv', 'records-csv' => 'download=records', 'members-csv' => 'download=records&scope=members'] as $case => $query) {
        $output = reportInspect($root, $sale . '&' . $query);
        reportSame(str_starts_with($output, "\xef\xbb\xbf"), true, "$case UTF-8 BOM");
        $signatures[$case] = $output;
    }
    if ($action === '--capture') {
        echo json_encode($signatures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    printf("CORE-024 report context passed on PHP %s (%d rendered pages, 3 CSV responses).\n", PHP_VERSION, count($cases));
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($root);
}
