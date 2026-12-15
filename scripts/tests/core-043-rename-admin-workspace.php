<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSubscriptionRename as Rename;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once __DIR__ . '/core-043-manual-subscription-rename.php';

const CORE043_WORKSPACE_DB = 'faoxima_core_043_rename_admin_workspace';
const CORE043_WEB_SUB = '1111111111111111';
const CORE043_WEB_UNCERTAIN = '2222222222222222';
const CORE043_WEB_RACE = '3333333333333333';

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    core043Check($_SERVER['REMOTE_ADDR'] === '127.0.0.1' && is_file($root . '/fixture-sentinel'), 'Invalid fixture server.');
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (in_array($path, ['/panel/css/theme.css', '/panel/css/admin-workspace.css', '/panel/css/manual-sales.css',
        '/panel/js/theme.js'], true)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    switch ($path) {
        case '/fixture-ready':
        case '/panel/login.php':
            http_response_code(204);
            break;
        case '/fixture-finish':
            core043Check(($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
                && hash_equals(trim(file_get_contents($root . '/fixture-sentinel')), $_SERVER['HTTP_X_FIXTURE_KEY'] ?? ''), 'Invalid finish request.');
            touch($root . '/finished');
            http_response_code(204);
            break;
        case '/panel/fixture-login.php':
            require $root . '/config.php';
            Csrf::fx_session_start();
            $name = $_GET['role'] ?? '';
            core043Check(in_array($name, ['admin', 'support', 'another'], true), 'Invalid fixture role.');
            PanelAccess::authenticate(WebAccess::findByUsername($pdo, 'fixture-' . $name));
            http_response_code(204);
            break;
        case '/panel/manual_subscription_rename.php':
            require $root . '/panel/manual_subscription_rename.php';
            break;
        default:
            http_response_code(404);
    }
    return;
}

function core043WebRequest(string $base, string $path, string &$cookie, ?array $form = null): array
{
    $headers = ['Cookie: ' . $cookie, 'Origin: ' . $base];
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $context = stream_context_create(['http' => [
        'method' => $form === null ? 'GET' : 'POST',
        'content' => $form === null ? '' : http_build_query($form),
        'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => false, 'timeout' => 12,
    ]]);
    $body = file_get_contents($base . $path, false, $context);
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/\ASet-Cookie: ([^;]+)/i', $header, $match)) {
            $cookie = $match[1];
        }
    }
    return [(int) explode(' ', $http_response_header[0] ?? ' ')[1], $body];
}

function core043Field(string $html, string $name): string
{
    core043Check(preg_match('/name="' . preg_quote($name, '/') . '" value="([a-f0-9]+)"/', $html, $match) === 1, "Missing $name.");
    return $match[1];
}

