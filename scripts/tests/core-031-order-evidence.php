<?php

declare(strict_types=1);

use Faoxima\Admin\Telegram\Handlers\AdminOrderDirectory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Orders\Presentation\OrderEvidence;

require_once __DIR__ . '/core-015-order-presentation.php';

final class EvidenceFixturePdo extends PDO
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
}

function evidenceSeed(): PDO
{
    $pdo = orderFixtureDatabase();
    $pdo->exec(<<<'SQL'
        INSERT INTO Payment_report VALUES
            (42, 'paid-receipt', '505', 'paid', '1250', '1750000040', 'cart to cart', 'getextenduser|41'),
            (43, 'unknown-receipt', '505', 'done', '1250', '1750000050', 'cart to cart', 'getconfigafterpay|41')
        SQL);
    return $pdo;
}

function evidenceDatabase(): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN');
    if ($dsn === false) {
        return evidenceSeed();
    }
    if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_031_order_evidence;charset=utf8mb4') {
        throw new InvalidArgumentException('Use the isolated CORE-031 fixture database.');
    }
    return new EvidenceFixturePdo($dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function evidenceInitializeNative(PDO $target): void
{
    orderSame([], $target->query('SHOW FULL TABLES')->fetchAll(), 'CORE-031 fixture database must be empty');
    $seed = evidenceSeed();
    // Import only the existing synthetic CORE-015 table shapes and rows for native execution.
    foreach (['admin', 'setting', 'user', 'marzban_panel', 'support_message', 'invoice', 'service_other', 'Payment_report'] as $table) {
        $schema = $seed->query("PRAGMA table_info($table)")->fetchAll();
        $columns = [];
        foreach ($schema as $column) {
            $type = match ($column['type']) {
                'TEXT' => 'VARCHAR(512)',
                'INTEGER' => 'BIGINT',
                default => throw new LogicException('Unexpected fixture column type'),
            };
            $columns[] = $column['name'] . ' ' . $type;
        }
        $target->exec("CREATE TABLE $table (" . implode(', ', $columns) . ')');
        $insert = $target->prepare("INSERT INTO $table VALUES (" . implode(', ', array_fill(0, count($columns), '?')) . ')');
        foreach ($seed->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_NUM) as $row) {
            $insert->execute($row);
        }
    }
}

