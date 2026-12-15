<?php

declare(strict_types=1);

const REL048_FOREIGN_USER = '46000105';

function rel048Bot(): string
{
    // Match the format accepted by Auth without possessing any Telegram credential.
    return '900000001:' . rtrim(strtr(base64_encode(random_bytes(26)), '+/', '-_'), '=');
}

function rel048Config(string $bot): string
{
    if (PHP_SAPI === 'cli' && ($GLOBALS['argv'][1] ?? null) === '--resume-prior') {
        require_once __DIR__ . '/../v1-staging-rehearsal.php';
        require_once __DIR__ . '/rel-049-prior-revision-evidence.php';
        [$work] = rel046Boundary();
        try {
            rel049VerifyPriorDirectory($work);
        } catch (Throwable) {
            rel046Check(false, 'rollback_prior_runtime_identity');
        }
    }
    return "<?php\n"
        . '$pdo ??= rel046Db();' . "\n"
        . '$connect = rel046Mysqli();' . "\n"
        . '$adminnumber = "46000102";' . "\n"
        . '$domainhosts = "127.0.0.1";' . "\n"
        . '$APIKEY = ' . var_export($bot, true) . ";\n";
}

function rel048Flip(string $value): string
{
    $value[0] = $value[0] === 'a' ? 'b' : 'a';
    return $value;
}

function rel048InitData(string $bot, string $user, int $time): string
{
    $fields = ['auth_date' => (string) $time, 'query_id' => bin2hex(random_bytes(12)),
        'user' => json_encode(['id' => (int) $user, 'first_name' => 'Fixture buyer'], JSON_THROW_ON_ERROR)];
    $signed = "auth_date={$fields['auth_date']}\nquery_id={$fields['query_id']}\nuser={$fields['user']}";
    $fields['hash'] = hash_hmac('sha256', $signed, hash_hmac('sha256', $bot, 'WebAppData', true));
    return http_build_query($fields, encoding_type: PHP_QUERY_RFC3986);
}

function rel048Issue(Rel046Http $http, PDO $pdo, string $bot, string $user): string
{
    [$status, $body] = $http->request('/api/verify.php', ['initData' => rel048InitData($bot, $user, time())], true);
    $data = json_decode($body, true);
    $token = $data['token'] ?? null;
    rel046Check($status === 200 && ($data['status'] ?? null) === true && is_string($token)
        && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 'auth_issue_' . $status);
    $lookup = $pdo->prepare('SELECT user_id,expires_at,HEX(token_hash) AS token_digest FROM miniapp_session WHERE token_hash=UNHEX(?)');
    $hash = hash('sha256', $token);
    $lookup->execute([$hash]);
    $session = $lookup->fetch();
    rel046Check(is_array($session) && $session['user_id'] === $user && (int) $session['expires_at'] > time()
        && strtolower($session['token_digest']) === $hash && $hash !== $token, 'auth_durable_session');
    return $token;
}

function rel048MiniAppSessions(Rel046Http $http, PDO $pdo, string $bot): array
{
    $valid = rel048InitData($bot, REL046_BUYER, time());
    $tampered = substr($valid, 0, -1) . rel048Flip(substr($valid, -1));
    $before = $pdo->query('SELECT COUNT(*) FROM miniapp_session')->fetchColumn();
    foreach ([
        [$tampered, 'User verification failed'],
        [rel048InitData($bot, REL046_BUYER, time() - 3700), 'Telegram init data has expired or has an invalid date'],
        [rel048InitData(rel048Bot(), REL046_BUYER, time()), 'User verification failed'],
    ] as [$input, $message]) {
        [$status, $body] = $http->request('/api/verify.php', ['initData' => $input], true);
        $data = json_decode($body, true);
        rel046Check($status === 403 && ($data['status'] ?? null) === false && ($data['msg'] ?? null) === $message
            && array_key_exists('token', $data) && $data['token'] === null, 'auth_init_data_denial');
    }
    rel046Check($pdo->query('SELECT COUNT(*) FROM miniapp_session')->fetchColumn() === $before, 'auth_rejected_session_written');
    $bearer = rel048Issue($http, $pdo, $bot, REL046_BUYER);
    $foreign = rel048Issue($http, $pdo, $bot, REL048_FOREIGN_USER);
    $expired = rel048Issue($http, $pdo, $bot, REL046_BUYER);
    $expire = $pdo->prepare('UPDATE miniapp_session SET expires_at=? WHERE token_hash=UNHEX(?) AND user_id=?');
    $expire->execute([time() - 1, hash('sha256', $expired), REL046_BUYER]);
    rel046Check($expire->rowCount() === 1 && count(array_unique([$bearer, $foreign, $expired])) === 3, 'auth_expired_fixture');
    return [$bearer, $foreign, $expired];
}

function rel048Effects(PDO $pdo, string $work): array
{
    return [rel046SnapshotDigest($pdo, false), hash_file('sha256', "$work/provider.json")];
}

function rel048Login(Rel046Http $client, string $role, string $password): string
{
    $login = '/panel/login.php';
    $csrf = $client->token($login);
    $old = $client->sessionCookie();
    [$status, , $location] = $client->request($login,
        ['login' => '1', 'username' => 'workflow-' . $role, 'password' => $password, '_csrf' => $csrf]);
    rel046Check($status === 303 && $location === 'index.php' && $old !== '' && $old !== $client->sessionCookie(),
        'auth_admin_login_' . $status);
    return $old;
}