function core043HttpSuite(string $base): void
{
    $url = '/panel/manual_subscription_rename.php?subscription=' . CORE043_WEB_SUB;
    $cookie = '';
    core043Check(core043WebRequest($base, $url, $cookie)[0] === 303, 'Anonymous redirect.');
    core043WebRequest($base, '/panel/fixture-login.php?role=support', $cookie);
    core043Check(core043WebRequest($base, $url, $cookie)[0] === 403, 'Staff denied.');
    core043WebRequest($base, '/panel/fixture-login.php?role=admin', $cookie);
    [$status, $html] = core043WebRequest($base, $url, $cookie);
    core043Check($status === 200 && str_contains($html, 'data-rename-state="ready"'), 'Administrator page ready.');
    $preview = ['_action' => 'preview', 'new_name' => 'web_new'];
    core043Check(core043WebRequest($base, $url, $cookie, $preview)[0] === 403, 'Missing CSRF rejected.');
    $preview['_csrf'] = core043Field($html, '_csrf');
    core043Check(core043WebRequest($base, $url, $cookie, $preview)[0] === 303, 'Preview uses PRG.');
    [, $confirm] = core043WebRequest($base, $url, $cookie);
    core043Check(str_contains($confirm, 'data-rename-state="preview"') && str_contains($confirm, 'web_new'), 'Preview includes exact intent.');
    $form = ['_action' => 'confirm', '_csrf' => core043Field($confirm, '_csrf'), 'intent' => core043Field($confirm, 'intent')];
    $wrong = $url . '0';
    core043Check(core043WebRequest($base, $wrong, $cookie, $form)[0] === 303, 'Other subscription cannot consume the intent.');
    core043Check(core043WebRequest($base, $url, $cookie, $form)[0] === 303, 'Confirmation uses PRG.');
    core043Check(core043WebRequest($base, $url, $cookie, $form)[0] === 303, 'Duplicate confirmation is neutral.');
    [, $confirmed] = core043WebRequest($base, $url, $cookie);
    core043Check(str_contains($confirmed, 'data-rename-state="confirmed"') && str_contains($confirmed, '<bdi>web_new</bdi>'),
        'Actual page shows projected local name.');

    $url = '/panel/manual_subscription_rename.php?subscription=' . CORE043_WEB_UNCERTAIN;
    [, $html] = core043WebRequest($base, $url, $cookie);
    $preview = ['_action' => 'preview', 'new_name' => 'uncertain_new', '_csrf' => core043Field($html, '_csrf')];
    core043Check(core043WebRequest($base, $url, $cookie, $preview)[0] === 303, 'Uncertain case preview.');
    [, $html] = core043WebRequest($base, $url, $cookie);
    core043WebRequest($base, $url, $cookie,
        ['_action' => 'confirm', '_csrf' => core043Field($html, '_csrf'), 'intent' => core043Field($html, 'intent')]);
    [, $html] = core043WebRequest($base, $url, $cookie);
    core043Check(str_contains($html, 'data-rename-state="review"'), 'Uncertain result exposes read-only recovery.');
    core043WebRequest($base, $url, $cookie,
        ['_action' => 'recover', '_csrf' => core043Field($html, '_csrf'), 'intent' => core043Field($html, 'intent')]);
    [, $html] = core043WebRequest($base, $url, $cookie);
    core043Check(str_contains($html, 'data-rename-state="confirmed"') && !str_contains($html, 'links.invalid'),
        'Read-only recovery projects the intended name without rendering credentials.');

    $url = '/panel/manual_subscription_rename.php?subscription=' . CORE043_WEB_RACE;
    [, $html] = core043WebRequest($base, $url, $cookie);
    core043WebRequest($base, $url, $cookie, ['_action' => 'preview', 'new_name' => 'race_new', '_csrf' => core043Field($html, '_csrf')]);
    [, $html] = core043WebRequest($base, $url, $cookie);
    core043WebRequest($base, $url, $cookie, ['_action' => 'confirm', '_csrf' => core043Field($html, '_csrf'), 'intent' => core043Field($html, 'intent')]);
    [, $html] = core043WebRequest($base, $url, $cookie);
    core043Check(str_contains($html, 'data-rename-state="review"') && str_contains($html, '<bdi>race_old</bdi>'), 'External race keeps the local binding in review.');
    core043WebRequest($base, $url, $cookie, ['_action' => 'recover', '_csrf' => core043Field($html, '_csrf'), 'intent' => core043Field($html, 'intent')]);
}

