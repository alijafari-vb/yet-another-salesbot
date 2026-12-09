<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers {
    function time(): int
    {
        return $GLOBALS['plat004Now'];
    }

    function hash_hmac(string $algorithm, string $data, string $key): string
    {
        if (!in_array($key, $GLOBALS['plat004FixtureKeys'], true)) {
            throw new \RuntimeException('Signing or verification reached HMAC with an invalid fixture key.');
        }
        ++$GLOBALS['plat004HmacCalls'];
        return \hash_hmac($algorithm, $data, $key);
    }
}

namespace {
    use Faoxima\Api\Handlers\ConfigFileHandler;
    use Faoxima\Api\Runtime\MiniApp;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    function check(bool $condition, string $description): void
    {
        if (!$condition) {
            throw new RuntimeException($description);
        }
    }

    $now = $GLOBALS['plat004Now'] = 1_780_000_000;
    $GLOBALS['plat004HmacCalls'] = 0;
    $key = '123456789:' . str_repeat('Ab1_-', 7);
    $otherKey = '123456789:' . str_repeat('Cd2_-', 7);
    $GLOBALS['plat004FixtureKeys'] = [$key, $otherKey];
    $userId = 123456789;
    $outOfRange = substr_replace((string) PHP_INT_MAX, '8', -1);
    unset($GLOBALS['APIKEY']);

    if (isset($argv[1])) {
        $scenario = $argv[1];
        if ($scenario !== 'missing-key') {
            $GLOBALS['APIKEY'] = $scenario === 'invalid-key' ? 'placeholder' : $key;
        }

        [$class, $mode] = MiniApp::rx_miniapp_handler_route(MiniApp::rx_miniapp_routes()['config_dl_token']);
        check($class === ConfigFileHandler::class && $mode === 'token', 'Unexpected token route');
        // Supply authenticated request state without invoking BaseHandler's settings query.
        $handler = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        (new ReflectionProperty($class, 'method'))->setValue($handler, 'GET');
        (new ReflectionProperty($class, 'user'))->setValue($handler, [
            'id' => $scenario === 'invalid-user' ? $outOfRange : (string) $userId,
        ]);
        $handler->mode = $mode;
        register_shutdown_function(static function (): void {
            fwrite(STDERR, (string) http_response_code());
        });
        $handler->handle();
        throw new RuntimeException('Token handler returned without an API response.');
    }

    $GLOBALS['APIKEY'] = $key;
    $token = ConfigFileHandler::signDownloadToken($userId);
    $payload = $userId . '.' . ($now + 300);
    $signature = substr(\hash_hmac('sha256', $payload, $key), 0, 32);
    check($token === $payload . '.' . $signature, 'Existing format, signature and 300-second issuance');
    check(ConfigFileHandler::verifyDownloadToken($token) === $userId, 'Valid token returns its user');

    unset($GLOBALS['APIKEY']);
    check(ConfigFileHandler::signDownloadToken($userId) === null, 'Absent key prevents signing');
    check(ConfigFileHandler::verifyDownloadToken($token) === null, 'Absent key prevents verification');
    foreach ([
        'null' => null,
        'empty' => '',
        'blank' => " \t",
        'placeholder' => '123456:your-telegram-bot-token',
        'whitespace suffix' => $key . "\n",
        'zero bot ID' => '0:' . str_repeat('Ab1_-', 7),
        'integer' => 123456,
        'boolean' => true,
        'array' => [$key],
        'object' => (object) ['key' => $key],
    ] as $case => $invalidKey) {
        $GLOBALS['APIKEY'] = $invalidKey;
        check(ConfigFileHandler::signDownloadToken($userId) === null, "Invalid $case key prevents signing");
        check(ConfigFileHandler::verifyDownloadToken($token) === null, "Invalid $case key prevents verification");
    }
    $GLOBALS['APIKEY'] = $otherKey;
    check(ConfigFileHandler::verifyDownloadToken($token) === null, 'Wrong key rejects an ordinary grant');
    $GLOBALS['APIKEY'] = $key;

    $expiry = (string) ($now + 300);
    $calls = $GLOBALS['plat004HmacCalls'];
    foreach (['0', '-1', '+1', '01', '1e2', '1.2', ' 1', "1\n", '۱۲', $outOfRange, str_repeat('9', 4096)] as $field) {
        check(ConfigFileHandler::verifyDownloadToken("$field.$expiry.$signature") === null, 'Invalid user field');
        check(ConfigFileHandler::verifyDownloadToken("$userId.$field.$signature") === null, 'Invalid expiry field');
    }
    foreach (['', $payload, "$token.extra", "$payload.", "$payload.short"] as $malformed) {
        check(ConfigFileHandler::verifyDownloadToken($malformed) === null, 'Malformed token envelope');
    }
    check($GLOBALS['plat004HmacCalls'] === $calls, 'Malformed and out-of-range values are rejected before HMAC');
    $differentSignature = ($signature[0] === '0' ? '1' : '0') . substr($signature, 1);
    check(ConfigFileHandler::verifyDownloadToken($payload . '.' . $differentSignature) === null, 'Invalid signature');
    check(ConfigFileHandler::signDownloadToken(0) === null, 'Zero user cannot receive a grant');
    check(ConfigFileHandler::signDownloadToken(-1) === null, 'Negative user cannot receive a grant');
    check(ConfigFileHandler::signDownloadToken($userId, PHP_INT_MAX) === null, 'Signing rejects expiry overflow');
    $maxToken = ConfigFileHandler::signDownloadToken(PHP_INT_MAX, PHP_INT_MAX - $now);
    check($maxToken !== null && ConfigFileHandler::verifyDownloadToken($maxToken) === PHP_INT_MAX, 'Maximum representable user and expiry round trip');
    $minimumTtlToken = ConfigFileHandler::signDownloadToken($userId, 30);
    check(str_starts_with($minimumTtlToken ?? '', $userId . '.' . ($now + 60) . '.'), 'Existing minimum TTL of the helper');
    $longerTtlToken = ConfigFileHandler::signDownloadToken($userId, 900);
    check(str_starts_with($longerTtlToken ?? '', $userId . '.' . ($now + 900) . '.'), 'Existing explicit TTL of the helper');
    $GLOBALS['plat004Now'] = $now + 300;
    check(ConfigFileHandler::verifyDownloadToken($token) === $userId, 'Valid at the existing exact-second expiry boundary');
    $GLOBALS['plat004Now'] = $now + 301;
    check(ConfigFileHandler::verifyDownloadToken($token) === null, 'Expired one second after the boundary');

    $responses = [
        'valid' => [200, ['status' => true, 'msg' => 'Successful', 'obj' => ['dl_token' => $token, 'ttl' => 300]]],
        'missing-key' => [503, ['status' => false, 'msg' => 'Download token unavailable', 'obj' => []]],
        'invalid-key' => [503, ['status' => false, 'msg' => 'Download token unavailable', 'obj' => []]],
        'invalid-user' => [403, ['status' => false, 'msg' => 'Invalid user', 'obj' => []]],
    ];
    foreach ($responses as $scenario => [$expectedCode, $expectedBody]) {
        $process = proc_open([PHP_BINARY, __FILE__, $scenario], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        check(is_resource($process), "Start token route for $scenario");
        $body = stream_get_contents($pipes[1]);
        $code = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0 && $code === (string) $expectedCode, "Token route HTTP status for $scenario");
        check(json_decode($body, true, 512, JSON_THROW_ON_ERROR) === $expectedBody, "Token route JSON response for $scenario");
    }

    echo "PLAT-004 download signing regressions passed.\n";
}