function rel048AdminSession(string $origin, string $key, PDO $pdo, string $work, array $passwords, string $sale,
    string $people, array $draft): Rel046Http
{
    $login = '/panel/login.php';
    $anonymous = new Rel046Http($origin, $key);
    $marker = rel048Effects($pdo, $work);
    rel046Check($anonymous->request($sale)[0] === 303 && $anonymous->request($sale, $draft)[0] === 303, 'auth_anonymous_admin');
    $csrf = $anonymous->token($login);
    $loginFields = ['login' => '1', 'username' => 'workflow-admin'];
    rel046Check($anonymous->request($login, $loginFields + ['password' => $passwords['admin']])[0] === 403,
        'auth_login_csrf');
    [$status, $body] = $anonymous->request($login, $loginFields + ['password' => bin2hex(random_bytes(24)), '_csrf' => $csrf]);
    rel046Check($status === 200 && str_contains($body, 'نام کاربری یا رمز عبور درست نیست.')
        && $anonymous->request($sale, $draft)[0] === 303, 'auth_wrong_password');

    $support = new Rel046Http($origin, $key);
    rel048Login($support, 'support', $passwords['support']);
    rel046Check($support->request($sale)[0] === 403 && $support->request($people)[0] === 403
        && $support->request($sale, $draft)[0] === 403, 'auth_wrong_admin_role');

    $admin = new Rel046Http($origin, $key);
    $previous = rel048Login($admin, 'admin', $passwords['admin']);
    rel046Check($anonymous->request($sale, $draft, cookie: $previous)[0] === 303
        && $admin->request($sale, $draft + ['_csrf' => 'invalid'])[0] === 403, 'auth_stale_session_or_invalid_csrf');
    $csrf = $admin->token($sale);
    $foreignCsrf = $anonymous->token($login);
    rel046Check($admin->request($sale, $draft + ['_csrf' => $foreignCsrf])[0] === 403,
        'auth_cross_session_csrf');
    rel046Check($admin->request($sale, $draft + ['_csrf' => $csrf], origin: 'https://other.invalid')[0] === 403
        && rel048Effects($pdo, $work) === $marker, 'auth_cross_origin_or_effects');
    return $admin;
}

function rel048Logout(Rel046Http $http, PDO $pdo, string $work, string $paymentPath, array $payment): void
{
    $before = rel048Effects($pdo, $work);
    $csrf = $http->token($paymentPath);
    $old = $http->sessionCookie();
    [$status, , $location] = $http->request('/panel/logout.php', ['_csrf' => $csrf]);
    rel046Check($status === 303 && $location === 'login.php'
        && $http->request($paymentPath, $payment + ['_csrf' => $csrf], cookie: $old)[0] === 303
        && rel048Effects($pdo, $work) === $before, 'auth_logged_out');
}

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

try {
    require_once __DIR__ . '/../v1-staging-rehearsal.php';
    rehearsalRequire($argc === 1 && getenv('FAOXIMA_TEST_DSN') === rehearsalDsn(V1_AUTH_ANCHOR), 'auth_fixture_anchor');
    $root = dirname(__DIR__, 2);
    $env = rehearsalEnv(sys_get_temp_dir());
    $head = rehearsalProcess(['/usr/bin/git', 'rev-parse', 'HEAD'], $root, $env, 10);
    $env += ['FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'), 'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
        'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD')];
    $observationId = bin2hex(random_bytes(16));
    $run = rehearsalProcess([PHP_BINARY, "$root/scripts/v1-staging-rehearsal.php", '--execute', '--authenticated-only',
        '--schema=' . V1_AUTH_ANCHOR, '--candidate=' . trim($head['stdout']), '--observation-id=' . $observationId], $root, $env, 110);
    echo $run['stdout'];
    $report = json_decode($run['stdout'], true, 20);
    rehearsalRequire($run['exit'] === 1 && ($report['status'] ?? null) === 'incomplete'
        && ($report['profile'] ?? null) === 'authenticated_only'
        && ($report['checks']['installed_workflow']['state'] ?? null) === 'passed'
        && ($report['authentication']['no_denied_effects'] ?? null) === true
        && ($report['authentication']['admin_session'] ?? null) === 'rotated_and_revoked'
        && $report['cleanup'] === ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2],
        'authenticated_installed_fixture');
    require_once "$root/src/bootstrap.php";
    $observed = \Faoxima\Core\Release\ReleaseReadiness::inspect([], [], [])->withStagingRehearsal($run['stdout'])
        ->toArray(true)['operator_checklist']['supplied_staging_rehearsal']['rehearsal_observation'] ?? null;
    rehearsalRequire(($observed['id'] ?? null) === $observationId && $observed['artifact_sha256'] === null
        && $observed['auth_receipt_sha256'] === null && $observed['chronology'] === 'ordered'
        && array_keys($observed['events']) === ['started', 'authenticated_verified', 'cleanup_started', 'cleanup_finished', 'finished'],
        'authenticated_observation_verified');
    exit(0);
} catch (Throwable $failure) {
    $code = $failure instanceof RehearsalStop ? $failure->getMessage() : 'authenticated_fixture_error';
    echo json_encode(['status' => 'failed', 'code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
