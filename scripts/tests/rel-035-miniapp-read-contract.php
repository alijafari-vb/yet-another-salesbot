<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers {
    function time(): int
    {
        return \REL035_NOW;
    }
}

namespace Faoxima\Orders\Pricing {
    function time(): int
    {
        return \REL035_NOW;
    }
}

namespace Faoxima\Admin\Telegram {
    function telegram(string $action, array $parameters): array
    {
        $mode = $_SERVER['HTTP_X_REL035_MODE'] ?? '';
        $channel = \REL035_MEMBERSHIP_CHANNELS[$mode] ?? null;
        if ($channel === null || $action !== 'getChatMember' || $parameters !== ['chat_id' => $channel, 'user_id' => '10']) {
            throw new \RuntimeException('Unexpected fixture Telegram call');
        }
        $GLOBALS['rel035MembershipCalls'] = ($GLOBALS['rel035MembershipCalls'] ?? 0) + 1;
        return match ($mode) {
            'membership-left' => ['ok' => true, 'result' => ['status' => 'left']],
            'membership-recovered' => ['ok' => true, 'result' => ['status' => 'member']],
            'membership-failed', 'membership-cached-left' => [
                'ok' => false, 'error_code' => 400, 'description' => 'Synthetic lookup failure',
            ],
        };
    }
}

namespace {
    use Faoxima\Api\Runtime\Auth;
    use Faoxima\Api\Runtime\Input;
    use Faoxima\Api\Runtime\Logger;
    use Faoxima\Api\Runtime\MiniApp;
    use Faoxima\Orders\Pricing\ExchangeRates;

    const REL035_NOW = 1760000000;
    const REL035_DB = 'faoxima_rel_035_miniapp_read_contract';
    const REL035_PATH = '/api/miniapp.php';
    const REL035_MEMBERSHIP_CHANNELS = [
        'membership-left' => '@fixture_left',
        'membership-cached-left' => '@fixture_left',
        'membership-failed' => '@fixture_lookup',
        'membership-recovered' => '@fixture_lookup',
    ];

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    final class Rel035FixtureConnection extends PDO
    {
        public array $statements = [];

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->statements[] = $query;
            return parent::prepare($query, $options);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $this->statements[] = $query;
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }

