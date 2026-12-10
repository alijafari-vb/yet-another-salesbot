<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\DiscountCodeView;
use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function codeSame(mixed $actual, mixed $expected, string $where): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($where . ': ' . var_export($actual, true));
    }
}

final class CodeFixturePdo extends PDO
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

function codeDatabase(): CodeFixturePdo
{
    $pdo = new CodeFixturePdo('sqlite::memory:', options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec(<<<'SQL'
        CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER);
        INSERT INTO admin VALUES
            ('101','fixture-admin','administrator','fixture-hash',NULL,0),
            ('102','fixture-support','support','fixture-hash',NULL,0),
            ('103','fixture-seller','seller','fixture-hash',NULL,0);
        CREATE TABLE setting (redis_enabled TEXT);
        INSERT INTO setting VALUES ('0');
        CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
        CREATE TABLE invoice (time_sell TEXT, status TEXT, name_product TEXT);
        CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
        CREATE TABLE marzban_panel (id INTEGER, code_panel TEXT, name_panel TEXT, type TEXT, position INTEGER);
        INSERT INTO marzban_panel VALUES (1,'east','پنل شرق','marzban',1);
        CREATE TABLE category (id INTEGER, remark TEXT, position INTEGER);
        INSERT INTO category VALUES (1,'standard',1);
        CREATE TABLE DiscountSell (
            id INTEGER, codeDiscount TEXT, price TEXT, limitDiscount TEXT, agent TEXT, usefirst TEXT, useuser TEXT,
            code_product TEXT, code_panel TEXT, time TEXT, type TEXT, usedDiscount TEXT, section TEXT, value_type TEXT,
            target_user TEXT, status TEXT, targeting_mode TEXT, code_category TEXT
        );
        INSERT INTO DiscountSell VALUES
            (8,'FIX-D-OLD','25','2','n','1','1','all','/all','1750000110','buy','2','buy','percent','fixture & target','active','category','standard'),
            (7,'FIX-D-UNLIMITED','500','0','f','0','0','all','east','0','extend','0','extend','amount','fixture & target','active','panel','all'),
            (6,'FIX-D-LEGACY','0','1e3','allusers','0','0','all','/all','bad','all','','all','free','fixture & target','expired','none','all'),
            (5,'FIX-D-FUTURE','20','9007199254740993','n2','0','0','all','/all','4102444800','all','9007199254740992','all','percent','fixture & target','active','none','all'),
            (4,'FIX-D-COUNTER','10','12','allusers','0','0','all','/all','','all',NULL,'all','percent','fixture & target','active','none','all'),
            (3,'FIX-D-LATER','10','3','allusers','0','0','all','/all','1750000070','all','0','all','percent','fixture & target','active','none','all'),
            (2,'FIX-D-LOWER','10','5','allusers','0','0','all','/all','1750000060','all','1','all','percent','fixture & target','active','none','all'),
            (1,'FIX-D-FIRST','10','0','allusers','0','0','all','/all','0','all','0','all','percent','fixture & target','active','none','all');
        CREATE TABLE Discount (
            id INTEGER, code TEXT, price TEXT, limituse TEXT, limitused TEXT, target_user TEXT, expire_at TEXT, status TEXT
        );
        INSERT INTO Discount VALUES
            (8,'FIX-G-OLD','3500','3','4','fixture & target','1750000100','active'),
            (7,'FIX-G-UNCAPPED','2500',NULL,'0','fixture & target',NULL,'active'),
            (6,'FIX-G-LEGACY','1500','-1','broken','fixture & target','malformed','active'),
            (5,'FIX-G-FUTURE','1600','1','1','fixture & target','4102444800','expired'),
            (4,'FIX-G-COUNTER','750','','','fixture & target','0','active'),
            (3,'FIX-G-LATER','600','2','1','fixture & target','1750000070','active'),
            (2,'FIX-G-LOWER','500','2','0','fixture & target','1750000060','active'),
            (1,'FIX-G-FIRST','400','0','0','fixture & target','0','active');
        SQL);
    $pdo->queries = [];
    return $pdo;
}

final class CodeFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function codeSession(string $role): void
{
    [$id, $username, $rule] = match ($role) {
        'support' => ['102', 'fixture-support', 'support'],
        'seller' => ['103', 'fixture-seller', 'seller'],
        default => ['101', 'fixture-admin', 'administrator'],
    };
    Csrf::fx_session_start();
    PanelAccess::authenticate(['id_admin' => $id, 'username' => $username, 'rule' => $rule, 'password_hash' => 'fixture-hash']);
    $_SESSION['__faoxima_schema_ok'] = 1;
}

