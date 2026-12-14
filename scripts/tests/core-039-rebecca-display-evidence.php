<?php

declare(strict_types=1);

namespace Faoxima\Core\Cache {
    // Exercise the real handler's cache selection and JSON round trip without a Redis service.
    final class RedisCache
    {
        public static array $values = [];
        public static array $panelCalls = [];

        public static function rx_redis_is_active(): bool { return true; }
        public static function getRedisConnection(): null { return null; }
        public static function rx_redis_sadd_index(...$args): void {}

        public static function rx_redis_get(string $key): ?string
        {
            if (str_starts_with($key, 'faoxima:panelcache:')) {
                self::$panelCalls[] = ['get', $key];
            }
            return self::$values[$key] ?? null;
        }

        public static function rx_redis_set(string $key, string $value, int $ttl): bool
        {
            if (str_starts_with($key, 'faoxima:panelcache:')) {
                self::$panelCalls[] = ['set', $key, $ttl];
            }
            self::$values[$key] = $value;
            return true;
        }

        public static function rx_redis_del(array $keys): bool
        {
            self::$panelCalls[] = ['delete', $keys];
            foreach ($keys as $key) {
                unset(self::$values[$key]);
            }
            return true;
        }
    }
}

namespace {
    use Faoxima\Api\Handlers\ServiceHandler;
    use Faoxima\Api\Runtime\Logger;
    use Faoxima\Api\Runtime\Response;
    use Faoxima\Core\Cache\RedisCache;
    use Faoxima\Services\Panels\Drivers\Rebecca;
    use Faoxima\Services\Panels\ManagePanel as Provider;

    const CORE039_KEY = 'faoxima:panelcache:fixture-panel:alice:order:ord-1';
    const CORE039_USER_PATH = '/api/user/alice';
    const CORE039_LIST_PATH = '/api/users?limit=1&links=false&username=alice&offset=0';
    const CORE050_INSIGHTS_PATH = '/api/core/access/insights';
    const CORE039_UNKNOWN = ['state' => 'unknown', 'bytes' => null];
    const CORE039_UNBOUNDED = ['state' => 'unbounded', 'bytes' => null];
    const CORE040_UNKNOWN = [
        'expiry' => ['state' => 'unknown', 'unix_seconds' => null],
        'online' => ['state' => 'unknown', 'value' => null],
    ];

    final class Core039Pdo extends PDO
    {
        public array $sql = [];

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->sql[] = $query;
            return parent::prepare($query, $options);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
        {
            $this->sql[] = $query;
            return parent::query($query, $fetchMode, ...$args);
        }

        public function exec(string $statement): int|false
        {
            $this->sql[] = $statement;
            // Keep the existing renewal lookup on its schema-unavailable fallback in this temporary DB.
            if (!preg_match('/\A(?:CREATE TEMPORARY TABLE |INSERT INTO |SET @fx_observing_subscription = (?:1|NULL)\z)/', $statement)) {
                throw new PDOException('Fixture forbids persistent DDL');
            }
            return parent::exec($statement);
        }
    }

    function core039Check(bool $valid, string $message): void
    {
        if (!$valid) {
            throw new RuntimeException($message);
        }
    }

    function core039Json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    function core039Read(string $file): array
    {
        return json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    }