$pdo = core043Pdo(CORE043_WORKSPACE_DB);
$panelFixture = new Core041RebeccaFixture();
$root = sys_get_temp_dir() . '/core043-rename-page-' . bin2hex(random_bytes(6));
$server = null;
try {
    core043Setup($pdo, $panelFixture->origin);
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-admin','administrator','test',NULL),
        ('102','fixture-support','support','test',NULL),('103','fixture-another','administrator','test',NULL)");
    core043Seed($pdo, CORE043_WEB_SUB, '42', 'web_old');
    core043Seed($pdo, CORE043_WEB_UNCERTAIN, '43', 'uncertain_old');
    core043Seed($pdo, CORE043_WEB_RACE, '44', 'race_old');
    $ok = core043Row(42, 'web_new', 'https://links.invalid/web-new');
    $old = core043Row(42, 'web_old');
    $uncertain = core043Row(43, 'uncertain_old');
    $race = core043Row(44, 'race_old');
    $panelFixture->set([
        '/api/admin' => core043Admin(),
        'GET /api/users/by-id/42' => [$old, $old, $old, $ok],
        'PATCH /api/users/by-id/42' => $ok,
        'GET /api/users/by-id/43' => [$uncertain, $uncertain, $uncertain, core043Row(43, 'uncertain_new')],
        'PATCH /api/users/by-id/43' => [503, '{}'],
        'GET /api/users/by-id/44' => [$race, $race, core043Row(44, 'external_name'), core043Row(44, 'external_name')],
    ]);

    $source = dirname(__DIR__, 2);
    core043Check(mkdir($root, 0700) && mkdir($root . '/panel', 0700) && mkdir($root . '/sessions', 0700), 'Could not stage page.');
    core043Check(symlink($source . '/src', $root . '/src') && symlink($source . '/panel/lib', $root . '/panel/lib')
        && symlink($source . '/panel/css', $root . '/panel/css') && symlink($source . '/panel/js', $root . '/panel/js')
        && copy($source . '/panel/manual_subscription_rename.php', $root . '/panel/manual_subscription_rename.php'), 'Could not stage production route.');
    file_put_contents($root . '/config.php', "<?php\n\$pdo = core043Pdo(CORE043_WORKSPACE_DB);\n\$adminnumber = '101';\n\$GLOBALS['setting'] = ['panel_curl_timeout' => 5];\n");
    $key = bin2hex(random_bytes(16));
    file_put_contents($root . '/fixture-sentinel', $key);
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    core043Check(is_resource($probe), 'Cannot allocate fixture port.');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $env = getenv();
    unset($env['PHP_CLI_SERVER_WORKERS']);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-S', $address, '-t', $root, __FILE__],
        [['file', '/dev/null', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, null, $env);
    core043Check(is_resource($server), 'Cannot start workspace fixture.');
    $base = 'http://' . $address;
    for ($i = 0; $i < 50 && @file_get_contents($base . '/fixture-ready') === false; ++$i) {
        usleep(20_000);
    }
    if (in_array('--browser', $argv, true)) {
        $browser = proc_open(['node', __DIR__ . '/core-043-rename-admin-workspace.cjs', $base, $key],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        core043Check(is_resource($browser) && proc_close($browser) === 0 && is_file($root . '/finished'), 'Browser fixture failed.');
    } elseif (in_array('--serve', $argv, true)) {
        // This random value only ends this disposable fixture. It carries no app authorization.
        printf("CORE043_BROWSER %s %s\n", $base, $key);
        $deadline = time() + 180;
        while (!is_file($root . '/finished') && time() < $deadline) {
            clearstatcache(true, $root . '/finished');
            usleep(100_000);
        }
        core043Check(is_file($root . '/finished'), 'Browser fixture did not finish.');
    } else {
        core043HttpSuite($base);
    }
    core043Check(core043Writes($panelFixture) === [
        ['PATCH', '/api/users/by-id/42', '{"username":"web_new"}', 'application/json'],
        ['PATCH', '/api/users/by-id/43', '{"username":"uncertain_new"}', 'application/json'],
    ], 'Page, replay, race and recovery emitted exactly two intended PATCH requests.');
    $names = $pdo->query('SELECT username FROM admin_manual_subscription ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    core043Check($names === ['web_new', 'uncertain_new', 'race_old'], 'Only confirmed provider names reach the manual ledger.');
    $history = $pdo->query('SELECT username,amount FROM admin_manual_sale ORDER BY id')->fetchAll(PDO::FETCH_NUM);
    core043Check($history === [['web_old', 123], ['uncertain_old', 123], ['race_old', 123]], 'Historical order names and amounts survive page operations.');
    core043Check($pdo->query("SELECT state FROM admin_manual_subscription_rename WHERE subscription_id='" . CORE043_WEB_RACE . "'")->fetchColumn() === 'review',
        'External change during preflight remains in durable review.');
    $countBefore = count($panelFixture->calls());
    $pdo->exec('RENAME TABLE admin_manual_subscription_rename TO fixture_saved_rename');
    try {
        $cookie = '';
        core043WebRequest($base, '/panel/fixture-login.php?role=admin', $cookie);
        [, $html] = core043WebRequest($base, '/panel/manual_subscription_rename.php?subscription=' . CORE043_WEB_SUB, $cookie);
        core043Check(str_contains($html, 'data-rename-state="unavailable"') && !Rename::available($pdo)
            && str_contains($html, 'بازگشت به جزئیات اشتراک') && str_contains($html, 'css/admin-workspace.css')
            && count($panelFixture->calls()) === $countBefore, 'Missing optional schema disables the actual route without DDL or provider requests.');
    } finally {
        $pdo->exec('RENAME TABLE fixture_saved_rename TO admin_manual_subscription_rename');
    }
    echo "CORE-043 actual admin workspace: auth, CSRF, confirmation, replay, projection and recovery passed.\n";
} catch (Throwable $failure) {
    if (is_file($root . '/server.log')) {
        fwrite(STDERR, file_get_contents($root . '/server.log'));
    }
    throw $failure;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $panelFixture->stop();
    if (is_dir($root)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