function evidenceJson(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// Child renders the actual page with the same session/bootstrap fixtures as CORE-015.
if (($argv[1] ?? '') === '--page') {
    [, , $root, $page, $role, $query] = $argv;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($query, $_GET);
    session_save_path($root);
    orderFixtureSession($role);
    if (($_GET['lookup'] ?? '') === 'fixture-private' && $role === 'admin') {
        $_SESSION['invoice_service_lookups']['fixture-private'] = ['term' => 'order:41', 'until' => time() + 60];
    }
    ob_start();
    $queries = orderWebPage($root, $page);
    $html = ob_get_clean();
    // CSRF is random per process; preserve its field, location and equality across forms.
    $html = str_replace(Csrf::fx_csrf_token(), 'FIXTURE_CSRF_TOKEN', $html);
    echo evidenceJson(['html' => $html, 'queries' => $queries]), PHP_EOL;
    session_destroy();
    exit;
}

function evidencePage(string $root, array $view): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--page', $root, ...$view], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to render a CORE-031 fixture page.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    orderSame(0, proc_close($process), 'Web child process status');
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function evidenceTelegram(string $callback): array
{
    global $pdo;
    $pdo = evidenceDatabase();
    $pdo->queries = [];
    unset($GLOBALS['core015Reply']);
    orderSame(true, AdminOrderDirectory::handle($pdo, 101, $callback, [], ['step' => 'home']), 'Existing directory callback');
    return ['reply' => $GLOBALS['core015Reply'], 'queries' => $pdo->queries];
}

$inspect = ($argv[1] ?? '') === '--inspect';
$pdo = evidenceDatabase();
$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
if ($driver === 'mysql') {
    evidenceInitializeNative($pdo);
}

$root = sys_get_temp_dir() . '/core031-' . bin2hex(random_bytes(6));
orderPrepareWeb($root);
file_put_contents($root . '/config.php', '<?php $pdo = evidenceDatabase(); $adminnumber = "101";');
try {
    $date = 'dfrom=1404%2F03%2F24&dto=1404%2F03%2F26';
    $views = [
        'invoice-admin' => ['invoice.php', 'admin', ''],
        'invoice-page-2' => ['invoice.php', 'admin', 'p=2'],
        'invoice-staff' => ['invoice.php', 'staff', ''],
        'invoice-scope' => ['invoice.php', 'admin', "q=tg%3A303&status=unpaid&location=" . rawurlencode('تهران') . "&min_price=1&$date&p=8"],
        'invoice-private' => ['invoice.php', 'admin', 'lookup=fixture-private'],
        'operations-admin' => ['service.php', 'admin', ''],
        'operations-page-2' => ['service.php', 'admin', 'p=2'],
        'operations-staff' => ['service.php', 'staff', 'state=open'],
        'operations-scope' => ['service.php', 'staff', "q=404&status=extra_user&state=open&$date"],
        'operations-empty' => ['service.php', 'admin', 'status=extends_not_user'],
    ];
    $pages = array_map(static fn (array $view): array => evidencePage($root, $view), $views);

    $callbacks = [
        'buy-paid' => 'oadm_d:i:41:buy:t:d:1',
        'buy-active' => 'oadm_d:i:order-active:buy:t:d:1',
        'buy-pending' => 'oadm_d:i:order-pending:buy:t:d:1',
        'buy-unknown' => 'oadm_d:i:order-unknown:buy:t:d:1',
        'op-paid' => 'oadm_d:o:41:renew:t:d:1',
        'op-done' => 'oadm_d:o:45:extra:t:d:1',
        'receipt-waiting' => 'oadm_d:r:41:receipts:t:d:1',
        'receipt-paid' => 'oadm_d:r:42:receipts:t:d:1',
        'receipt-unknown' => 'oadm_d:r:43:receipts:t:d:1',
        'missing' => 'oadm_d:r:0:receipts:t:d:3',
        'list' => 'oadm:open:t:d:1',
    ];
    $telegram = array_map(evidenceTelegram(...), $callbacks);
} finally {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
}

if ($inspect) {
    echo evidenceJson(['pages' => $pages, 'telegram' => $telegram]), PHP_EOL;
    exit;
}

$base = ['pages' => [], 'telegram' => []];
foreach ($pages as $key => $capture) {
    $html = preg_replace('~<br><small class="text-muted" data-order-evidence="[a-z_]+">[^<]*</small>~u', '', $capture['html']);
    // Keep full original forms and table cells; exclude only session-dependent script nonces.
    preg_match_all('~<form\b.*?</form>|<table\b.*?</table>|<a\b[^>]*>.*?</a>~s', $html, $parts);
    $base['pages'][$key] = ['markup' => $parts[0], 'queries' => $capture['queries']];
}
foreach ($telegram as $key => $capture) {
    $capture['reply'][1] = preg_replace('/\nℹ️ شواهد: [^\n]*/u', '', $capture['reply'][1]);
    $base['telegram'][$key] = $capture;
}
$digest = hash('sha256', evidenceJson($base));
if (($argv[1] ?? '') === '--capture') {
    echo evidenceJson($base), PHP_EOL, $digest, PHP_EOL;
    exit;
}

orderSame('8b32c8204d18c4f4fa6806d86dbef9d374e9fc7a5d3e07dd2ca212a1e3d259d8',
    $digest, 'SETUP-026 SQL, markup and callbacks');
$matrix = [
    ['i', 'purchase', 'paid', 'purchase_payment'],
    ['i', 'purchase', 'Unpaid', 'awaiting_payment'],
    ['i', 'purchase', 'pending', 'purchase_pending'],
    ['i', 'purchase', 'manual_review', 'review'],
    ['i', 'purchase', 'nm_refund_pending', 'refund_review'],
    ['i', 'purchase', 'disabledn', 'subscription'],
    ['i', 'purchase', 'active', 'subscription'],
    ['i', 'purchase', 'done', 'unknown'],
    ['i', 'receipt', 'paid', 'unknown'],
    ['o', 'extra_user', 'paid', 'operation_payment'],
    ['o', 'wallet_renewal', 'completed', 'operation_complete'],
    ['o', 'extra_time_user', 'applying', 'operation_pending'],
    ['o', 'transfertouser', 'review', 'review'],
    ['o', 'change_location', 'failed', 'closed'],
    ['o', '<inject>', 'done', 'unknown'],
    ['o', 'extra_user', 'active', 'unknown'],
    ['r', 'receipt', 'paid', 'receipt_payment'],
    ['r', 'receipt', 'waiting', 'receipt_review'],
    ['r', 'receipt', 'processing', 'receipt_pending'],
    ['r', 'receipt', 'AwaitingHash', 'awaiting_payment'],
    ['r', 'receipt', 'reconciling', 'review'],
    ['r', 'receipt', 'expired', 'closed'],
    ['r', 'receipt', 'done', 'unknown'],
    ['r', 'receipt', null, 'unknown'],
    ['r', 'receipt', "paid\xff", 'unknown'],
    ['r', 'receipt', '<i>paid</i>', 'unknown'],
    ['r', 'receipt', ['paid'], 'unknown'],
    ['?', 'purchase', 'paid', 'unknown'],
];
foreach ($matrix as [$source, $kind, $raw, $state]) {
    $evidence = OrderEvidence::fromRecord($source, $kind, $raw);
    orderSame($state, $evidence['state'], 'Source, kind and state classification');
    orderSame(false, str_contains($evidence['note'], '<'), 'Plain operator guidance contains no raw markup');
}

foreach ([
    'invoice-admin' => ['awaiting_payment', 'unknown', 'purchase_pending', 'subscription', 'purchase_payment'],
    'invoice-page-2' => ['purchase_payment'],
    'invoice-staff' => ['awaiting_payment', 'unknown', 'purchase_pending', 'subscription', 'purchase_payment'],
    'invoice-scope' => ['awaiting_payment'],
    'invoice-private' => ['purchase_payment'],
    'operations-admin' => ['unknown', 'operation_complete', 'review', 'closed', 'operation_pending'],
    'operations-page-2' => ['operation_payment'],
    'operations-staff' => ['review', 'operation_pending'],
    'operations-scope' => ['operation_pending'],
    'operations-empty' => [],
] as $key => $states) {
    preg_match_all('/data-order-evidence="([a-z_]+)"/', $pages[$key]['html'], $matches);
    orderSame($states, $matches[1], "Only selected rows get correct evidence in $key");
}
foreach ([
    'buy-paid' => ['i', 'purchase', 'paid'],
    'buy-active' => ['i', 'purchase', 'active'],
    'buy-pending' => ['i', 'purchase', 'pending'],
    'buy-unknown' => ['i', 'purchase', 'unknown'],
    'op-paid' => ['o', 'extend_user', 'paid'],
    'op-done' => ['o', 'extra_user', 'done'],
    'receipt-waiting' => ['r', 'receipt', 'waiting'],
    'receipt-paid' => ['r', 'receipt', 'paid'],
    'receipt-unknown' => ['r', 'receipt', 'done'],
] as $key => $args) {
    orderSame(true, str_contains($telegram[$key]['reply'][1], 'ℹ️ شواهد: ' . OrderEvidence::fromRecord(...$args)['note']),
        "Telegram uses the same evidence for $key");
}
foreach (['missing', 'list'] as $key) {
    orderSame(false, str_contains($telegram[$key]['reply'][1], 'ℹ️ شواهد:'), 'No evidence without a detail row');
}

printf("CORE-031 recorded order evidence passed (PHP %s, %s, %d web views and %d Telegram callbacks).\n",
    PHP_VERSION, $driver, count($pages), count($telegram));
