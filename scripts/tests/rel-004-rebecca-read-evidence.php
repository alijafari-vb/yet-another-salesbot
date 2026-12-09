<?php

declare(strict_types=1);

namespace Faoxima\Core\Database {
    final class Db
    {
        public static string $fixtureBase;

        public static function select(...$args): array
        {
            return ['type' => 'rebecca', 'url_panel' => self::$fixtureBase . '/' . $args[3], 'api_key' => 'fixture-only'];
        }
    }
}

namespace {
    use Faoxima\Core\Bootstrap\Autoloader;
    use Faoxima\Core\Database\Db;
    use Faoxima\Services\Panels\Drivers\Rebecca;
    use Faoxima\Services\Panels\PanelCapability;

    $fixtures = [
        'empty-object' => [200, '{}'],
        'empty-array' => [200, '[]'],
        'malformed' => [200, '<html>fixture</html>'],
        'scalar' => [200, 'true'],
        'no-content' => [204, ''],
        'redirect' => [302, '{"username":"alice","status":"active","version":"fixture","users":[],"items":[]}'],
        'unauthorized' => [401, '{"detail":"User not found"}'],
        'forbidden' => [403, '{"detail":"Not allowed"}'],
        'rate-limited' => [429, '{"detail":"Wait"}'],
        'unavailable' => [503, '{"detail":"User not found"}'],
        'user-not-found' => [404, '{"detail":"User not found"}'],
        'legacy-not-found' => [404, '{"message":"User does not exist"}'],
        'proxy-not-found' => [404, '{"detail":"Not found"}'],
        'html-not-found' => [404, '<html>Not found</html>'],
        'wrong-user' => [200, '{"username":"bob","status":"active"}'],
        'case-alias' => [200, '{"username":"Alice","status":"active"}'],
        'missing-user' => [200, '{"status":"active"}'],
        'missing-state' => [200, '{"username":"alice"}'],
        'invalid-state' => [200, '{"username":"alice","status":"unknown"}'],
        'modern-user' => [200, '{"id":7,"username":"alice","status":"active","used_traffic":1024,"data_limit":2048}'],
        'legacy-user' => [200, '{"username":"alice","status":"on_hold","subscription_url":"/sub/fixture"}'],
        'masked-user' => [200, '{"username":"alice","status":"active","used_traffic":0,"lifetime_used_traffic":0}'],
        'invalid-usage' => [200, '{"username":"alice","status":"active","used_traffic":-1}'],
        'empty-users' => [200, '{"users":[],"total":0}'],
        'users-object' => [200, '{"users":{}}'],
        'users-object-index' => [200, '{"users":{"0":{"username":"alice","status":"on_hold"}}}'],
        'users-null' => [200, '{"users":null}'],
        'users-partial' => [200, '{"users":[{"username":"alice","status":"on_hold"},{"status":"on_hold"}]}'],
        'valid-users' => [200, '{"users":[{"username":"alice","status":"on_hold","used_traffic":0}],"total":1}'],
        'modern-system' => [200, '{"version":"fixture","total_user":0,"memory":{"current":0,"total":2048}}'],
        'legacy-system' => [200, '{"total_user":"0","users_active":"0"}'],
        'invalid-system' => [200, '{"version":"fixture","total_user":0,"cpu_usage":"unknown"}'],
        'empty-insights' => [200, '{"items":[]}'],
        'items-object' => [200, '{"items":{}}'],
        'sources-object' => [200, '{"items":[{"user_label":"alice","sources":{}}]}'],
        'insights-partial' => [200, '{"items":[{"user_key":"alice","sources":["192.0.2.1"]},{"sources":["192.0.2.2"]}]}'],
        'valid-insights' => [200, '{"items":[{"user_key":"alice","user_label":"alice","sources":["192.0.2.1","192.0.2.1"]},{"user_label":"bob","sources":["192.0.2.2"]}]}'],
    ];

