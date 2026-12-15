<?php

declare(strict_types=1);

use Faoxima\Services\Panels\Drivers\Rebecca;

final class Core041RebeccaFixture
{
    private string $directory;
    private $server;
    public readonly string $origin;

    public function __construct()
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        if (!is_resource($listener)) {
            throw new RuntimeException('Cannot reserve Rebecca fixture socket.');
        }
        $address = stream_socket_get_name($listener, false);
        fclose($listener);
        $this->origin = 'http://' . $address;
        $this->directory = sys_get_temp_dir() . '/core041-' . bin2hex(random_bytes(6));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Cannot create private Rebecca fixture directory.');
        }
        $this->set([]);
        $environment = array_replace(getenv(), ['CORE041_TEST_DIR' => $this->directory]);
        unset($environment['PHP_CLI_SERVER_WORKERS']);
        $log = $this->directory . '/server.log';
        $this->server = proc_open([PHP_BINARY, '-S', $address, __FILE__],
            [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, null, $environment);
        try {
            if (!is_resource($this->server)) {
                throw new RuntimeException('Cannot launch Rebecca fixture.');
            }
            for ($attempt = 0; $attempt < 50; ++$attempt) {
                if (@file_get_contents($this->origin . '/ready') === 'ready') {
                    return;
                }
                usleep(20_000);
            }
            throw new RuntimeException('Rebecca fixture did not become ready.');
        } catch (Throwable $error) {
            $this->stop();
            throw $error;
        }
    }

    /** @param array<string, array{0:int,1:string,2?:int,3?:string}|list<array{0:int,1:string,2?:int,3?:string}>> $routes */
    public function set(array $routes): void
    {
        file_put_contents($this->directory . '/routes.json', json_encode($routes, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    public function append(array $entry): void
    {
        file_put_contents($this->directory . '/calls.log', json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }

    public function calls(): array
    {
        $file = $this->directory . '/calls.log';
        return is_file($file) ? array_map(static fn (string $line): array => json_decode($line, true, 16, JSON_THROW_ON_ERROR),
            file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
    }

    public function clearCalls(): void
    {
        file_put_contents($this->directory . '/calls.log', '', LOCK_EX);
    }

    public function stop(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        foreach (glob($this->directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public static function serve(string $directory): void
    {
        $target = $_SERVER['REQUEST_URI'];
        if ($target === '/ready' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1') {
            echo 'ready';
            return;
        }
        if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-only') {
            file_put_contents($directory . '/calls.log',
                json_encode(['unauthorized', $target], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
            http_response_code(401);
            return;
        }
        $method = $_SERVER['REQUEST_METHOD'];
        $call = [$method, $target];
        if ($method !== 'GET') {
            $call[] = file_get_contents('php://input');
            $call[] = $_SERVER['CONTENT_TYPE'] ?? '';
        }
        file_put_contents($directory . '/calls.log', json_encode($call, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        $routes = json_decode(file_get_contents($directory . '/routes.json'), true, 32, JSON_THROW_ON_ERROR);
        $route = "$method $target";
        if ($method === 'GET' && !isset($routes[$route])) {
            $route = $target;
        }
        $response = $routes[$route] ?? [];
        if (is_array($response[0] ?? null)) {
            $response = array_shift($routes[$route]);
            file_put_contents($directory . '/routes.json', json_encode($routes, JSON_THROW_ON_ERROR), LOCK_EX);
        }
        if ($response === []) {
            http_response_code(400);
            return;
        }
        [$status, $body] = $response;
        if (isset($response[2])) {
            usleep($response[2]);
        }
        if ($status === 302 || $status === 307) {
            header('Location: ' . ($response[3] ?? '/api/users/by-id/99'));
        }
        http_response_code($status);
        header('Content-Type: application/json');
        echo $body;
    }
}

if (PHP_SAPI === 'cli-server') {
    $directory = getenv('CORE041_TEST_DIR');
    if ($directory !== false) {
        Core041RebeccaFixture::serve($directory);
    } else {
        http_response_code(404);
    }
    return;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function core041Check(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core041Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_041_rebecca_id_read;charset=utf8mb4\z/', $dsn) === 1,
    'Use the empty CORE-041 disposable loopback database.');
$pdo = new PDO($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
core041Check($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty.');
$pdo->exec('CREATE TEMPORARY TABLE marzban_panel (id INT, name_panel VARCHAR(40), type VARCHAR(20), url_panel VARCHAR(250), api_key VARCHAR(40))
    DEFAULT COLLATE=utf8mb4_unicode_ci');

$fixture = new Core041RebeccaFixture();
try {
    $pdo->prepare("INSERT INTO marzban_panel VALUES (1, 'fixture', 'rebecca', ?, 'fixture-only'), (2, 'other', 'marzban', ?, 'fixture-only')")
        ->execute([$fixture->origin . '/', $fixture->origin]);
    $GLOBALS['setting'] = ['panel_curl_timeout' => 5];

    $path = '/api/users/by-id/';
    $shape = '{"id":42,"username":"fixture-renamed","status":"active","used_traffic":0}';
    $tests = [
        'exact' => ['42', 200, $shape, 'ok'],
        'unsafe JS integer' => ['9007199254740993', 200, '{"id":9007199254740993,"username":"alice","status":"limited"}', 'ok'],
        'max int64' => ['9223372036854775807', 200, '{"id":9223372036854775807,"username":"alice","status":"on_hold"}', 'ok'],
        'wrong ID' => ['42', 200, '{"id":43,"username":"alice","status":"active"}', 'invalid_response'],
        'missing ID' => ['42', 200, '{"username":"alice","status":"active"}', 'invalid_response'],
        'float ID' => ['42', 200, '{"id":42.0,"username":"alice","status":"active"}', 'invalid_response'],
        'noncanonical ID' => ['42', 200, '{"id":"0042","username":"alice","status":"active"}', 'invalid_response'],
        'bad name' => ['42', 200, '{"id":42,"username":" alice ","status":"active"}', 'invalid_response'],
        'invalid name character' => ['42', 200, '{"id":42,"username":"alice/a","status":"active"}', 'invalid_response'],
        'bad status' => ['42', 200, '{"id":42,"username":"alice","status":"unknown"}', 'invalid_response'],
        'empty object' => ['42', 200, '{}', 'invalid_response'],
        'non-JSON' => ['42', 200, '<fixture>', 'invalid_response'],
        'typed absence' => ['42', 404, '{"detail":"User not found"}', 'not_found'],
        'unknown route' => ['42', 404, '{"detail":"not found"}', 'invalid_response'],
        'proxy 404' => ['42', 404, '<fixture>', 'invalid_response'],
        'redirect' => ['42', 302, $shape, 'invalid_response'],
        'forbidden' => ['42', 403, '{"detail":"User not found"}', 'http_error'],
        'service error' => ['42', 503, '{"detail":"User not found"}', 'http_error'],
    ];
    $samples = [];
    foreach ($tests as $label => [$id, $status, $body, $expected]) {
        $fixture->set([$path . $id => [$status, $body]]);
        $fixture->clearCalls();
        $start = hrtime(true);
        $result = Rebecca::rebeccaGetUserById('fixture', $id);
        $samples[] = (hrtime(true) - $start) / 1e6;
        core041Check($fixture->calls() === [['GET', $path . $id]], "$label expected one ID-only GET.");
        core041Check(($result['status'] ?? null) === ($expected === 'ok'), "$label status.");
        core041Check(match ($expected) {
            'ok' => $result['user_id'] === $id && (string) $result['data']['id'] === $id,
            'http_error' => $result['http_code'] === $status && empty($result['not_found']),
            'not_found' => $result['not_found'] === true && $result['http_code'] === 404,
            default => $result['invalid_response'] === true && empty($result['not_found'])
                && ($status !== 404 || $result['http_code'] === null),
        }, "$label outcome.");
    }
    foreach ([
        [200, $shape, 'fixture-renamed', true],
        [200, $shape, 'previous-name', false],
        [201, $shape, 'fixture-renamed', false],
        [200, str_replace('"active"', '"deleted"', $shape), 'fixture-renamed', false],
        [200, str_replace('42', '43', $shape), 'fixture-renamed', false],
        [404, '{"detail":"Not Found"}', 'fixture-renamed', false],
    ] as [$status, $body, $name, $allowed]) {
        $fixture->set([$path . '42' => [$status, $body]]);
        $fixture->clearCalls();
        $observed = Rebecca::rebeccaObserveBoundUser('fixture', '42', $name);
        core041Check(($observed !== null) === $allowed && $fixture->calls() === [['GET', $path . '42']],
            'Bound observation requires the current name and exact ID and keeps one read.');
    }
    $fixture->set([$path . '42' => [200, $shape, 5_200_000]]);
    $fixture->clearCalls();
    $timedOut = Rebecca::rebeccaGetUserById('fixture', '42');
    core041Check(!$timedOut['status'] && !empty($timedOut['invalid_response']) && empty($timedOut['not_found'])
        && $fixture->calls() === [['GET', $path . '42']], 'Timed out read must not retry or report absence.');
    $fixture->clearCalls();
    foreach (['0', '-1', '+42', '042', ' 42', '۴۲', '42/', '42e0', '9223372036854775808', 42, true, 42.0, null] as $input) {
        core041Check(!Rebecca::rebeccaGetUserById('fixture', $input)['status'], 'Invalid request ID.');
    }
    core041Check(!Rebecca::rebeccaGetUserById('other', '42')['status'], 'A different driver cannot service this request.');
    core041Check(!Rebecca::rebeccaGetUserById('Fixture', '42')['status'] && $fixture->calls() === [],
        'Case aliases of panel bindings and invalid inputs must make no request.');
    core041Check($pdo->query('SELECT url_panel FROM marzban_panel WHERE id=1')->fetchColumn() === $fixture->origin . '/',
        'By-ID reads must leave the stored URL unchanged.');
    $pdo->prepare("INSERT INTO marzban_panel VALUES (3, 'fixture', 'rebecca', ?, 'fixture-only')")->execute([$fixture->origin]);
    core041Check(!Rebecca::rebeccaGetUserById('fixture', '42')['status'] && $fixture->calls() === [],
        'A duplicate panel binding must fail before HTTP even after a successful read.');
    sort($samples, SORT_NUMERIC);
    printf("CORE-041 Rebecca by-ID: %d HTTP vectors, exact GET/invalid-input and read-only checks passed (loopback median %.2f ms).\n",
        count($tests) + 1, $samples[intdiv(count($samples), 2)]);
} finally {
    $fixture->stop();
}