function codePrepare(string $root): void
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
    foreach (['discounts.php', 'header.php'] as $name) {
        copy($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    file_put_contents($root . '/config.php', '<?php $pdo = codeDatabase(); $adminnumber = "101";');
    file_put_contents($root . '/.core023-fixture', '');
}

function codePage(string $root): array
{
    global $pdo;
    if (!is_file($root . '/.core023-fixture')) {
        throw new RuntimeException('Missing synthetic fixture marker.');
    }
    class_alias(CodeFixtureAdGate::class, AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/discounts.php';
    require $root . '/panel/discounts.php';
    return $pdo->queries;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !is_file($root . '/.core023-fixture') || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(404);
        return true;
    }
    if ($path === '/fixture-session') {
        codeSession((string) ($_GET['role'] ?? 'admin'));
        header('Location: /panel/discounts.php', true, 303);
        return true;
    }
    if ($path === '/panel/discounts.php') {
        codePage($root);
        return true;
    }
    if (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._-]+\z~', $path)) {
        return false;
    }
    http_response_code(404);
    return true;
}

$action = $argv[1] ?? '';
if ($action === '--prepare-web') {
    codePrepare($argv[2]);
    exit;
}
if ($action === '--inspect') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($argv[3], $_GET);
    session_save_path($argv[2] . '/sessions');
    codeSession('admin');
    ob_start();
    $queries = codePage($argv[2] . '/web');
    $html = ob_get_clean();
    echo json_encode(['html' => $html, 'queries' => $queries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function codeInspect(string $root, string $query): array
{
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=E_ALL', __FILE__, '--inspect', $root, $query],
        [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not launch the code fixture.');
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    codeSame(proc_close($process), 0, 'Fixture process status');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function codeDocument(string $html): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
}

function codeSignature(DOMXPath $doc, array $queries): array
{
    // Form comparison includes the CSRF field contract and excludes only its ephemeral value.
    foreach ($doc->query('//input[@name="_csrf"]') as $token) {
        if ($token->getAttribute('value') !== '') $token->setAttribute('value', 'fixture-present');
    }
    $rows = [];
    foreach (['discountsTable', 'giftsTable'] as $id) {
        $rows[$id] = [];
        foreach ($doc->query("//table[@id='$id']//tr[@data-detail-row]") as $row) {
            $cells = $doc->query('./td[not(@data-label="سقف کل" or @data-label="تعداد استفاده" or @data-label="انقضا و مصرف")]', $row);
            $rows[$id][trim($doc->query('.//code', $row)->item(0)->textContent)] = array_map(
                static fn (DOMElement $cell): string => $cell->C14N() ?: '',
                iterator_to_array($cells),
            );
        }
    }
    $forms = array_map(static fn (DOMElement $form): string => $form->C14N() ?: '',
        iterator_to_array($doc->query('//form')));
    $links = array_map(static fn (DOMElement $link): string => $link->getAttribute('href'),
        iterator_to_array($doc->query('//a[@href][not(@data-code-reset)]')));
    return compact('queries', 'rows', 'forms', 'links');
}

$scenarios = [
    'default' => ['', [8, 7, 6, 5, 4], [8, 7, 6, 5, 4]],
    'discount-next' => ['p1=2', [3, 2, 1], [8, 7, 6, 5, 4]],
    'gift-next' => ['p2=2', [8, 7, 6, 5, 4], [3, 2, 1]],
    'both-next' => ['p1=2&p2=2&q1=fixture+%26+target&q2=fixture+%26+target', [3, 2, 1], [3, 2, 1]],
    'search-date' => ['q1=FIX-D-OLD&dfrom1=1404%2F03%2F24&dto1=1404%2F03%2F26&p2=2&q2=fixture+%26+target', [8], [3, 2, 1]],
    'gift-date' => ['q2=FIX-G-OLD&dfrom2=1404%2F03%2F24&dto2=1404%2F03%2F26&p1=2&q1=fixture+%26+target', [3, 2, 1], [8]],
    'no-match' => ['q1=fixture-absent&q2=fixture-absent', [], []],
];

$root = sys_get_temp_dir() . '/core023-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . '/sessions', 0700);
codePrepare($root . '/web');
try {
    $signatures = [];
    foreach ($scenarios as $case => [$query, $discountIds, $giftIds]) {
        $result = codeInspect($root, $query);
        $doc = codeDocument($result['html']);
        $signature = codeSignature($doc, $result['queries']);
        $signatures[$case] = $signature;
        foreach (['discountsTable' => ['D', $discountIds], 'giftsTable' => ['G', $giftIds]] as $id => [$kind, $ids]) {
            $actualIds = array_map(static fn (DOMElement $node): int => (int) $node->getAttribute('value'),
                iterator_to_array($doc->query("//table[@id='$id']//input[@name='ids[]']")));
            codeSame($actualIds, $ids, "$case $kind ordered IDs");
        }
        codeSame(count(array_filter($signature['queries'], static fn (string $sql): bool => preg_match('/\ASELECT (?:COUNT\(\*\)|\*) FROM Discount(?:Sell)? WHERE/', $sql) === 1)),
            4, "$case independent list statements");
        codeSame((bool) array_filter($signature['queries'], static fn (string $sql): bool => preg_match('/\A(?:UPDATE|DELETE|INSERT|CREATE|ALTER)\b/i', $sql) === 1),
            false, "$case read path");
        if ($action === '--capture') continue;
        if ($case === 'default') {
            $states = static fn (string $table): array => array_map(static fn (DOMElement $node): string => $node->getAttribute('data-expiry-state'),
                iterator_to_array($doc->query("//table[@id='$table']//dl[@data-expiry-state]")));
            codeSame($states('discountsTable'), ['elapsed', 'none', 'unknown', 'scheduled', 'none'], 'Discount evidence rendered');
            codeSame($states('giftsTable'), ['elapsed', 'none', 'unknown', 'scheduled', 'none'], 'Gift evidence rendered');
            foreach (['discount-codes' => ['۲', '۱', '۲'], 'gift-codes' => ['۲', '۲', '۲']] as $id => $expected) {
                $values = array_map(static fn (DOMElement $node): string => $node->textContent,
                    iterator_to_array($doc->query("//div[@id='$id']//dd[@data-code-count]")));
                codeSame($values, $expected, "$id current-page recorded summary");
                $summary = $doc->query("//div[@id='$id']//div[@class='code-lifecycle-summary']")->item(0)->textContent;
                codeSame(str_contains($summary, 'fixture'), false, "$id summary contains no code or user identity");
            }
        }
        if ($case === 'search-date' || $case === 'gift-date') {
            $reset = $case === 'search-date' ? 'gift' : 'discount';
            $keep = $case === 'search-date' ? '1' : '2';
            $href = $doc->query("//a[@data-code-reset='$reset']")->item(0)->getAttribute('href');
            parse_str(parse_url($href, PHP_URL_QUERY), $params);
            codeSame($params, ["dfrom$keep" => '1404/03/24', "dto$keep" => '1404/03/26', "q$keep" => 'FIX-' . ($keep === '1' ? 'D' : 'G') . '-OLD'],
                'Reset retains the other list’s date and search');
        }
        if ($case === 'both-next') {
            $href = $doc->query("//a[@data-code-reset='discount']")->item(0)->getAttribute('href');
            codeSame($href, 'discounts.php?q2=fixture+%26+target&p2=2#discount-codes', 'Encoded other search and page retained');
        }
    }
    if ($action === '--capture') {
        echo json_encode($signatures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }

    foreach ([false => ['time', 'limitDiscount', 'usedDiscount'], true => ['expire_at', 'limituse', 'limitused']] as $gift => [$expiry, $cap, $used]) {
        $row = [$expiry => '1750000110', $cap => '000002', $used => '2'];
        $now = 1750000110;
        codeSame(DiscountCodeView::record($row, (bool) $gift, $now - 1)['expiryState'], 'scheduled', 'Just before expiry');
        codeSame(DiscountCodeView::record($row, (bool) $gift, $now)['expiryState'], 'elapsed', 'At exact expiry');
        codeSame(DiscountCodeView::record($row, (bool) $gift, $now + 1)['expiryState'], 'elapsed', 'Just after expiry');
        codeSame(DiscountCodeView::record($row, (bool) $gift, $now)['exhausted'], true, 'At exact cap');
        codeSame(DiscountCodeView::record([], (bool) $gift, $now), [
            'expiryState' => 'unknown', 'expiry' => null, 'cap' => null, 'used' => null, 'exhausted' => false, 'storedExpired' => false,
        ], 'Absent fields are unknown');
        $wide = DiscountCodeView::record([$expiry => null, $cap => '9007199254740993', $used => '9007199254740992'], (bool) $gift, $now);
        codeSame([$wide['expiryState'], $wide['exhausted']], ['none', false], 'Null expiry plus no float rounding near a large cap');
    }
    printf("CORE-023 discount code view passed on PHP %s (%d rendered pages).\n", PHP_VERSION, count($scenarios));
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($root);
}