    if (PHP_SAPI === 'cli-server') {
        $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        [$scenario, $route] = array_pad(explode('/', ltrim($path, '/'), 2), 2, '');
        if ($_SERVER['REQUEST_METHOD'] !== 'GET' || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-only'
            || !isset($fixtures[$scenario]) || !in_array($route, ['api/user/alice', 'api/users', 'api/system', 'api/core/access/insights', 'api/admin'], true)) {
            http_response_code(400);
            return;
        }
        if ($route === 'api/users' && ($_GET['status'] ?? '') !== 'on_hold') {
            http_response_code(400);
            return;
        }
        [$code, $body] = $route === 'api/admin' ? $fixtures['proxy-not-found'] : $fixtures[$scenario];
        if ($code === 302) {
            header('Location: /modern-user/api/user/alice');
        }
        http_response_code($code);
        header('Content-Type: application/json');
        echo $body;
        return;
    }

    require_once __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
    Autoloader::register();
    $GLOBALS['setting'] = ['panel_curl_timeout' => 2];
    $checks = 0;

    function checkRead(bool $condition, string $test): void
    {
        if (!$condition) {
            throw new RuntimeException($test);
        }
        $GLOBALS['checks']++;
    }

    function reserveReadAddress(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Unable to allocate Rebecca fixture address');
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        return $address;
    }

    $address = reserveReadAddress();
    $tmp = tempnam(sys_get_temp_dir(), 'rel-004-');
    if ($tmp === false) {
        throw new RuntimeException('Unable to allocate Rebecca fixture log');
    }
    ini_set('error_log', $tmp);
    $server = proc_open([PHP_BINARY, '-S', $address, __FILE__], [0 => ['pipe', 'r'], 1 => ['file', $tmp, 'a'], 2 => ['file', $tmp, 'a']], $pipes);
    if (!is_resource($server)) {
        unlink($tmp);
        throw new RuntimeException('Unable to start Rebecca HTTP fixture');
    }
    try {
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(20000);
        }
        checkRead($attempt < 50, 'HTTP fixture did not start');
        Db::$fixtureBase = 'http://' . $address;

        foreach (['empty-object', 'empty-array', 'malformed', 'scalar', 'no-content', 'redirect', 'wrong-user', 'case-alias', 'missing-user', 'missing-state', 'invalid-state'] as $name) {
            $result = Rebecca::rebeccaGetUser($name, 'alice');
            checkRead(!$result['status'] && !empty($result['invalid_response']), "Unusable user evidence: $name");
        }
        foreach (['user-not-found', 'legacy-not-found'] as $name) {
            $result = Rebecca::rebeccaGetUser($name, 'alice');
            checkRead(!$result['status'] && $result['http_code'] === 404 && $result['not_found'] === true, "Confirmed absence: $name");
        }
        foreach (['proxy-not-found', 'html-not-found'] as $name) {
            $result = Rebecca::rebeccaGetUser($name, 'alice');
            checkRead(!$result['status'] && !empty($result['invalid_response']) && ($result['http_code'] ?? null) !== 404
                && $result['response_http_code'] === 404 && empty($result['not_found']), "Ambiguous absence: $name");
        }
        foreach (['unauthorized' => 401, 'forbidden' => 403, 'rate-limited' => 429, 'unavailable' => 503] as $name => $code) {
            $result = Rebecca::rebeccaGetUser($name, 'alice');
            checkRead(!$result['status'] && $result['http_code'] === $code && empty($result['not_found'])
                && strcasecmp((string) $result['msg'], 'User not found') !== 0, "HTTP error stays distinct from absence: $name");
        }
        $result = Rebecca::rebeccaGetUser('modern-user', 'alice');
        checkRead($result['status'] && $result['data']['id'] === 7 && $result['data']['data_limit'] === 2048
            && $result['usage_bytes'] === 1024, 'Positive usage and expected fields survive');
        foreach (['legacy-user', 'masked-user', 'invalid-usage'] as $name) {
            $result = Rebecca::rebeccaGetUser($name, 'alice');
            checkRead($result['status'] && array_key_exists('usage_bytes', $result) && $result['usage_bytes'] === null
                && $result['data']['username'] === 'alice', "Unknown usage does not invalidate identity: $name");
        }
        $legacy = Rebecca::rebeccaGetUser('legacy-user', 'alice');
        checkRead(!array_key_exists('used_traffic', $legacy['data']) && $legacy['data']['subscription_url'] === '/sub/fixture', 'Legacy user can omit usage and ID');
        $masked = Rebecca::rebeccaGetUser('masked-user', 'alice');
        checkRead($masked['data']['used_traffic'] === 0 && $masked['usage_bytes'] === null, 'Wire zero retained separately from usage evidence');