    function core039Db(): Core039Pdo
    {
        $dsn = (string) getenv('FAOXIMA_TEST_DSN');
        $user = (string) getenv('FAOXIMA_TEST_DB_USER');
        core039Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=([0-9]{1,5});)?dbname=faoxima_core_039_rebecca_display_evidence;charset=utf8mb4\z/', $dsn, $match)
            && (empty($match[1]) || (int) $match[1] <= 65535) && $user !== '', 'Use the empty CORE-039 disposable loopback database.');
        $db = new Core039Pdo($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
        core039Check($db->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty.');
        return $db;
    }

    function core039App(array $scenario, string $directory): void
    {
        require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
        require_once dirname(__DIR__, 2) . '/jdf.php';
        class_alias(Provider::class, 'ManagePanel');
        Logger::init($directory . '/logs');
        date_default_timezone_set('Asia/Tehran');
        $GLOBALS['setting'] = ['panel_curl_timeout' => 2];
        $GLOBALS['pdo'] = $pdo = core039Db();

        $pdo->exec('CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10))');
        $pdo->exec("INSERT INTO setting VALUES ('off')");
        $pdo->exec('CREATE TEMPORARY TABLE shopSetting (Namevalue VARCHAR(40), value VARCHAR(40))');
        $pdo->exec('CREATE TEMPORARY TABLE marzban_panel (id INT, name_panel VARCHAR(40), type VARCHAR(30),
            url_panel VARCHAR(240), api_key VARCHAR(40), status VARCHAR(20), sublink VARCHAR(20))');
        $address = (string) getenv('CORE039_PROVIDER');
        core039Check(preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/', $address) === 1, 'Expected isolated Rebecca fixture address.');
        $panelType = ($scenario['manual'] ?? false) ? 'Manualsale' : 'rebecca';
        $pdo->prepare("INSERT INTO marzban_panel VALUES (1, 'fixture-panel', ?, ?, 'fixture-only', 'active', 'onsublink')")
            ->execute([$panelType, 'http://' . $address]);
        $pdo->exec('CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(30),
            username VARCHAR(40), Service_location VARCHAR(40), Status VARCHAR(30), name_product VARCHAR(30),
            Volume VARCHAR(10), Service_time VARCHAR(10), subscription_token VARCHAR(40), user_info TEXT)');
        $seedInfo = core039Json(['username' => 'alice', 'panel_user_id' => '46',
            'subscription_url' => $scenario['saved'] ?? '']);
        $pdo->prepare("INSERT INTO invoice VALUES ('ord-1', '10', 'alice', 'fixture-panel', 'active', 'fixture plan', '10', '0', 'fixture-token', ?)")
            ->execute([$seedInfo]);
        if ($scenario['duplicate'] ?? false) {
            $pdo->prepare("INSERT INTO invoice VALUES ('ord-2', '20', 'alice', 'fixture-panel', 'active', 'fixture plan', '10', '0', 'other-token', ?)")
                ->execute([$seedInfo]);
        }
        $pdo->exec('CREATE TEMPORARY TABLE product (id INT, code_product VARCHAR(20), name_product VARCHAR(30))');
        $pdo->exec('CREATE TEMPORARY TABLE service_other (id INT, id_user VARCHAR(30), username VARCHAR(40),
            type VARCHAR(30), status VARCHAR(20), value TEXT, output TEXT, time VARCHAR(40))');
        $pdo->exec('CREATE TEMPORARY TABLE queued_renewal (id INT, username VARCHAR(40), status VARCHAR(20))');
        $pdo->exec('CREATE TEMPORARY TABLE nm_config_stock (id INT, assigned_invoice VARCHAR(40), status VARCHAR(20),
            delivered_at INT, reserved_at INT, created_at INT, content TEXT, sub_link TEXT)');
        if ($scenario['stock'] ?? false) {
            $pdo->exec("INSERT INTO nm_config_stock VALUES (1, 'ord-1', 'delivered', 1, 1, 1, 'fixture-config', '')");
        }

        if (isset($scenario['cache'])) {
            RedisCache::$values[$scenario['cache_key'] ?? CORE039_KEY] = core039Json($scenario['cache']);
        }
        $pdo->sql = [];
        register_shutdown_function(static function () use ($pdo, $directory, $seedInfo): void {
            $sql = $pdo->sql;
            $invoice = $pdo->query("SELECT Status, user_info FROM invoice WHERE id_invoice = 'ord-1'")->fetch(PDO::FETCH_ASSOC);
            $changed = $invoice['user_info'] !== $seedInfo;
            $snapshot = json_decode($invoice['user_info'], true, 32, JSON_THROW_ON_ERROR);
            // Normalize only observation timestamps generated by the legacy snapshot path.
            if (isset($snapshot['traffic_sample'])) {
                $snapshot['traffic_sample']['start'] = $snapshot['traffic_sample']['checked_at'] = 0;
            }
            if (isset($snapshot['volume_exhausted_at'])) {
                $snapshot['volume_exhausted_at'] = 0;
            }
            $cache = isset(RedisCache::$values[CORE039_KEY]) ? json_decode(RedisCache::$values[CORE039_KEY], true, 32, JSON_THROW_ON_ERROR) : null;
            file_put_contents($directory . '/trace.json', core039Json([
                'sql' => $sql, 'cacheCalls' => RedisCache::$panelCalls, 'cache' => $cache,
                'status' => $invoice['Status'], 'snapshotChanged' => $changed, 'snapshot' => $snapshot,
            ]));
        });

        if ($scenario['legacy_insights'] ?? false) {
            Response::ok(Rebecca::rebeccaClientIpSummary('fixture-panel', 'alice'));
        }
        $handler = new ServiceHandler(['id' => $scenario['owner'] ?? '10'], $_GET);
        if ($scenario['shared_builder'] ?? false) {
            Response::ok($handler->buildPayloadFromInvoice($handler->lookupInvoice('alice', 'ord-1')));
        }
        $handler->handle();
    }

    if (PHP_SAPI === 'cli-server') {
        $directory = getenv('CORE039_DIRECTORY');
        $guard = getenv('CORE039_GUARD');
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!$directory || !$guard || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
            http_response_code(404);
            return;
        }
        if ($path === '/ready' && hash_equals($guard, $_SERVER['HTTP_X_CORE039_GUARD'] ?? '')) {
            echo 'ready';
            return;
        }

        if (getenv('CORE039_ROLE') === 'provider') {
            $call = [$_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_AUTHORIZATION'] ?? ''];
            file_put_contents($directory . '/provider.log', core039Json($call) . "\n", FILE_APPEND);
            if ($call[0] !== 'GET' || !in_array($call[1], [CORE039_USER_PATH, CORE039_LIST_PATH, CORE050_INSIGHTS_PATH], true) || $call[2] !== 'Bearer fixture-only') {
                http_response_code(400);
                return;
            }
            $scenario = core039Read($directory . '/scenario.json');
            header('Content-Type: application/json');
            if ($call[1] === CORE039_LIST_PATH) {
                echo core039Json(['users' => [['username' => 'alice', 'id' => 46]]]);
                return;
            }
            http_response_code($scenario['provider_status'] ?? 200);
            echo core039Json($scenario['body']);
            return;
        }
        if ($path === '/service' && hash_equals($guard, $_SERVER['HTTP_X_CORE039_GUARD'] ?? '')) {
            core039App(core039Read($directory . '/scenario.json'), $directory);
            return;
        }
        http_response_code(404);
        return;
    }

    function core039Start(string $directory, string $guard, string $role, string $provider, array &$processes): string
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        core039Check(is_resource($listener), 'Unable to reserve fixture listener.');
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $log = $directory . '/' . $role . '.log.txt';
        $environment = array_replace(getenv(), [
            'CORE039_DIRECTORY' => $directory, 'CORE039_GUARD' => $guard,
            'CORE039_ROLE' => $role, 'CORE039_PROVIDER' => $provider, 'TMPDIR' => $directory,
        ]);
        unset($environment['PHP_CLI_SERVER_WORKERS']);
        $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'allow_url_fopen=0', '-S', $address, __FILE__],
            [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, null, $environment);
        core039Check(is_resource($server), "Unable to start $role fixture.");
        $processes[] = $server;
        $context = stream_context_create(['http' => ['header' => 'X-Core039-Guard: ' . $guard, 'timeout' => 0.3]]);
        for ($i = 0; $i < 50; ++$i) {
            if (@file_get_contents('http://' . $address . '/ready', false, $context) === 'ready') {
                return $address;
            }
            usleep(20_000);
        }
        throw new RuntimeException("$role fixture did not start.");
    }

    function core039Capture(string $name, array $scenario, string $directory, string $address, string $guard): array
    {
        file_put_contents($directory . '/scenario.json', core039Json($scenario));
        file_put_contents($directory . '/provider.log', '');
        $query = $scenario['query'] ?? ['username' => 'alice', 'order_id' => 'ord-1'];
        $context = stream_context_create(['http' => ['header' => 'X-Core039-Guard: ' . $guard,
            'method' => $scenario['method'] ?? 'GET', 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 4]]);
        $start = hrtime(true);
        $wire = file_get_contents('http://' . $address . '/service?' . http_build_query($query), false, $context, 0, 65536);
        $elapsed = (hrtime(true) - $start) / 1e6;
        preg_match('/\AHTTP\/\S+ (\d{3})\b/', $http_response_header[0] ?? '', $code);
        core039Check((int) ($code[1] ?? 0) === ($scenario['http'] ?? 200) && is_string($wire),
            "$name unexpected status. " . file_get_contents($directory . '/app.log.txt'));
        $headers = array_map('strtolower', $http_response_header);
        core039Check(in_array('content-type: application/json; charset=utf-8', $headers, true)
            && in_array('cache-control: no-store, max-age=0', $headers, true), "$name lost response headers.");
        $response = json_decode($wire, true, 32, JSON_THROW_ON_ERROR);
        $trace = core039Read($directory . '/trace.json');
        $provider = file($directory . '/provider.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $paths = ($scenario['provider'] ?? true) ? [CORE039_USER_PATH] : [];
        if ($scenario['legacy_insights'] ?? false) {
            $paths = [CORE050_INSIGHTS_PATH];
            core039Check($response['obj'] === ['status' => true, 'count' => 1, 'raw' => ['192.0.2.1']],
                "$name unexpected legacy IP response.");
        }
        if ($scenario['list'] ?? false) {
            $paths[] = CORE039_LIST_PATH;
        }
        $expectedCalls = array_map(static fn (string $path): string => core039Json(['GET', $path, 'Bearer fixture-only']), $paths);
        core039Check($provider === $expectedCalls, "$name unexpected provider trace: " . core039Json($provider));
        core039Check(array_key_exists('traffic_evidence_v1', $response['obj']) === isset($scenario['expected'])
            && ($response['obj']['traffic_evidence_v1'] ?? null) === ($scenario['expected'] ?? null), "$name unexpected traffic evidence: $wire");
        $expectedTime = isset($scenario['expected']) ? ($scenario['expected_time'] ?? CORE040_UNKNOWN) : null;
        core039Check(array_key_exists('subscription_time_evidence_v1', $response['obj']) === ($expectedTime !== null)
            && ($response['obj']['subscription_time_evidence_v1'] ?? null) === $expectedTime, "$name unexpected subscription time evidence: $wire");
        if (array_key_exists('legacy_online', $scenario)) {
            core039Check(array_key_exists('online_at', $response['obj']) && $response['obj']['online_at'] === $scenario['legacy_online'],
                "$name unexpected legacy online display.");
        }
        if (array_key_exists('legacy_panel_id', $scenario)) {
            core039Check(($response['obj']['panel_user_id'] ?? null) === $scenario['legacy_panel_id'],
                "$name lost its persisted legacy ID.");
        }
        core039Check($trace['snapshotChanged'] === ($scenario['snapshot'] ?? true)
            && !array_key_exists('_rebecca_traffic_evidence', $trace['snapshot'])
            && !array_key_exists('traffic_evidence_v1', $trace['snapshot'])
            && !array_key_exists('_rebecca_time_evidence', $trace['snapshot'])
            && !array_key_exists('_rebecca_invoice_binding', $trace['snapshot'])
            && !array_key_exists('subscription_time_evidence_v1', $trace['snapshot']), "$name unexpected snapshot effect.");
        return [$code[1], $wire, $trace, $provider, $elapsed];
    }

    function core039Evidence(array $usage = CORE039_UNKNOWN, array $quota = CORE039_UNKNOWN, array $remaining = CORE039_UNKNOWN): array
    {
        return compact('usage', 'quota', 'remaining');
    }

    function core039Known(string $bytes): array
    {
        return ['state' => 'known', 'bytes' => $bytes];
    }

    core039Check(PHP_SAPI === 'cli' && $argc <= 2 && in_array($argv[1] ?? '', ['', '--export', '--benchmark'], true),
        'Usage: php scripts/tests/core-039-rebecca-display-evidence.php [--export|--benchmark]');
    $db = core039Db();
    $directory = sys_get_temp_dir() . '/core039-' . bin2hex(random_bytes(6));
    core039Check(mkdir($directory, 0700), 'Unable to create private fixture directory.');
    $guard = bin2hex(random_bytes(16));
    $servers = [];
    try {
        $provider = core039Start($directory, $guard, 'provider', '', $servers);
        $app = core039Start($directory, $guard, 'app', $provider, $servers);
        $valid = ['username' => 'alice', 'id' => 46, 'status' => 'active', 'data_limit' => 1000,
            'used_traffic' => 250, 'subscription_url' => 'https://fixture.invalid/sub/alice'];
        $finite = core039Evidence(core039Known('250'), core039Known('1000'), core039Known('750'));
        $unknown = core039Evidence();
        $record = ['body' => $valid, 'expected' => $finite];
        $retained = [];
        $capture = static function (string $name, array $scenario) use ($directory, $app, $guard, &$retained): array {
            [$http, $wire, $trace, $calls, $ms] = core039Capture($name, $scenario, $directory, $app, $guard);
            $response = json_decode($wire, true, 32, JSON_THROW_ON_ERROR);
            $legacy = $wire;
            foreach (['traffic_evidence_v1', 'subscription_time_evidence_v1'] as $nameOnWire) {
                if (isset($response['obj'][$nameOnWire])) {
                    $field = ',' . core039Json($nameOnWire) . ':' . core039Json($response['obj'][$nameOnWire]);
                    $legacy = str_replace($field, '', $legacy, $replacements);
                    core039Check($replacements === 1, "$name expected a single $nameOnWire field on the wire.");
                }
            }
            $legacyTrace = $trace;
            unset($legacyTrace['cache']['_rebecca_traffic_evidence'], $legacyTrace['cache']['_rebecca_time_evidence']);
            $retained[$name] = ['http' => $http, 'legacy' => $legacy, 'trace' => $legacyTrace, 'provider' => $calls, 'wire' => $wire];
            return [$trace, $ms];
        };
        [$cold] = $capture('finite', $record);
        $capture('legacy-alias-insights', ['legacy_insights' => true, 'snapshot' => false,
            'body' => ['items' => [['user_label' => 'alice', 'sources' => ['192.0.2.1']]]]]);
        core039Check($cold['cacheCalls'] === [['get', CORE039_KEY], ['set', CORE039_KEY, 20]], 'Expected existing 20-second cache fill.');
        $cached = ['cache' => $cold['cache'], 'provider' => false, 'snapshot' => false] + $record;
        [$hit] = $capture('cache-hit', $cached);
        core039Check($hit['cacheCalls'] === [['get', CORE039_KEY]], 'A warm cache hit must not fetch or refresh expiry.');
        $old = $cached;
        unset($old['cache']['_rebecca_traffic_evidence']);
        $capture('old-cache', ['expected' => $unknown] + $old);
        $malformed = $old;
        $malformed['cache']['_rebecca_traffic_evidence'] = ['usage_bytes' => '250', 'quota_bytes' => []];
        $capture('malformed-cached-evidence', ['expected' => $unknown] + $malformed);
        $wrongName = $cached;
        $wrongName['cache']['username'] = 'Alice';
        $capture('different-cached-username', ['expected' => $unknown] + $wrongName);
        $wrongId = $cached;
        $wrongId['cache']['panel_user_id'] = '47';
        $capture('different-cached-id', ['expected' => $unknown] + $wrongId);
        $wrongToken = $cold['cache'];
        $wrongToken['_local_access_token'] = 'other-token';
        $capture('different-token', ['cache' => $wrongToken] + $record);
        $capture('different-order-cache-key', ['cache' => $cold['cache'], 'cache_key' => CORE039_KEY . '-other'] + $record);
        [$fresh] = $capture('explicit-refresh', ['cache' => $cold['cache'],
            'query' => ['username' => 'alice', 'order_id' => 'ord-1', 'fresh' => '1']] + $record);
        core039Check($fresh['cacheCalls'][0][0] === 'delete' && in_array(CORE039_KEY, $fresh['cacheCalls'][0][1], true),
            'Explicit refresh must invalidate the selected order cache.');
        $shared = ['shared_builder' => true] + $record;
        unset($shared['expected']);
        $capture('shared-builder', $shared);

        $cases = [
            'nullable-quota' => [['data_limit' => null], [], core039Evidence(core039Known('250'), CORE039_UNBOUNDED, CORE039_UNBOUNDED)],
            'nullable-quota-masked-usage' => [['data_limit' => null, 'used_traffic' => 0], [], core039Evidence(CORE039_UNKNOWN, CORE039_UNBOUNDED, CORE039_UNBOUNDED)],
            'missing-usage' => [[], ['used_traffic'], core039Evidence(CORE039_UNKNOWN, core039Known('1000'))],
            'masked-usage' => [['used_traffic' => 0, 'lifetime_used_traffic' => 123], [], core039Evidence(CORE039_UNKNOWN, core039Known('1000'))],
            'missing-quota' => [[], ['data_limit'], core039Evidence(core039Known('250'))],
            'at-limit' => [['used_traffic' => 1000], [], core039Evidence(core039Known('1000'), core039Known('1000'), core039Known('0'))],
            'over-limit' => [['used_traffic' => 1001], [], core039Evidence(core039Known('1001'), core039Known('1000'), core039Known('0'))],
            'int64-exact' => [['data_limit' => PHP_INT_MAX, 'used_traffic' => PHP_INT_MAX - 1], [],
                core039Evidence(core039Known('9223372036854775806'), core039Known('9223372036854775807'), core039Known('1'))],
        ];
        foreach ([0, -1, 1.25, '1000', true, [], 9.223372036854776e18] as $i => $value) {
            $cases['ambiguous-quota-' . $i] = [['data_limit' => $value], [], core039Evidence(core039Known('250'))];
            $cases['ambiguous-usage-' . $i] = [['used_traffic' => $value], [], core039Evidence(CORE039_UNKNOWN, core039Known('1000'))];
        }
        foreach ($cases as $name => [$updates, $omitted, $expected]) {
            $capture($name, ['body' => array_diff_key(array_replace($valid, $updates), array_flip($omitted)), 'expected' => $expected]);
        }
        $capture('nullable-missing-panel-id', ['body' => array_diff_key($valid, ['id' => true]), 'list' => true] + $record);
        $capture('different-live-id', ['body' => array_replace($valid, ['id' => 47]), 'expected' => $unknown, 'snapshot' => false]);
        $fallback = ['saved' => 'https://fixture.invalid/sub/saved', 'expected' => $unknown, 'snapshot' => false, 'list' => true];
        $capture('wrong-live-username', ['body' => array_replace($valid, ['username' => 'Alice'])] + $fallback);
        $capture('saved-link', ['body' => ['detail' => 'Unavailable'], 'provider_status' => 503] + $fallback);
        $capture('no-link', ['body' => ['detail' => 'Unavailable'], 'provider_status' => 503, 'snapshot' => false]);
        $denied = ['provider' => false, 'snapshot' => false];
        $capture('different-owner', ['owner' => '20', 'http' => 404] + $denied);
        $capture('different-order', ['query' => ['username' => 'alice', 'order_id' => 'ORD-1'], 'http' => 404] + $denied);
        $capture('different-username', ['query' => ['username' => 'Alice', 'order_id' => 'ord-1'], 'http' => 404] + $denied);
        $capture('shared-account', ['duplicate' => true, 'http' => 409] + $denied);
        $capture('wrong-method', ['method' => 'POST', 'http' => 405] + $denied);
        $capture('stock', ['stock' => true, 'list' => true] + $denied);
        $manual = ['username' => 'alice', 'status' => 'active', 'used_traffic' => 123, 'data_limit' => 500,
            'subscription_url' => 'https://fixture.invalid/sub/manual', '_local_access_token' => 'fixture-token'];
        $capture('manual-cache', ['manual' => true, 'cache' => $manual, 'legacy_panel_id' => '46'] + $denied);

        $knownExpiry = static fn (string $seconds): array => ['state' => 'known', 'unix_seconds' => $seconds];
        $unboundedExpiry = ['state' => 'unbounded', 'unix_seconds' => null];
        $seen = ['state' => 'timestamp', 'value' => '2024-02-29T23:59:58Z'];
        $timeBody = ['expire' => 2000000000, 'online_at' => '2024-02-29T23:59:58.123456789Z'] + $valid;
        $timeRecord = ['body' => $timeBody, 'expected' => $finite,
            'expected_time' => ['expiry' => $knownExpiry('2000000000'), 'online' => $seen]];
        [$timeCold] = $capture('time-finite', $timeRecord);
        $warmTime = ['cache' => $timeCold['cache'], 'provider' => false, 'snapshot' => false];
        $capture('time-cache-hit', $warmTime + $timeRecord);
        $oldTime = $warmTime;
        unset($oldTime['cache']['_rebecca_time_evidence']);
        $capture('time-old-cache-traffic-known', ['expected_time' => CORE040_UNKNOWN] + $oldTime + $timeRecord);
        foreach (['username' => 'Alice', 'panel_user_id' => '47'] as $key => $value) {
            $wrongTime = $warmTime;
            $wrongTime['cache'][$key] = $value;
            $capture('time-cached-wrong-' . $key, ['expected' => $unknown, 'expected_time' => CORE040_UNKNOWN] + $wrongTime + $timeRecord);
        }
        $badTime = $warmTime;
        $badTime['cache']['_rebecca_time_evidence'] = ['expire' => '2000000000', 'online_at' => 'offline'];
        $capture('time-malformed-cache', ['expected_time' => CORE040_UNKNOWN] + $badTime + $timeRecord);
        $capture('time-live-wrong-id', ['body' => ['id' => 47] + $timeBody, 'snapshot' => false,
            'expected' => $unknown, 'expected_time' => CORE040_UNKNOWN]);
        $capture('time-live-wrong-name', ['body' => ['username' => 'Alice'] + $timeBody] + $fallback);
        $capture('time-legacy-cache-refresh', ['query' => ['username' => 'alice', 'order_id' => 'ord-1', 'fresh' => '1'],
            'cache' => $oldTime['cache']] + $timeRecord);

        $expiryCases = [
            'unbounded' => [['expire' => null], $unboundedExpiry],
            'first-second' => [['expire' => 1], $knownExpiry('1')],
            'last-second' => [['expire' => 253402300799], $knownExpiry('253402300799')],
            'over-maximum' => [['expire' => 253402300800], CORE040_UNKNOWN['expiry']],
            'zero' => [['expire' => 0], CORE040_UNKNOWN['expiry']],
            'negative' => [['expire' => -1], CORE040_UNKNOWN['expiry']],
            'string' => [['expire' => '2000000000'], CORE040_UNKNOWN['expiry']],
            'fraction' => [['expire' => 2024.25], CORE040_UNKNOWN['expiry']],
            'bool' => [['expire' => true], CORE040_UNKNOWN['expiry']],
            'array' => [['expire' => [1]], CORE040_UNKNOWN['expiry']],
            'held' => [['status' => 'on_hold', 'expire' => null, 'on_hold_expire_duration' => 86400], CORE040_UNKNOWN['expiry']],
            'held-positive' => [['status' => 'on_hold', 'expire' => 2000000000], CORE040_UNKNOWN['expiry']],
            'active-deferred' => [['expire' => 2000000000, 'on_hold_expire_duration' => 86400], CORE040_UNKNOWN['expiry']],
            'active-timeout' => [['expire' => null, 'on_hold_timeout' => '2024-02-29T03:04:05Z'], CORE040_UNKNOWN['expiry']],
            'expired-null' => [['status' => 'expired', 'expire' => null], CORE040_UNKNOWN['expiry']],
            'disabled-old-shape' => [['status' => 'disabled', 'expire' => null], CORE040_UNKNOWN['expiry']],
            'disabled-cleared' => [['status' => 'disabled', 'expire' => null,
                'on_hold_expire_duration' => null, 'on_hold_timeout' => null], $unboundedExpiry],
        ];
        foreach ($expiryCases as $name => [$fields, $evidence]) {
            $capture('expiry-' . $name, ['body' => $fields + $valid, 'expected' => $finite,
                'expected_time' => ['expiry' => $evidence, 'online' => CORE040_UNKNOWN['online']]]);
        }
        $onlineCases = [
            'utc' => ['2024-02-29T23:59:58Z', $seen],
            'sqlite' => ['2024-02-29 23:59:58.123456', $seen],
            'sqlite-no-fraction' => ['2024-02-29 23:59:58', $seen],
            'null' => [null, CORE040_UNKNOWN['online']],
            'online-sentinel' => ['online', CORE040_UNKNOWN['online']],
            'offline-sentinel' => ['offline', CORE040_UNKNOWN['online']],
            'go-zero' => ['0001-01-01T00:00:00Z', CORE040_UNKNOWN['online']],
            'mysql-zero' => ['0000-00-00 00:00:00', CORE040_UNKNOWN['online']],
            'non-leap-year' => ['2023-02-29T23:59:58Z', CORE040_UNKNOWN['online']],
            'leap-second' => ['2024-02-29T23:59:60Z', CORE040_UNKNOWN['online']],
            'hour-overflow' => ['2024-02-29T24:00:00Z', CORE040_UNKNOWN['online']],
            'missing-zone' => ['2024-02-29T23:59:58', CORE040_UNKNOWN['online']],
            'offset' => ['2024-02-29T23:59:58+03:30', CORE040_UNKNOWN['online']],
            'fraction-overflow' => ['2024-02-29 23:59:58.1234567', CORE040_UNKNOWN['online']],
            'space-and-zone' => ['2024-02-29 23:59:58Z', CORE040_UNKNOWN['online']],
        ];
        foreach ($onlineCases as $name => [$value, $evidence]) {
            $capture('online-' . $name, ['body' => ['online_at' => $value] + $valid, 'expected' => $finite,
                'expected_time' => ['expiry' => CORE040_UNKNOWN['expiry'], 'online' => $evidence]]);
        }
        foreach (['zero-number' => 0, 'array' => [], 'unparseable' => 'not a timestamp'] as $name => $value) {
            $capture('online-' . $name, ['body' => ['online_at' => $value] + $valid, 'expected' => $finite, 'legacy_online' => null]);
        }
        core039Check($db->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture left persistent tables.');

        if (($argv[1] ?? '') === '--export') {
            echo core039Json($retained), "\n";
        } else {
            printf("CORE-039/040 PHP %s / SQL %s: %d handler cases passed.\n",
                PHP_VERSION, $db->query('SELECT VERSION()')->fetchColumn(), count($retained));
            if (($argv[1] ?? '') === '--benchmark') {
                foreach (['cold' => $timeRecord, 'cached' => $warmTime + $timeRecord] as $name => $scenario) {
                    $times = [];
                    for ($i = 0; $i < 21; ++$i) {
                        [, $times[]] = $capture($name, $scenario);
                    }
                    sort($times, SORT_NUMERIC);
                    printf("%s median/p95 %.2f/%.2f ms.\n", $name, $times[10], $times[19]);
                }
            }
        }
    } finally {
        foreach ($servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