        public function exec(string $statement): int|false
        {
            $this->statements[] = $statement;
            return parent::exec($statement);
        }
    }

    function rel035Check(bool $valid, string $test): void
    {
        if (!$valid) {
            throw new RuntimeException($test);
        }
    }

    function rel035Json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    function rel035Db(): Rel035FixtureConnection
    {
        $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
        $user = getenv('FAOXIMA_TEST_DB_USER');
        if (preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . REL035_DB . ';charset=utf8mb4\z/', $dsn, $match) !== 1
            || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535)) || $user === false || $user === '') {
            throw new InvalidArgumentException('Use the empty ' . REL035_DB . ' disposable loopback database.');
        }
        $pdo = new Rel035FixtureConnection($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3,
            PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
        rel035Check($pdo->query('SELECT DATABASE()')->fetchColumn() === REL035_DB
            && $pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Disposable anchor must match and be empty');
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    function rel035Token(string $name): string
    {
        return hash('sha256', 'REL-035 synthetic ' . $name);
    }

    function rel035Seed(PDO $pdo, string $mode): void
    {
        foreach ([
            'CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10), statusnamecustom VARCHAR(30), statusnoteforf VARCHAR(8),
                get_number VARCHAR(50), verifystart VARCHAR(30))',
            "INSERT INTO setting VALUES ('off', 'onnamecustom', '1', '', '')",
            'CREATE TEMPORARY TABLE admin (id_admin VARCHAR(40))',
            "INSERT INTO admin VALUES ('40')",
            'CREATE TEMPORARY TABLE channels (link VARCHAR(120))',
            'CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, agent VARCHAR(5), User_Status VARCHAR(30), joinchannel VARCHAR(20),
                pricediscount VARCHAR(14), number VARCHAR(30), verify INT)',
            "INSERT INTO user VALUES ('10', 'f', 'Active', 'active', '0', 'fixture-phone', 1),
                ('20', 'f', 'block', 'active', '0', 'fixture-phone', 1), ('30', 'n', 'Active', 'active', '0', 'none', 0),
                ('40', 'f', 'Active', 'active', '0', 'fixture-phone', 0)",
            str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Auth::sessionTableDefinition()),
        ] as $statement) {
            $pdo->exec($statement);
        }
        $sessions = $pdo->prepare('INSERT INTO miniapp_session VALUES (UNHEX(?), ?, ?)');
        foreach (['customer' => 10, 'blocked' => 20, 'other' => 30, 'admin' => 40, 'expired' => 10] as $name => $id) {
            $sessions->execute([hash('sha256', rel035Token($name)), $id, time() + ($name === 'expired' ? -60 : 600)]);
        }
        if (isset(REL035_MEMBERSHIP_CHANNELS[$mode])) {
            $pdo->prepare('INSERT INTO channels VALUES (?)')->execute([REL035_MEMBERSHIP_CHANNELS[$mode]]);
        } elseif ($mode === 'phone') {
            $pdo->exec("UPDATE setting SET get_number = 'onAuthenticationphone'");
        } elseif ($mode === 'verify') {
            $pdo->exec("UPDATE setting SET verifystart = 'onverify'");
        }

        if ($mode !== 'catalog-fault') {
            $pdo->exec("CREATE TEMPORARY TABLE marzban_panel (
                id INT PRIMARY KEY, position INT, code_panel VARCHAR(40), name_panel VARCHAR(80), type VARCHAR(30),
                status VARCHAR(16), agent VARCHAR(16), shop_features TEXT, MethodUsername VARCHAR(80), customvolume TEXT,
                hide_user TEXT, limit_panel VARCHAR(10) DEFAULT 'unlimited', ip_limit_guard VARCHAR(20), fx_pricing_config TEXT
            )");
            $panel = $pdo->prepare('INSERT INTO marzban_panel
                (id, position, code_panel, name_panel, type, status, agent, shop_features, MethodUsername, customvolume, hide_user,
                    ip_limit_guard, fx_pricing_config) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $enabled = '{"categorygeneral":"1","categorytime":"1"}';
            $disabled = '{"categorygeneral":"0","categorytime":"0"}';
            foreach ([
                [1, 1, 'grid', 'Fixture Grid', 'remnawave', 'active', 'f', $enabled, 'نام کاربری دلخواه', '{"f":1}', '[]', 'onipguard', null],
                [2, 2, 'plain', 'Fixture Plain', 'marzban', 'active', 'all', $disabled, '', '{}', '[]', '', null],
                [3, 0, null, 'Legacy Fixture', 'marzban', 'active', 'all', $disabled, '', '{}', '[]', '', null],
                [4, 1, 'hidden', 'Fixture Hidden', 'marzban', 'active', 'all', $enabled, '', '{}', '[10]', '', null],
                [5, 1, 'jovad', 'Fixture Jovad', 'jovadpanel', 'active', 'all', $enabled, '', '{}', '[]', '', null],
                [6, 1, 'inactive', 'Fixture Inactive', 'marzban', 'inactive', 'all', $enabled, '', '{}', '[]', '', null],
                [7, 1, 'manual', 'Fixture Manual', 'Manualsale', 'active', 'all', $enabled, '', '{}', '[]', '', null],
                [8, 1, 'other', 'Fixture Other Role', 'marzban', 'active', 'n', $enabled, '', '{}', '[]', '', null],
                [9, 0, 'fx', 'Fixture FX', 'marzban', 'inactive', 'all', $enabled, '', '{}', '[]', '',
                    '{"enabled":"1","base_rate":100,"manual_rate":150,"round_step":1000}'],
            ] as $row) {
                $panel->execute($row);
            }
        }

        foreach ([
            'CREATE TEMPORARY TABLE manualsell (codepanel VARCHAR(40), status VARCHAR(16))',
            'CREATE TEMPORARY TABLE category (id INT PRIMARY KEY, remark VARCHAR(80), position INT)',
            "INSERT INTO category VALUES (17, 'fixture-category', 1), (18, 'other-category', 0)",
            'CREATE TEMPORARY TABLE product (id INT PRIMARY KEY, code_product VARCHAR(40), name_product VARCHAR(80), note TEXT,
                price_product VARCHAR(40), role_prices TEXT, Volume_constraint VARCHAR(24), Service_time VARCHAR(12),
                category VARCHAR(80), Location VARCHAR(90), agent VARCHAR(30), position INT, hide_panel TEXT,
                ip_limit INT, symbolic_limit_enabled VARCHAR(10), symbolic_limit_users INT, hwid_limit INT)',
            "INSERT INTO product VALUES
                (1, 'fixture-offer', 'Fixture offer', NULL, '1250.45', NULL, '20.5', '60', 'fixture-category', '/all', 'n, f', 1, '[]', 3, '1', 2, 4),
                (2, NULL, NULL, NULL, '0', NULL, NULL, '0', '', 'Fixture Grid', 'allusers', 0, '[]', 0, '0', 0, 0),
                (3, 'other-role', 'Other role only', '', '99000', NULL, '10', '7', 'other-category', 'Fixture Grid', 'n', 1, '[]', 0, '0', 0, 0),
                (4, 'bad-time', 'Bad time', '', '1', NULL, '1', 'bad', '', 'Fixture Grid', 'f', 0, '[]', 0, '0', 0, 0)",
            'CREATE TEMPORARY TABLE textbot (id_text VARCHAR(100), text VARCHAR(150))',
        ] as $statement) {
            $pdo->exec($statement);
        }
        $GLOBALS['__fx_rate_memo'][FX_DEFAULT_PAIR] = ExchangeRates::fxRateRowToState(
            FX_DEFAULT_PAIR, ['rate' => 150, 'source' => 'fixture', 'fetched_at' => REL035_NOW - 10],
        );

        if ($mode !== 'ledger-fault') {
            $pdo->exec('CREATE TEMPORARY TABLE wallet_ledger (id INT PRIMARY KEY, id_user VARCHAR(30), direction VARCHAR(10), amount BIGINT,
                balance_after BIGINT, category VARCHAR(30), description VARCHAR(100), id_order VARCHAR(40), created_at TIMESTAMP)');
            $pdo->exec("INSERT INTO wallet_ledger VALUES
                (1, '10', 'credit', 1000, 1000, 'admin_credit', 'Synthetic note', 'fixture-ledger', FROM_UNIXTIME(1759999800)),
                (2, '10', 'debit', 950, NULL, 'fixture_extra', NULL, NULL, FROM_UNIXTIME(1759999900)),
                (3, '10', 'credit', 5, NULL, 'boundary', NULL, NULL, FROM_UNIXTIME(1756544000)),
                (4, '40', 'credit', 9, 9, 'other_private', NULL, NULL, FROM_UNIXTIME(1759999900))");
            if ($mode === 'pages') {
                $pdo->exec("INSERT INTO wallet_ledger
                    SELECT n, '10', 'credit', n, NULL, 'fixture_extra', NULL, NULL, FROM_UNIXTIME(1759999900)
                    FROM (SELECT 10 AS n UNION SELECT 11 UNION SELECT 12 UNION SELECT 13 UNION SELECT 14 UNION SELECT 15
                        UNION SELECT 16 UNION SELECT 17 UNION SELECT 18 UNION SELECT 19) fixture");
            } elseif ($mode === 'ledger-large') {
                $pdo->exec('UPDATE wallet_ledger SET amount = 9007199254740993 WHERE id = 2');
            }
        }

        if ($mode !== 'payment-fault') {
            $pdo->exec('CREATE TEMPORARY TABLE Payment_report (
                id INT PRIMARY KEY, id_user VARCHAR(40), id_order VARCHAR(40), time VARCHAR(40), price VARCHAR(30),
                payment_Status VARCHAR(30), Payment_Method VARCHAR(40), source VARCHAR(30), tonpay_gateway_mode VARCHAR(20),
                atlaspay_gateway_mode VARCHAR(20), tonpay_remote_status VARCHAR(20), dec_not_confirmed TEXT,
                crypto_currency VARCHAR(20), crypto_tx_hash VARCHAR(30), tonpay_invoice_id VARCHAR(30), cubepay_payment_link TEXT,
                blupal_invoice_id VARCHAR(30), atlaspay_order_id VARCHAR(30), rialit_token VARCHAR(60), rialit_status VARCHAR(20),
                rialit_created_at INT, rialit_payer_amount INT, rialit_payer_fee INT, rialit_abandoned_at INT,
                tetraminator_pay_id VARCHAR(40), tetraminator_status VARCHAR(20), tetraminator_created_at INT,
                tetraminator_payment_url TEXT, tetraminator_abandoned_at INT
            )');
            $pdo->exec("INSERT INTO Payment_report (id, id_user, id_order, time, price, payment_Status, Payment_Method, source, dec_not_confirmed)
                VALUES (1,'10','fixture-cart','1759999940','1200.99','Unpaid','cart to cart','miniapp','fixture receipt'),
                (2,'10','fixture-rialit','1759999900','2200','Unpaid','rialit','fixture',NULL),
                (3,'10','fixture-tetra','1759999880','3200','Unpaid','tetraminator','fixture',NULL),
                (4,'10','fixture-tracking','','2100','manual_review','variza','fixture',NULL),
                (5,'10','skipped-missing-proof','1759999900','99','Unpaid','cart to cart','miniapp',NULL),
                (6,'40','other-private','1759999900','999','manual_review','variza','fixture',NULL)");
            $pdo->exec("UPDATE Payment_report SET rialit_token='fixture-gateway-reference', rialit_status=' pending ',
                rialit_created_at=1759999900, rialit_payer_amount=2200, rialit_payer_fee=10 WHERE id=2");
            $pdo->exec("UPDATE Payment_report SET tetraminator_pay_id='fixture-pay-reference', tetraminator_status='pending',
                tetraminator_created_at=1759999880, tetraminator_payment_url='https://fixture.invalid/unvisited', crypto_currency=' USDT ' WHERE id=3");
            if (str_starts_with($mode, 'pending-cap')) {
                $insert = $pdo->prepare("INSERT INTO Payment_report
                    (id,id_user,id_order,time,price,payment_Status,Payment_Method,source,dec_not_confirmed)
                    VALUES (?,'10',?,'1759999940','1200','Unpaid','cart to cart','miniapp',?)");
                for ($i = 10; $i <= 42; ++$i) {
                    $insert->execute([$i, 'fixture-cap-' . $i, $mode === 'pending-cap' && $i === 40 ? null : 'fixture proof']);
                }
            }
        }
        if ($mode === 'pending-label-fault') {
            $pdo->exec('DROP TEMPORARY TABLE textbot');
        }
    }

    function rel035HasApcu(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    function rel035Serve(): void
    {
        $secret = getenv('REL035_FIXTURE_GUARD');
        if (!$secret || !hash_equals($secret, $_SERVER['HTTP_X_REL035_GUARD'] ?? '')) {
            http_response_code(404);
            return;
        }
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path === '/ready') {
            echo rel035HasApcu() ? 'REL-035 APCu=on' : 'REL-035 APCu=off';
            return;
        }
        if ($path !== REL035_PATH) {
            http_response_code(404);
            return;
        }
        $mode = $_SERVER['HTTP_X_REL035_MODE'] ?? '';
        $GLOBALS['pdo'] = $pdo = rel035Db();
        rel035Seed($pdo, $mode);
        Logger::init(sys_get_temp_dir() . '/logs');

        // Record attempted application statements, excluding fixture setup and teardown probes.
        $pdo->statements = [];
        register_shutdown_function(static function () use ($pdo): void {
            file_put_contents(sys_get_temp_dir() . '/dispatch-queries.json', rel035Json($pdo->statements));
        });

        $channel = REL035_MEMBERSHIP_CHANNELS[$mode] ?? null;
        if ($mode === 'probe-actor' || $channel !== null) {
            register_shutdown_function(static function () use ($pdo, $mode, $channel): void {
                if ($channel === null) {
                    $probe = $pdo->query('SELECT @fx_actor_channel, @fx_actor_kind, @fx_actor_id')->fetch(PDO::FETCH_NUM);
                } else {
                    $cacheKey = 'faoxima:joinchannel:10:' . hash('sha256', $channel);
                    $cached = rel035HasApcu() ? apcu_fetch($cacheKey) : false;
                    $probe = [
                        'joinchannel' => $pdo->query("SELECT joinchannel FROM user WHERE id = '10'")->fetchColumn(),
                        'telegram_calls' => $GLOBALS['rel035MembershipCalls'] ?? 0,
                        'cached_missing' => is_array($cached) ? $cached : null,
                    ];
                }
                file_put_contents(sys_get_temp_dir() . '/' . $mode . '.json', rel035Json($probe));
            });
        }
        try {
            MiniApp::dispatch(Input::payload(), [MiniApp::class, 'rx_miniapp_user']);
        } catch (Throwable $error) {
            // Mirror the production entrypoint's generic error envelope without loading live config or diagnostics.
            error_log('REL-035 fixture dispatcher error: ' . $error::class);
            MiniApp::__miniapp_emit(500, ['status' => false, 'msg' => 'Internal server error', 'obj' => []]);
        }
    }

    function rel035Http(string $url, string $guard, string $mode, string $method, ?string $authorization): array
    {
        $headers = ['X-REL035-Guard: ' . $guard, 'X-REL035-Mode: ' . $mode, 'Accept: application/json'];
        if ($authorization !== null) {
            $headers[] = 'Authorization: ' . $authorization;
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => $headers, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 2,
        ]]);
        $raw = @file_get_contents($url, false, $context, 0, 32769);
        $response = $http_response_header ?? [];
        preg_match('/\AHTTP\/\S+ (\d{3})\b/', $response[0] ?? '', $match);
        $named = [];
        foreach (array_slice($response, 1) as $header) {
            [$name, $value] = explode(':', $header, 2);
            $named[strtolower($name)] = trim($value);
        }
        return [(int) ($match[1] ?? 0), $named, $raw];
    }

    function rel035Cases(array $examples, bool $apcu): array
    {
        $cases = [];
        $add = static function (string $name, array $query, int $http, string|array $expected, string $mode = '',
            string $session = 'customer', string $method = 'GET') use (&$cases, $examples): void {
            $body = is_array($expected) ? $expected : $examples[$http][$expected]['value'];
            $cases[$name] = compact('query', 'http', 'body', 'mode', 'session', 'method');
        };
        $with = static fn (string $action, array $params = []): array => ['actions' => $action, ...$params];
        foreach ([
            'countries' => [], 'categories' => ['country_id' => 'grid'], 'time_ranges' => ['country_id' => 'grid'],
            'services' => ['country_id' => 'grid', 'category_id' => '17', 'time_range_day' => '60'],
            'transactions' => [], 'pending_payments' => [],
        ] as $action => $params) {
            $add($action, $with($action, $params), 200, $action, $action === 'countries' ? 'probe-actor' : '');
            $add($action . '-method', $with($action), 405, 'wrong_method', method: 'POST');
        }
        $add('missing-action', [], 400, 'invalid_action', session: 'missing');
        $add('array-action', $with('countries', ['actions' => ['countries']]), 400, 'invalid_action');
        $add('unknown-action', $with('unrecognized'), 400, 'invalid_action', session: 'missing');
        $add('trimmed-action', $with(' countries '), 200, 'countries');
        $add('missing-bearer', $with('countries'), 401, 'authorization_required', session: 'missing');
        $add('malformed-header', $with('countries'), 401, 'authorization_required', session: 'malformed');
        $add('unmatched-session', $with('transactions'), 401, 'invalid_session', session: 'absent');
        $add('expired-session', $with('pending_payments'), 401, 'invalid_session', session: 'expired');
        $add('unauthenticated-post', $with('services'), 401, 'authorization_required', session: 'missing', method: 'POST');
        $add('blocked', $with('countries'), 403, 'blocked', session: 'blocked');
        $add('phone', $with('countries'), 403, 'phone_required', 'phone', 'other');
        $adminCatalog = $examples[200]['countries']['value'];
        $hidden = array_replace($adminCatalog['obj'][1], ['id' => 'hidden', 'name' => 'Fixture Hidden']);
        array_splice($adminCatalog['obj'], 1, 0, [$hidden]);
        $add('admin-verify-override', $with('countries'), 200, $adminCatalog, 'verify', 'admin');
        $add('membership-left', $with('countries'), 403, 'membership_required', 'membership-left');
        $add('membership-cached-left', $with('countries'), $apcu ? 403 : 503,
            $apcu ? 'membership_required' : 'membership_unavailable', 'membership-cached-left');
        $add('membership-failed', $with('countries'), 503, 'membership_unavailable', 'membership-failed');
        $add('membership-recovered', $with('countries'), 200, 'countries', 'membership-recovered');
        $add('catalog-failure', $with('countries'), 500, 'server_error', 'catalog-fault');
        foreach (['categories', 'time_ranges', 'services'] as $action) {
            $add($action . '-missing-panel', $with($action), 400, 'missing_country');
            $add($action . '-unknown-panel', $with($action, ['country_id' => 'absent', 'id_panel' => 'grid']), 404, 'unknown_panel');
            $add($action . '-excluded-panel', $with($action, ['country_id' => 'jovad']), 403, 'jovad_panel');
        }
        $add('fallback-panel', $with('categories', ['country_id' => ['unused'], 'id_panel' => ' grid ']), 200, 'categories');
        $add('inactive-direct', $with('categories', ['country_id' => 'inactive']), 200, 'categories');
        $add('category-feature-off', $with('categories', ['country_id' => 'plain']), 200, 'empty_catalog_list');
        $add('time-feature-off', $with('time_ranges', ['country_id' => 'plain']), 200, 'empty_catalog_list');
        $add('services-bad-category', $with('services', ['country_id' => 'grid', 'category_id' => '999']), 400, 'unknown_category');
        $add('services-time-no-match', $with('services', ['country_id' => 'grid', 'time_range_day' => '060']), 200, 'empty_catalog_list');
        $offer = $examples[200]['services']['value']['obj'][0];
        $zero = array_replace($offer, ['id' => null, 'name' => null, 'price' => 0, 'base_price' => 0, 'traffic_gb' => 0,
            'time_days' => 0, 'category_id' => null, 'time_range_id' => 0, 'ip_limit' => 0, 'symbolic_limit_enabled' => false,
            'symbolic_limit_users' => 0, 'hwid_limit' => 0]);
        $add('services-zero-filter', $with('services', ['id_panel' => 'grid', 'category_id' => '0', 'time_range_day' => '0']),
            200, ['status' => true, 'msg' => 'Successful', 'obj' => [$zero]]);
        $base64url = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $fixtureClaim = $base64url(rel035Json([
            'p' => 'fx', 'f' => hash('sha256', 'fx|150.0000|100.0000|0.0000|1000'),
            't' => REL035_NOW - 10, 'e' => REL035_NOW + 600,
        ]));
        $fixtureQuote = $fixtureClaim . '.' . $base64url(hash_hmac('sha256', $fixtureClaim, hash('sha256', 'fx_quote|||'), true));
        $fx = array_replace($offer, ['price' => 2000, 'fx_enabled' => true, 'fx_quote' => $fixtureQuote, 'country_id' => 'fx',
            'ip_limit_guard_active' => false, 'hwid_limit_supported' => false]);
        $add('services-fx', $with('services', ['country_id' => 'fx', 'category_id' => '17']), 200,
            ['status' => true, 'msg' => 'Successful', 'obj' => [$fx]]);
        $page = $examples[200]['transactions']['value'];
        $add('transactions-defaults', $with('transactions', ['days' => 'bad', 'page' => ['4'], 'limit' => '9.99']), 200, 'transactions');
        $coerced = $page;
        $coerced['obj'] = array_replace($page['obj'], ['days' => 40, 'limit' => 50, 'total' => 3, 'items' => [
            ['id' => 3, 'direction' => 'credit', 'amount' => 5, 'balance_after' => null, 'category' => 'boundary',
                'category_label' => 'boundary', 'description' => null, 'order_id' => null, 'created_at' => '2025-08-30 08:53:20'],
            ...$page['obj']['items'],
        ]]);
        $add('transactions-coerced', $with('transactions', ['days' => '4e1', 'limit' => '55.9', 'page' => ' 6 ']), 200, $coerced);
        $paged = $page;
        $paged['obj'] = array_replace($page['obj'], ['total' => 12, 'total_pages' => 2, 'page' => 2]);
        $add('transactions-pages', $with('transactions', ['page' => '250.8']), 200, $paged, 'pages');
        $coerced['obj']['days'] = 365;
        $add('transactions-days-cap', $with('transactions', ['days' => '500', 'limit' => '52']), 200, $coerced);
        $largeValue = $page;
        $largeValue['obj']['items'][0]['amount'] = 9_007_199_254_740_993;
        $add('transactions-large-value', $with('transactions'), 200, $largeValue, 'ledger-large');
        $add('transactions-empty-owner', $with('transactions'), 200, 'empty_transactions', session: 'other');
        $add('transactions-fault', $with('transactions'), 503, 'transactions_unavailable', 'ledger-fault');
        $add('pending-empty-owner', $with('pending_payments'), 200, 'empty_pending', session: 'other');
        $add('pending-fault', $with('pending_payments'), 503, 'pending_payments_unavailable', 'payment-fault');
        $add('pending-label-fault', $with('pending_payments'), 200, 'pending_payments', 'pending-label-fault');
        $add('pending-missing-bearer', $with('pending_payments'), 401, 'authorization_required', session: 'missing');
        $add('pending-blocked', $with('pending_payments'), 403, 'blocked', session: 'blocked');
        $limited = $examples[200]['pending_payments']['value'];
        [$tracking, , , $ordinary] = $limited['obj']['pending'];
        $limited['obj']['pending'] = [$tracking];
        for ($i = 42; $i >= 14; --$i) {
            $limited['obj']['pending'][] = array_replace($ordinary, ['order_id' => 'fixture-cap-' . $i]);
        }
        $add('pending-cap-full', $with('pending_payments'), 200, $limited, 'pending-cap-full');
        array_splice($limited['obj']['pending'], 3, 1);
        $add('pending-cap', $with('pending_payments', ['limit' => '1', 'id_user' => '40']), 200, $limited, 'pending-cap');
        return $cases;
    }

    function rel035Capture(string $origin, string $guard, array $cases, string $tracePath): array
    {
        $observed = [];
        foreach ($cases as $name => $case) {
            ['query' => $query, 'http' => $http, 'body' => $body, 'mode' => $mode, 'session' => $session, 'method' => $method] = $case;
            if (is_file($tracePath)) {
                unlink($tracePath);
            }
            $started = hrtime(true);
            [$code, $headers, $raw] = rel035Http($origin . REL035_PATH . '?' . http_build_query($query),
                $guard, $mode, $method, match ($session) {
                    'missing' => null,
                    'malformed' => 'Basic fixture',
                    default => 'Bearer ' . rel035Token($session),
                });
            $elapsed = (hrtime(true) - $started) / 1e6;
            rel035Check($code === $http && ($headers['content-type'] ?? null) === 'application/json; charset=utf-8'
                && ($headers['cache-control'] ?? null) === 'no-store, max-age=0'
                && $raw === rel035Json($body), "$name unexpected HTTP $code/body " . substr((string) $raw, 0, 4096));
            $sql = json_decode(file_get_contents($tracePath), true, 16, JSON_THROW_ON_ERROR);
            if (($query['actions'] ?? null) === 'pending_payments') {
                $primaryReads = array_filter($sql, static fn (string $statement): bool =>
                    preg_match('/\bFROM\s+Payment_report\s+WHERE\s+id_user\s*=\s*:u\b/', $statement) === 1);
                rel035Check(count($primaryReads) === (in_array($http, [200, 503], true) ? 1 : 0),
                    "$name primary read must run once after the gates");
                rel035Check(!array_filter($sql, static fn (string $statement): bool =>
                    preg_match('/\A\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|CALL)\b/i', $statement) === 1),
                    "$name must not write database records");
            }
            $observed[$name] = ['query' => $query, 'method' => $method, 'http' => $code, 'contentType' => $headers['content-type'],
                'cacheControl' => $headers['cache-control'], 'body' => $raw, 'sql' => $sql, 'ms' => $elapsed];
        }
        return $observed;
    }

    function rel035CheckMembership(string $directory, bool $apcu): void
    {
        $denied = $apcu ? ['@fixture_left'] : null;
        $expected = [
            'membership-left' => ['0', 1, $denied],
            'membership-cached-left' => $apcu ? ['0', 0, $denied] : ['active', 1, null],
            'membership-failed' => ['active', 1, null],
            'membership-recovered' => ['active', 1, $apcu ? [] : null],
        ];
        foreach ($expected as $mode => $values) {
            $probe = json_decode(file_get_contents($directory . '/' . $mode . '.json'), true, 8, JSON_THROW_ON_ERROR);
            rel035Check($probe === array_combine(['joinchannel', 'telegram_calls', 'cached_missing'], $values),
                "$mode has unexpected membership state, Telegram call count or APCu value");
        }
    }

    if (PHP_SAPI === 'cli-server') {
        rel035Serve();
        return;
    }
    if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($argv[1] ?? '', ['', '--export', '--benchmark'], true)) {
        exit(2);
    }
    try {
        $anchor = rel035Db();
    } catch (InvalidArgumentException $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(2);
    }
    $engine = $anchor->query('SELECT VERSION()')->fetchColumn();
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    rel035Check(is_resource($socket), 'Allocate disposable loopback port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $origin = 'http://' . $address;
    $directory = sys_get_temp_dir() . '/rel-035-' . bin2hex(random_bytes(6));
    rel035Check(mkdir($directory, 0700), 'Create private fixture directory');
    $guard = bin2hex(random_bytes(16));
    $environment = getenv();
    $environment['REL035_FIXTURE_GUARD'] = $guard;
    $environment['TMPDIR'] = $directory;
    unset($environment['PHP_CLI_SERVER_WORKERS']);
    $log = $directory . '/server.log';
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client', '-S', $address, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $environment);
    try {
        rel035Check(is_resource($server), 'Launch synthetic HTTP dispatcher');
        for ($attempt = 0; $attempt < 50; ++$attempt) {
            $ready = rel035Http($origin . '/ready', $guard, '', 'GET', null)[2];
            if (in_array($ready, ['REL-035 APCu=on', 'REL-035 APCu=off'], true)) {
                break;
            }
            usleep(20_000);
        }
        rel035Check($attempt < 50, 'Loopback dispatcher did not become ready');
        $apcu = $ready === 'REL-035 APCu=on';
        $document = json_decode(file_get_contents(dirname(__DIR__, 2) . '/contracts/legacy/miniapp-catalog-account.openapi.json'),
            true, 64, JSON_THROW_ON_ERROR);
        $responses = $document['paths'][REL035_PATH]['get']['responses'];
        $examples = array_map(static fn (array $response): array => $response['content']['application/json']['examples'], $responses);
        $cases = rel035Cases($examples, $apcu);
        $started = hrtime(true);
        $tracePath = $directory . '/dispatch-queries.json';
        $observed = rel035Capture($origin, $guard, $cases, $tracePath);
        $seconds = (hrtime(true) - $started) / 1e9;
        rel035Check(file_get_contents($directory . '/probe-actor.json') === '["miniapp","user","10"]',
            'Real dispatch installs connection-local actor metadata');
        rel035CheckMembership($directory, $apcu);
        rel035Check($anchor->query('SHOW FULL TABLES')->fetchColumn() === false, 'Ephemeral requests leave no stored tables');

        if (($argv[1] ?? '') === '--export') {
            // These follow-up probes are checked above. Keep the public contract corpus cache-independent.
            unset($observed['membership-cached-left'], $observed['membership-recovered']);
            foreach ($observed as &$response) {
                unset($response['ms']);
            }
            unset($response);
            echo rel035Json($observed) . "\n";
        } else {
            printf("REL-035 PHP %s / SQL %s / APCu %s: %d dispatcher cases and exact bytes passed (%.3f s).\n",
                PHP_VERSION, $engine, $apcu ? 'on' : 'off', count($observed), $seconds);
            if (($argv[1] ?? '') === '--benchmark') {
                $reads = array_intersect_key($cases, array_fill_keys(['countries', 'categories', 'time_ranges', 'services', 'transactions', 'pending_payments'], true));
                $samples = array_fill_keys(array_keys($reads), []);
                for ($run = 0; $run < 11; ++$run) {
                    foreach (rel035Capture($origin, $guard, $reads, $tracePath) as $name => $response) {
                        $samples[$name][] = $response['ms'];
                    }
                }
                foreach ($samples as $name => $values) {
                    sort($values, SORT_NUMERIC);
                    printf("%s median/p95 %.2f/%.2f ms.\n", $name, $values[5], $values[10]);
                }
            }
        }
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($paths as $path) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($directory);
    }
}
