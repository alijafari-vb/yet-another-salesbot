<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages {
    // Freeze the existing stale-reservation cutoff for baseline/candidate SQL comparisons.
    function time(): int
    {
        return 1760000000;
    }
}

namespace {
    use Faoxima\Admin\Web\Pages\StockShelfView;
    use Faoxima\Admin\Web\Support\AdRedirect;
    use Faoxima\Admin\Web\Support\Csrf;
    use Faoxima\Admin\Web\Support\PanelAccess;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    function shelfSame(mixed $actual, mixed $expected, string $where): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($where . ': ' . var_export($actual, true));
        }
    }

    final class ShelfFixturePdo extends PDO
    {
        public array $queries = [];

        public function __construct(private string $scenario)
        {
            parent::__construct('sqlite::memory:', options: [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->queries[] = $query;
            $query = str_replace('INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME =',
                "sqlite_master WHERE type = 'table' AND name =", $query);
            return parent::prepare($query, $options);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $this->queries[] = $query;
            if ($this->scenario === 'counts-unavailable' && str_contains($query, 'GROUP BY shelf_id, status')) {
                throw new PDOException('Synthetic inventory count unavailable.');
            }
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }

        public function exec(string $statement): int|false
        {
            $this->queries[] = $statement;
            return parent::exec($statement);
        }
    }

    function shelfDatabase(): ShelfFixturePdo
    {
        $scenario = $_GET['fixture'] ?? '';
        $scenario = is_string($scenario) ? $scenario : '';
        $pdo = new ShelfFixturePdo($scenario);
        $pdo->exec(<<<'SQL'
            CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER);
            INSERT INTO admin VALUES
                ('101','fixture-admin','administrator','fixture-hash',NULL,0),
                ('102','fixture-support','support','fixture-hash',NULL,0),
                ('103','fixture-seller','seller','fixture-hash',NULL,0);
            CREATE TABLE setting (redis_enabled TEXT);
            INSERT INTO setting VALUES ('0');
            CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
            CREATE TABLE invoice (id_invoice TEXT, username TEXT, name_product TEXT, time_sell TEXT, status TEXT);
            CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
            CREATE TABLE marzban_panel (code_panel TEXT, name_panel TEXT, type TEXT, national_net_status TEXT);
            INSERT INTO marzban_panel VALUES
                ('east','پنل شرق','marzban','on_national_net'),
                ('west','West Node','rebecca','on_national_net');
            CREATE TABLE product (
                id INTEGER, code_product TEXT, name_product TEXT, Volume_constraint TEXT, Service_time TEXT, price_product TEXT, Location TEXT
            );
            INSERT INTO product VALUES (1,'standard','پلن استاندارد','20','30','4500','/all');
            CREATE TABLE nm_stock_shelves (
                id INTEGER, name TEXT, source_codepanel TEXT, stock_codepanel TEXT, codeproduct TEXT, product_name TEXT,
                volume_gb REAL, service_days INTEGER, price INTEGER, status TEXT
            );
            CREATE TABLE nm_config_stock (
                id INTEGER, shelf_id INTEGER, status TEXT, assigned_user TEXT, assigned_invoice TEXT, assigned_mode TEXT,
                reserved_at INTEGER, delivered_at INTEGER, content TEXT, sub_link TEXT
            );
            SQL);
        if ($scenario === 'schema-missing') {
            $pdo->exec('DROP TABLE nm_config_stock');
        } elseif ($scenario !== 'empty') {
            $pdo->exec(<<<'SQL'
                INSERT INTO nm_stock_shelves VALUES
                    (1,'Northern','west','west','standard','پلن اقتصادی',20,30,4500,'active'),
                    (2,'شرق اصلی','east','east','standard','پلن استاندارد',20,30,4500,'active'),
                    (3,'غرب رزرو','west','west','standard','پلن ماهانه',10,30,5500,'active'),
                    (4,'انبار غیرفعال','east','east','standard','پلن ویژه',30,30,6000,'disabled'),
                    (5,'بدون آمار','auto','auto','standard','پلن نمونه',0,30,1000,'active'),
                    (6,'Backup & archive','retired-source','retired-source','standard',NULL,0,0,0,'legacy');
                INSERT INTO nm_config_stock VALUES
                    (21,2,'active','','','',NULL,NULL,'',''),
                    (22,2,'reserved','','','',1,NULL,'',''),
                    (23,2,'reserved','','','',1760000000,NULL,'',''),
                    (31,3,'delivered','','','',NULL,NULL,'',''),
                    (41,4,'active','','','',NULL,NULL,'',''),
                    (42,4,'active','','','',NULL,NULL,'',''),
                    (61,6,'disabled','','','',NULL,NULL,'','');
                SQL);
            if ($scenario === 'large') {
                $insertShelf = $pdo->prepare("INSERT INTO nm_stock_shelves VALUES (?, ?, 'east', 'east', 'standard', 'پلن نمونه', 20, 30, 4500, 'active')");
                $insertConfig = $pdo->prepare("INSERT INTO nm_config_stock VALUES (?, ?, 'active', '', '', '', NULL, NULL, '', '')");
                for ($i = 7; $i <= 500; ++$i) {
                    $insertShelf->execute([$i, 'Bulk sample ' . $i]);
                    if ($i % 2 === 0) $insertConfig->execute([1000 + $i, $i]);
                }
            }
        }
        $pdo->queries = [];
        return $pdo;
    }

    final class ShelfFixtureAdGate
    {
        public static function _ax_domain(): string
        {
            return '';
        }
    }

    function shelfSession(string $role): void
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

    function shelfPrepare(string $root): void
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
        foreach (['stock.php', 'header.php'] as $name) {
            copy($repo . '/panel/' . $name, $root . '/panel/' . $name);
        }
        file_put_contents($root . '/config.php', '<?php $pdo = shelfDatabase(); $adminnumber = "101";');
        file_put_contents($root . '/.core022-fixture', '');
    }

    function shelfPage(string $root): array
    {
        global $pdo;
        if (!is_file($root . '/.core022-fixture')) {
            throw new RuntimeException('Missing synthetic fixture marker.');
        }
        class_alias(ShelfFixtureAdGate::class, AdRedirect::class);
        $_SERVER['SCRIPT_NAME'] = '/panel/stock.php';
        require $root . '/panel/stock.php';
        return $pdo->queries;
    }

    if (PHP_SAPI === 'cli-server') {
        $root = $_SERVER['DOCUMENT_ROOT'];
        $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            || !is_file($root . '/.core022-fixture') || $_SERVER['REQUEST_METHOD'] !== 'GET') {
            http_response_code(404);
            return true;
        }
        if ($path === '/fixture-session') {
            shelfSession((string) ($_GET['role'] ?? 'admin'));
            header('Location: /panel/stock.php', true, 303);
            return true;
        }
        if ($path === '/panel/stock.php') {
            shelfPage($root);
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
        shelfPrepare($argv[2]);
        exit;
    }
    if ($action === '--inspect') {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        parse_str($argv[3], $_GET);
        session_save_path($argv[2] . '/sessions');
        shelfSession('admin');
        ob_start();
        $queries = shelfPage($argv[2] . '/web');
        $html = ob_get_clean();
        echo json_encode(['html' => $html, 'queries' => $queries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }

    function shelfInspect(string $root, string $query): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=E_ALL', __FILE__, '--inspect', $root, $query],
            [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not launch the stock fixture.');
        }
        $json = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        shelfSame(proc_close($process), 0, 'Fixture process status');
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    function shelfDocument(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($dom);
    }

    function shelfSignature(DOMXPath $doc, array $queries): array
    {
        $cards = [];
        foreach ($doc->query('//div[@class="shelf-card"]') as $card) {
            $fields = [];
            foreach ($doc->query('.//div[@class="shelf-card__body"]/div[position() <= 4]', $card) as $field) {
                $fields[] = trim($field->textContent);
            }
            $cards[] = [
                trim($doc->query('.//div[@class="shelf-card__title"]', $card)->item(0)->textContent),
                $doc->query('.//a[@class="btn btn-sm btn-primary shelf-card__manage"]', $card)->item(0)->getAttribute('href'),
                $fields,
            ];
        }
        $forms = [];
        foreach ($doc->query('//form[@action="stock.php"]') as $form) {
            $controls = [];
            foreach ($doc->query('.//input | .//button | .//select | .//option | .//textarea', $form) as $control) {
                $attrs = [];
                foreach ($control->attributes as $attribute) {
                    $attrs[$attribute->name] = $attribute->value;
                }
                if (($attrs['name'] ?? '') === '_csrf') $attrs['value'] = $attrs['value'] !== '';
                $controls[] = [$control->nodeName, $attrs];
            }
            $forms[] = [$form->getAttribute('method'), $form->getAttribute('id'), $form->getAttribute('onsubmit'), $controls];
        }
        $links = array_map(static fn (DOMElement $a): string => $a->getAttribute('href'), iterator_to_array($doc->query('//a[@href]')));
        // The form signature above captures token presence. Normalize its value before capturing the existing detail HTML.
        foreach ($doc->query('//input[@name="_csrf"]') as $token) {
            $token->setAttribute('value', 'fixture-present');
        }
        $detail = array_map(static fn (DOMElement $row): string => $row->C14N() ?: '',
            iterator_to_array($doc->query('//div[contains(concat(" ", normalize-space(@class), " "), " config-row ")]')));
        return compact('queries', 'cards', 'forms', 'links', 'detail');
    }

    $cases = [
        'directory' => '', 'missing-counts' => 'fixture=counts-unavailable', 'empty' => 'fixture=empty',
        'missing-schema' => 'fixture=schema-missing', 'detail' => 'shelf=2',
        'filtered-detail' => 'shelf=2&cstatus=active', 'unknown-shelf' => 'shelf=999',
    ];
    $root = sys_get_temp_dir() . '/core022-' . bin2hex(random_bytes(6));
    mkdir($root, 0700);
    mkdir($root . '/sessions', 0700);
    shelfPrepare($root . '/web');
    try {
        $signatures = [];
        foreach ($cases as $case => $query) {
            $result = shelfInspect($root, $query);
            $doc = shelfDocument($result['html']);
            $signatures[$case] = shelfSignature($doc, $result['queries']);
            shelfSame(count(array_filter($result['queries'], static fn (string $sql): bool => str_starts_with($sql, 'UPDATE nm_config_stock'))),
                $case === 'missing-schema' ? 0 : 1, "$case retains prior stale-reservation maintenance only");
            if ($action === '--capture') continue;

            $cards = $doc->query('//div[@class="shelf-card"]');
            $expectedCards = in_array($case, ['directory', 'missing-counts', 'unknown-shelf'], true) ? 6 : 0;
            shelfSame($cards->length, $expectedCards, "$case shelf cards");
            shelfSame($doc->query('//div[@id="shelf-discovery-controls"][@hidden]')->length, $expectedCards ? 1 : 0,
                "$case enhancement hidden until JS initializes");
            if ($case === 'directory') {
                shelfSame(array_column($signatures[$case]['cards'], 1), ['stock.php?shelf=6','stock.php?shelf=5','stock.php?shelf=4',
                    'stock.php?shelf=3','stock.php?shelf=2','stock.php?shelf=1'], 'Original shelf IDs and order');
                $counts = array_map(static fn (DOMElement $card): string => $card->getAttribute('data-shelf-count'), iterator_to_array($cards));
                shelfSame($counts, ['0', '', '2', '0', '2', ''], 'Zero, missing and recorded positive evidence');
            }
            if ($case === 'missing-counts') {
                shelfSame($doc->query('//div[@data-shelf-count=""]')->length, 6, 'Unavailable count query stays unknown');
            }
            if ($case === 'empty') shelfSame(str_contains($result['html'], 'هنوز انباری ثبت نشده است.'), true, 'Existing empty inventory');
            if ($case === 'missing-schema') shelfSame(str_contains($result['html'], 'جدول‌های انبار هنوز ساخته نشده‌اند.'), true, 'Existing missing schema');
            if ($case === 'detail') shelfSame(count($signatures[$case]['detail']), 3, 'Existing selected-shelf detail rows');
        }
        if ($action === '--capture') {
            echo json_encode($signatures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            return;
        }

        $raw = ['status' => 'disabled', 'source_codepanel' => 'east'];
        shelfSame(StockShelfView::describe($raw, ['east' => 'پنل شرق'], ['active' => 3]),
            ['isActive' => false, 'source' => 'پنل شرق', 'activeCount' => 3], 'Inactive shelves preserve positive recorded count');
        shelfSame(StockShelfView::describe(['status' => 'active', 'source_codepanel' => 'auto'], [], null),
            ['isActive' => true, 'source' => 'خودکار', 'activeCount' => null], 'Missing evidence and automatic source');
        printf("CORE-022 stock shelf view passed on PHP %s (%d rendered pages).\n", PHP_VERSION, count($cases));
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
}