        foreach (['empty-object', 'users-object', 'users-object-index', 'users-null', 'users-partial', 'redirect'] as $name) {
            $result = Rebecca::rebeccaGetOnHoldUsers($name);
            checkRead(!$result['status'] && !empty($result['invalid_response']) && !isset($result['users']), "Invalid on-hold list: $name");
        }
        checkRead(Rebecca::rebeccaGetOnHoldUsers('empty-users') === ['status' => true, 'users' => []], 'Valid empty on-hold list');
        checkRead(Rebecca::rebeccaGetOnHoldUsers('valid-users')['users'][0]['username'] === 'alice', 'Valid on-hold row');

        foreach (['empty-object', 'no-content', 'invalid-system', 'redirect'] as $name) {
            $result = Rebecca::rebeccaSystemStats($name);
            checkRead(!$result['status'] && !empty($result['invalid_response']), "Invalid system body: $name");
            foreach ([false, true] as $requireJson) {
                $result = Rebecca::rebeccaTestConnection(Db::$fixtureBase . '/' . $name, 'fixture-only', $requireJson);
                checkRead(!$result['status'] && !empty($result['invalid_response']), "Invalid connection evidence: $name");
            }
        }
        $report = PanelCapability::rx_cap_new_report(['type' => 'rebecca', 'name_panel' => 'fixture']);
        Rebecca::rebeccaCapabilityReport(['type' => 'rebecca', 'url_panel' => Db::$fixtureBase . '/empty-object', 'api_key' => 'fixture-only'], $report);
        checkRead($report['checks']['connection']['status'] === 'failed', 'Admin capability fallback rejects malformed system evidence');
        foreach (['modern-system', 'legacy-system'] as $name) {
            checkRead(Rebecca::rebeccaSystemStats($name)['status'], "Supported system body: $name");
            checkRead(Rebecca::rebeccaTestConnection(Db::$fixtureBase . '/' . $name, 'fixture-only', true)['status'], "Supported connection body: $name");
        }

        foreach (['empty-object', 'items-object', 'sources-object', 'insights-partial', 'redirect'] as $name) {
            $index = Rebecca::rebeccaClientIpIndex($name);
            $permission = Rebecca::rebeccaAccessInsightsPermissionStatus($name);
            checkRead(!$index['status'] && !empty($index['invalid_response']) && !isset($index['users']), "Invalid insights index: $name");
            checkRead(!$permission['status'] && !empty($permission['invalid_response']), "Invalid insights permission evidence: $name");
        }
        checkRead(Rebecca::rebeccaClientIpIndex('empty-insights') === ['status' => true, 'users' => []], 'Valid empty insights response');
        checkRead(Rebecca::rebeccaClientIpIndex('valid-insights')['users'] === ['alice' => ['192.0.2.1'], 'bob' => ['192.0.2.2']], 'Valid legacy label and de-duplicated IPs');
        checkRead(Rebecca::rebeccaAccessInsightsPermissionStatus('forbidden')['reason'] === 'forbidden', 'Forbidden insights remains distinct');

        Db::$fixtureBase = 'http://' . reserveReadAddress();
        $result = Rebecca::rebeccaGetUser('no-transport', 'alice');
        checkRead(!$result['status'] && !empty($result['invalid_response']) && empty($result['not_found']), 'Missing transport is not absence');
        checkRead(Rebecca::rebeccaDecodeResponse(['status' => 204, 'body' => ''])['status'], 'Legacy mutation decoder still accepts HTTP 204');
        echo "REL-004 Rebecca read evidence passed ($checks checks).\n";
    } finally {
        proc_terminate($server);
        proc_close($server);
        unlink($tmp);
    }
}
