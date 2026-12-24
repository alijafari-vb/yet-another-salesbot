<?php

declare(strict_types=1);

use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\Drivers\RebeccaException;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Subscriptions\SubscriptionIdentity;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function rebeccaCheck(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN');
if (!$dsn) {
    throw new RuntimeException('Set FAOXIMA_TEST_DSN to a disposable MySQL/MariaDB database.');
}
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',ONLY_FULL_GROUP_BY')");

$pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', SubscriptionIdentity::schema()));
$pdo->exec('CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10))');
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec('CREATE TEMPORARY TABLE marzban_panel (id INT AUTO_INCREMENT PRIMARY KEY, code_panel VARCHAR(64),
    name_panel VARCHAR(100), type VARCHAR(30), status VARCHAR(20), url_panel VARCHAR(255), api_key VARCHAR(100),
    version_panel VARCHAR(60))');
$pdo->exec("CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    Status VARCHAR(40), name_product VARCHAR(100), time_sell VARCHAR(200), price_product VARCHAR(20),
    discount_amount VARCHAR(20), discount_code VARCHAR(20), Service_location VARCHAR(100), inboundid VARCHAR(20),
    user_info TEXT, bottype VARCHAR(40)) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT, agent VARCHAR(5), maxbuyagent VARCHAR(20),
    User_Status VARCHAR(40), limitchangeloc INT) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO user VALUES ('20', 0, 'f', '0', 'Active', 0)");
$pdo->exec("CREATE TEMPORARY TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    value VARCHAR(1000), type VARCHAR(30), time VARCHAR(30), price DECIMAL(12,2), output TEXT, status VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40),
    username VARCHAR(100), description TEXT, status VARCHAR(25))");
$pdo->exec("CREATE TEMPORARY TABLE queued_renewal (id_invoice VARCHAR(200), status VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE Payment_report (id_user VARCHAR(40), payment_Status VARCHAR(30), id_invoice VARCHAR(200),
    id_order VARCHAR(100), id INT AUTO_INCREMENT PRIMARY KEY) DEFAULT COLLATE=utf8mb4_unicode_ci");

$dir = sys_get_temp_dir() . '/yasb-rebecca-contract-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$statePath = $dir . '/rebecca-state.json';
$log = $dir . '/http.log';
$expire = time() + 30 * 86400;
$account = static fn (string $name, int $id, int $admin, int $service, string $seller, array $extra = []): array =>
    array_replace([
        'username' => $name,
        'id' => $id,
        'admin_id' => $admin,
        'service_id' => $service,
        'note' => 'fixture:' . $name,
        'data_limit' => 1073741824,
        'used_traffic' => 12345,
        'expire' => $expire,
        'status' => 'active',
        'data_limit_reset_strategy' => 'no_reset',
        'subscription_url' => "/$seller/sub/token-$id",
    ], $extra);
$initial = [
    'alpha' => ['contract' => 'legacy', 'accounts' => [
        'legacy-user' => $account('legacy-user', 501, 51, 71, 'alpha'),
    ], 'creates' => 0, 'readUnavailable' => false, 'recordCalls' => true],
    'beta' => ['contract' => 'by-id', 'accounts' => [
        'new-user' => $account('new-user', 601, 52, 72, 'beta'),
        'taken' => $account('taken', 602, 52, 72, 'beta'),
    ], 'creates' => 0, 'readUnavailable' => false, 'recordCalls' => true],
    'gamma' => ['contract' => 'by-id', 'accounts' => [], 'creates' => 0, 'readUnavailable' => false],
    'global' => ['contract' => 'by-id', 'accounts' => [], 'creates' => 0, 'readUnavailable' => false],
];
file_put_contents($statePath, json_encode($initial, JSON_THROW_ON_ERROR));

$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/fixtures/checkout-rebecca.php'],
    [2 => ['file', $log, 'a']], $pipes, null,
    array_replace(getenv(), ['FAOXIMA_MARZBAN_FIXTURE_STATE' => $statePath]));
rebeccaCheck(is_resource($server), 'Could not start the Rebecca fixture');
try {
    $address = null;
    for ($i = 0; $i < 80; $i++) {
        if (preg_match('~(http://127\.0\.0\.1:[0-9]+)~', file_get_contents($log) ?: '', $match)) {
            $address = $match[1];
            break;
        }
        usleep(50000);
    }
    rebeccaCheck(is_string($address), 'Rebecca fixture did not start');

    $state = static fn (): array => json_decode(file_get_contents($statePath), true, 16, JSON_THROW_ON_ERROR);
    $saveState = static function (array $next) use ($statePath): void {
        file_put_contents($statePath, json_encode($next, JSON_THROW_ON_ERROR), LOCK_EX);
    };
    $setPanel = static function (string $seller, array $flags, bool $reset = false) use ($state, $saveState): void {
        $next = $state();
        if ($reset) {
            unset($next[$seller]['calls']);
        }
        $next[$seller] = array_replace($next[$seller], $flags);
        $saveState($next);
    };
    $addAccount = static function (string $seller, array $data) use ($state, $saveState): void {
        $next = $state();
        $next[$seller]['accounts'][$data['username']] = $data;
        $saveState($next);
    };
    $calls = static fn (string $seller): array => $state()[$seller]['calls'] ?? [];
    $hasCall = static function (string $seller, string $call) use ($calls): bool {
        return in_array($call, $calls($seller), true);
    };
    $config = static fn (string $seller, string $version = '0'): array => [
        'status' => true,
        'panel' => ['type' => 'rebecca', 'url_panel' => $address, 'api_key' => 'fixture-' . $seller, 'version_panel' => $version],
        'api_key' => 'fixture-' . $seller,
        'verify_tls' => false,
    ];
    $alpha = $config('alpha');
    $beta = $config('beta');
    $gamma = $config('gamma');
    $global = $config('global');

    $pdo->prepare('INSERT INTO marzban_panel (code_panel,name_panel,type,status,url_panel,api_key,version_panel)
        VALUES (?,?,?,?,?,?,?)')->execute(['alpha', 'alpha', 'rebecca', 'active', $address, 'fixture-alpha', '0']);
    $pdo->prepare('INSERT INTO marzban_panel (code_panel,name_panel,type,status,url_panel,api_key,version_panel)
        VALUES (?,?,?,?,?,?,?)')->execute(['beta', 'beta', 'rebecca', 'active', $address, 'fixture-beta', '0']);
    $pdo->prepare('INSERT INTO marzban_panel (code_panel,name_panel,type,status,url_panel,api_key,version_panel)
        VALUES (?,?,?,?,?,?,?)')->execute(['gamma', 'gamma', 'rebecca', 'active', $address, 'fixture-gamma', '0']);

    $oldPatchResponse = Rebecca::rebeccaApiRequest($beta, 'PATCH', '/api/user/new-user', ['username' => 'old-path'], true, true, 8, false);
    rebeccaCheck((int) ($oldPatchResponse['status'] ?? 0) === 405,
        'The new fixture keeps PATCH /api/user/{username} at 405 as documented');
    $setPanel('gamma', ['systemMode' => '404']);
    rebeccaCheck((Rebecca::rebeccaDetectContract($gamma)['contract'] ?? '') === Rebecca::CONTRACT_LEGACY,
        'A missing system endpoint without a new version_panel marker falls back to legacy');
    $setPanel('gamma', ['systemMode' => 'by-id']);
    $detectedLegacy = Rebecca::rebeccaDetectContract($alpha);
    $detectedNew = Rebecca::rebeccaDetectContract($beta);
    rebeccaCheck($detectedLegacy['status'] && $detectedLegacy['contract'] === Rebecca::CONTRACT_LEGACY
        && $detectedNew['status'] && $detectedNew['contract'] === Rebecca::CONTRACT_BY_ID,
        'System version detection must distinguish legacy and by-id contracts');
    rebeccaCheck((Rebecca::rebeccaDetectContract($gamma)['contract'] ?? '') === Rebecca::CONTRACT_BY_ID,
        'version_panel marker bypasses an unnecessary system probe');
    $explicit = $config('gamma', 'by-id');
    $explicit['panel']['url_panel'] = 'http://127.0.0.1:1';
    rebeccaCheck(Rebecca::rebeccaDetectContract($explicit)['contract'] === Rebecca::CONTRACT_BY_ID,
        'Explicit new version_panel is resolved without extra HTTP navigation');

    // Typed version/system and incomplete-success failures.
    $setPanel('beta', ['systemMode' => 'incompatible'], true);
    $incompatible = Rebecca::rebeccaGetUser($beta, 'new-user');
    rebeccaCheck($incompatible['status'] === false && $incompatible['code'] === Rebecca::ERR_INCOMPATIBLE_VERSION,
        'Unsupported API contract must produce incompatible_version');
    $setPanel('beta', ['systemMode' => 'incomplete']);
    $incompleteSystem = Rebecca::rebeccaGetUser($beta, 'new-user');
    rebeccaCheck($incompleteSystem['status'] === false && $incompleteSystem['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'A successful HTTP response with malformed system JSON must be a typed incomplete_response');
    $setPanel('beta', ['systemMode' => 'by-id']);

    // Legacy panel: username path, strict binding, no rename route.
    $setPanel('alpha', [], true);
    $legacyGet = Rebecca::rebeccaGetUser($alpha, 'legacy-user');
    rebeccaCheck($legacyGet['status'] && $legacyGet['contract'] === Rebecca::CONTRACT_LEGACY
        && $legacyGet['data']['username'] === 'legacy-user'
        && $hasCall('alpha', 'GET /api/user/{name}') && !$hasCall('alpha', 'GET /api/users/by-id/{id}'),
        'Legacy panel reads through GET /api/user/{username}');
    $legacyRename = Rebecca::rebeccaUpdateUser($alpha, 'legacy-user', ['username' => 'legacy-new']);
    rebeccaCheck($legacyRename['status'] === false && $legacyRename['code'] === Rebecca::ERR_INCOMPATIBLE_VERSION
        && ($state()['alpha']['renames'] ?? 0) === 0,
        'Legacy panel rename is rejected as incompatible without a mutation');
    $oldPatch = Rebecca::rebeccaUpdateUser($alpha, 'legacy-user', ['status' => 'disabled']);
    rebeccaCheck($oldPatch['status'] === true && ($state()['alpha']['accounts']['legacy-user']['status'] ?? '') === 'disabled',
        'Legacy panel still supports username-based PUT updates');
    Rebecca::rebeccaUpdateUser($alpha, 'legacy-user', ['status' => 'active']);

    // New panel: reads and mutations use the immutable numeric ID, not the old paths or extra list scans.
    $setPanel('beta', [], true);
    $newGet = Rebecca::rebeccaGetUser($beta, 'new-user');
    rebeccaCheck($newGet['status'] && $newGet['contract'] === Rebecca::CONTRACT_BY_ID
        && $newGet['data']['username'] === 'new-user'
        && $hasCall('beta', 'GET /api/users') && $hasCall('beta', 'GET /api/users/by-id/{id}')
        && !$hasCall('beta', 'GET /api/user/{name}'),
        'New panel reads by exact ID after username resolution');
    $setPanel('beta', [], true);
    $byId = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 52);
    rebeccaCheck($byId['status'] && $hasCall('beta', 'GET /api/users/by-id/{id}')
        && !$hasCall('beta', 'GET /api/users') && !$hasCall('beta', 'GET /api/user/{name}'),
        'Known-ID reads skip username listing and old routes');
    $wrongId = Rebecca::rebeccaGetUserById($beta, 602, 'new-user', 52);
    rebeccaCheck($wrongId['status'] === false && $wrongId['code'] === Rebecca::ERR_IDENTITY_MISMATCH,
        'A different numeric ID with another username is rejected as identity_mismatch');
    $wrongOwner = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 51);
    rebeccaCheck($wrongOwner['status'] === false && $wrongOwner['code'] === Rebecca::ERR_IDENTITY_MISMATCH,
        'A different owner admin_id is rejected as identity_mismatch');
    $wrongMutation = Rebecca::rebeccaChangeStatus($beta, 'new-user', false, 602, 52);
    $wrongReset = Rebecca::rebeccaResetUsage($beta, 'new-user', 602, 52);
    rebeccaCheck($wrongMutation['status'] === false && $wrongMutation['code'] === Rebecca::ERR_IDENTITY_MISMATCH
        && $wrongReset['status'] === false && $wrongReset['code'] === Rebecca::ERR_IDENTITY_MISMATCH
        && ($state()['beta']['accounts']['taken']['status'] ?? '') === 'active'
        && ($state()['beta']['accounts']['taken']['used_traffic'] ?? null) === 12345,
        'A caller-provided wrong ID cannot mutate another account during status or reset');
    $missing = Rebecca::rebeccaGetUser($beta, 'not-there');
    rebeccaCheck($missing['status'] === false && $missing['code'] === Rebecca::ERR_NOT_FOUND,
        'An absent username is a typed not_found');

    $setPanel('beta', ['byIdStatus' => 405]);
    $capability = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 52);
    rebeccaCheck($capability['status'] === false && $capability['code'] === Rebecca::ERR_CAPABILITY_MISSING,
        'A missing by-id route is capability_missing, never reported as a missing user');
    $setPanel('beta', ['byIdStatus' => 0]);
    $setPanel('beta', ['byIdReadMode' => 'truncated']);
    $truncated = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 52);
    rebeccaCheck($truncated['status'] === false && $truncated['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 with truncated user JSON is a typed incomplete_response');
    $setPanel('beta', ['byIdReadMode' => 'empty_object']);
    $emptyObject = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 52);
    rebeccaCheck($emptyObject['status'] === false && $emptyObject['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 with an empty object is incomplete_response');
    $setPanel('beta', ['byIdReadMode' => 'empty_body']);
    $emptyBody = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 52);
    rebeccaCheck($emptyBody['status'] === false && $emptyBody['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 with an empty body is incomplete_response');
    $setPanel('beta', ['byIdReadMode' => 'scalar']);
    $scalar = Rebecca::rebeccaGetUserById($beta, 601, 'new-user', 52);
    rebeccaCheck($scalar['status'] === false && $scalar['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 with a non-object body is incomplete_response');
    $setPanel('beta', ['byIdReadMode' => '']);

    $setPanel('beta', [], true);
    $usage = Rebecca::rebeccaGetUserUsage($beta, 'new-user', 601, 52);
    rebeccaCheck($usage['status'] && $usage['data']['used_traffic'] === 12345
        && $hasCall('beta', 'GET /api/users/by-id/{id}/usage') && !$hasCall('beta', 'GET /api/user/{name}/usage'),
        'Usage reads through by-id and verifies the response ID');
    $setPanel('beta', ['usageIncomplete' => true]);
    $usageIncomplete = Rebecca::rebeccaGetUserUsage($beta, 'new-user', 601, 52);
    rebeccaCheck($usageIncomplete['status'] === false && $usageIncomplete['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'Empty usage response is incomplete_response');
    $setPanel('beta', ['usageIncomplete' => false, 'usageMode' => 'wrong_id']);
    $usageWrong = Rebecca::rebeccaGetUserUsage($beta, 'new-user', 601, 52);
    rebeccaCheck($usageWrong['status'] === false && $usageWrong['code'] === Rebecca::ERR_IDENTITY_MISMATCH,
        'Usage response for another ID is identity_mismatch');
    $setPanel('beta', ['usageMode' => '']);
    $reset = Rebecca::rebeccaResetUsage($beta, 'new-user', 601, 52);
    rebeccaCheck($reset['status'] && ($state()['beta']['accounts']['new-user']['used_traffic'] ?? null) === 0
        && $hasCall('beta', 'POST /api/users/by-id/{id}/reset')
        && !$hasCall('beta', 'POST /api/user/{name}/reset'),
        'Reset uses by-id and changes only the matching account');
    $setPanel('beta', ['adminRole' => 'full_access']);
    $forbidden = Rebecca::rebeccaResetUsage($beta, 'new-user', 601, 52);
    rebeccaCheck($forbidden['status'] === false && $forbidden['code'] === Rebecca::ERR_INSUFFICIENT_ROLE,
        'An insufficient role is a typed insufficient_role');
    $setPanel('beta', ['adminRole' => 'reseller']);
    $disabled = Rebecca::rebeccaChangeStatus($beta, 'new-user', false, 601, 52);
    rebeccaCheck($disabled['status'] && ($state()['beta']['accounts']['new-user']['status'] ?? '') === 'disabled'
        && $hasCall('beta', 'PUT /api/users/by-id/{id}')
        && !$hasCall('beta', 'PUT /api/v2/users/{name}'),
        'Status changes use PUT by-id on new panels');
    $enabled = Rebecca::rebeccaChangeStatus($beta, 'new-user', true, 601, 52);
    rebeccaCheck($enabled['status'] && ($state()['beta']['accounts']['new-user']['status'] ?? '') === 'active',
        'Status restoration uses the same exact ID');
    $setPanel('beta', ['byIdUpdateMode' => 'empty_object']);
    $incompleteUpdate = Rebecca::rebeccaUpdateUser($beta, 'new-user', ['data_limit' => 2147483648], 601, 52);
    rebeccaCheck($incompleteUpdate['status'] === false && $incompleteUpdate['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 with an incomplete update body is incomplete_response');
    $setPanel('beta', ['byIdUpdateMode' => 'missing_username']);
    $partialUpdate = Rebecca::rebeccaUpdateUser($beta, 'new-user', ['data_limit' => 2147483648], 601, 52);
    rebeccaCheck($partialUpdate['status'] === false && $partialUpdate['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 update missing username is incomplete_response');
    $setPanel('beta', ['byIdUpdateMode' => '']);
    Rebecca::rebeccaUpdateUser($beta, 'new-user', ['data_limit' => 1073741824], 601, 52);

    $roles = Rebecca::rebeccaVerifyReseller($global, 51);
    rebeccaCheck($roles['status'] === false && $roles['code'] === Rebecca::ERR_INSUFFICIENT_ROLE,
        'A full_access key is rejected for the reseller checkout role');
    $globalGet = Rebecca::rebeccaGetUserById($global, 601, 'new-user', 51);
    rebeccaCheck($globalGet['status'] === false && $globalGet['code'] === Rebecca::ERR_INSUFFICIENT_ROLE,
        'Global keys cannot read reseller accounts');

    $duplicate = Rebecca::rebeccaCreateUser($beta, 'taken', 1073741824, $expire, 72, 'duplicate', 0, null, true);
    rebeccaCheck($duplicate['status'] === false && $duplicate['code'] === Rebecca::ERR_CONFLICT
        && ($duplicate['http_code'] ?? 0) === 409
        && ($state()['beta']['renames'] ?? 0) === 0,
        'Duplicate username creation is a typed conflict and never a rename: ' . json_encode($duplicate));
    $candidate = Rebecca::rebeccaCreateUser($beta, 'taken-variant', 1073741824, $expire, 72, 'new', 0, null, true);
    rebeccaCheck($candidate['status'] && ($candidate['data']['username'] ?? '') === 'taken-variant'
        && ($state()['beta']['renames'] ?? 0) === 0,
        'Alternative creation naming uses POST and does not rename an existing subscription');

    $setPanel('beta', ['createIncomplete' => true], true);
    $incompleteCreate = Rebecca::rebeccaCreateUser($beta, 'created-incomplete', 1073741824, $expire, 72, 'new', 0, null, true);
    rebeccaCheck($incompleteCreate['status'] === false && $incompleteCreate['code'] === Rebecca::ERR_INCOMPLETE_RESPONSE,
        'HTTP 200 with a truncated create response is incomplete_response');
    $setPanel('beta', ['createIncomplete' => false]);
    $createdCount = $state()['beta']['creates'];
    $duplicateAgain = Rebecca::rebeccaCreateUser($beta, 'created-incomplete', 1073741824, $expire, 72, 'new', 0, null, true);
    rebeccaCheck($duplicateAgain['status'] === false && $duplicateAgain['code'] === Rebecca::ERR_CONFLICT
        && $state()['beta']['creates'] === $createdCount,
        'A created account is not silently recreated or renamed after an incomplete reply');

    // Rename: real PATCH by ID, independent read-back, local identity/history update, repeat and conflict handling.
    $addInvoice = static function (string $invoice, string $username, string $panel, int $panelId, int $remoteExpire) use ($pdo): void {
        $info = json_encode([
            'username' => $username,
            'panel_user_id' => (string) $panelId,
            'expire' => $remoteExpire,
            'data_limit' => 1073741824,
            'used_traffic' => 12345,
            'status' => 'active',
        ], JSON_THROW_ON_ERROR);
        $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,time_sell,price_product,
            discount_amount,discount_code,Service_location,inboundid,user_info,bottype)
            VALUES (?,'20',?,'active','plan',?,1000,0,'',?,NULL,?,'user')")
            ->execute([$invoice, $username, (string) (time() - 100), $panel, $info]);
    };
    $addInvoice('rename-inv', 'new-user', 'beta', 601, $expire);
    $provider = new ManagePanel();
    $setPanel('beta', [], true);
    $renamed = SubscriptionIdentity::rename($pdo, $provider, 'rename-inv', '20', 'new-user', 'renamed-user');
    rebeccaCheck(($renamed['ok'] ?? false) === true && ($renamed['status'] ?? '') === 'renamed'
        && ($renamed['code'] ?? '') === 'renamed', 'Verified rename succeeds through PATCH by-id and local commit');
    $local = $pdo->query("SELECT username,user_info FROM invoice WHERE id_invoice='rename-inv'")->fetch(PDO::FETCH_ASSOC);
    $localInfo = json_decode($local['user_info'], true, 512, JSON_THROW_ON_ERROR);
    rebeccaCheck($local['username'] === 'renamed-user' && $localInfo['username'] === 'renamed-user'
        && $localInfo['panel_user_id'] === '601'
        && ($state()['beta']['accounts']['renamed-user']['id'] ?? null) === 601
        && !isset($state()['beta']['accounts']['new-user'])
        && ($state()['beta']['renames'] ?? 0) === 1,
        'Rename updates the provider, local invoice username and stable panel ID');
    $history = $pdo->query("SELECT LOWER(HEX(service_key)),account_name,provider_id FROM subscription_identity_history
        WHERE invoice_id='rename-inv' ORDER BY sequence_id")->fetchAll(PDO::FETCH_NUM);
    rebeccaCheck(count($history) === 2 && $history[0][1] === 'new-user' && $history[1][1] === 'renamed-user'
        && $history[0][0] === $history[1][0] && $history[0][2] === '601',
        'Rename preserves one service key and records both names');
    $renameCalls = array_values(array_filter($calls('beta'), static fn ($c) => str_starts_with($c, 'PATCH') || str_starts_with($c, 'GET /api/users/by-id') || str_starts_with($c, 'GET /api/user/')));
    rebeccaCheck(in_array('PATCH /api/users/by-id/{id}', $renameCalls, true)
        && count(array_filter($renameCalls, static fn ($c) => $c === 'GET /api/users/by-id/{id}')) === 2
        && !in_array('GET /api/user/{name}', $renameCalls, true)
        && !in_array('PUT /api/v2/users/{name}', $renameCalls, true),
        'Rename uses one PATCH by ID, one pre-read and one independent same-ID read-back');

    $repeat = SubscriptionIdentity::rename($pdo, $provider, 'rename-inv', '20', 'new-user', 'renamed-user');
    rebeccaCheck(($repeat['ok'] ?? false) === true && ($repeat['status'] ?? '') === 'already_renamed'
        && ($state()['beta']['renames'] ?? 0) === 1,
        'Repeating a completed rename is idempotent and sends no second PATCH');

    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,time_sell,price_product,
        discount_amount,discount_code,Service_location,inboundid,user_info,bottype)
        VALUES ('legacy-inv','20','legacy-user','active','plan',?,1000,0,'','alpha',NULL,?,'user')")
        ->execute([(string) (time() - 100), json_encode(['username' => 'legacy-user', 'panel_user_id' => '501'], JSON_THROW_ON_ERROR)]);
    $legacyService = SubscriptionIdentity::rename($pdo, $provider, 'legacy-inv', '20', 'legacy-user', 'legacy-new');
    rebeccaCheck(($legacyService['ok'] ?? true) === false && ($legacyService['code'] ?? '') === Rebecca::ERR_INCOMPATIBLE_VERSION
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='legacy-inv'")->fetchColumn() === 'legacy-user',
        'The rename service returns incompatible_version for a legacy panel without local changes');
    $mixed = Rebecca::rebeccaUpdateUser($beta, 'renamed-user', ['username' => 'mixed-user', 'status' => 'disabled'], 601, 52);
    rebeccaCheck($mixed['status'] === false && $mixed['code'] === Rebecca::ERR_INVALID_REQUEST
        && ($state()['beta']['accounts']['renamed-user']['status'] ?? '') === 'active',
        'A mixed rename/status payload is rejected without mutation');
    $conflictRename = Rebecca::rebeccaRenameUser($beta, 'renamed-user', 'taken', 601, 52);
    rebeccaCheck($conflictRename['status'] === false && $conflictRename['code'] === Rebecca::ERR_CONFLICT
        && ($state()['beta']['renames'] ?? 0) === 1
        && isset($state()['beta']['accounts']['renamed-user']),
        'Renaming onto an existing username is a typed conflict with no effect');

    // Lost PATCH reply, then verified read-back: reconcile once without a second PATCH.
    $addAccount('beta', $account('lost-old', 604, 52, 72, 'beta'));
    $addInvoice('lost-inv', 'lost-old', 'beta', 604, $expire);
    $setPanel('beta', ['loseRenameReply' => true], true);
    $lost = SubscriptionIdentity::rename($pdo, $provider, 'lost-inv', '20', 'lost-old', 'lost-new');
    rebeccaCheck(($lost['ok'] ?? false) === true && !empty($lost['response_lost'])
        && ($state()['beta']['renames'] ?? 0) === 2
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='lost-inv'")->fetchColumn() === 'lost-new'
        && count(array_filter($calls('beta'), static fn ($c) => $c === 'PATCH /api/users/by-id/{id}')) === 1,
        'A lost rename reply is reconciled by the same-ID read-back without a second PATCH');
    $setPanel('beta', ['loseRenameReply' => false]);

    // Lost reply plus failed read-back: no local guess; existing reconciliation resolves it later.
    $addAccount('beta', $account('review-old', 605, 52, 72, 'beta'));
    $addInvoice('review-inv', 'review-old', 'beta', 605, $expire);
    $setPanel('beta', ['loseRenameReply' => true, 'loseRenameReadFail' => true], true);
    $review = SubscriptionIdentity::rename($pdo, $provider, 'review-inv', '20', 'review-old', 'review-new');
    rebeccaCheck(($review['ok'] ?? true) === false && ($review['status'] ?? '') === 'review_required'
        && ($review['code'] ?? '') === Rebecca::ERR_RECONCILIATION_REQUIRED
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='review-inv'")->fetchColumn() === 'review-old'
        && isset($state()['beta']['accounts']['review-new'])
        && count(array_filter($calls('beta'), static fn ($c) => $c === 'PATCH /api/users/by-id/{id}')) === 1,
        'Ambiguous rename leaves the local identity untouched and sends no second mutation');
    $setPanel('beta', ['loseRenameReply' => false, 'loseRenameReadFail' => false]);
    $reconcileKey = SubscriptionIdentity::reconcileName($pdo, $provider, 'review-inv', '20', 'review-old', 'review-new');
    rebeccaCheck(is_string($reconcileKey) && strlen($reconcileKey) === 32
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='review-inv'")->fetchColumn() === 'review-new',
        'The existing reconcileName path verifies and commits the observed rename on a new panel');

    // A 2xx malformed rename response is typed incomplete_response and never causes a second PATCH.
    $addAccount('beta', $account('inc-old', 606, 52, 72, 'beta'));
    $addInvoice('inc-inv', 'inc-old', 'beta', 606, $expire);
    $setPanel('beta', ['renameIncompleteMode' => 'applied'], true);
    $incompleteRename = SubscriptionIdentity::rename($pdo, $provider, 'inc-inv', '20', 'inc-old', 'inc-new');
    rebeccaCheck(($incompleteRename['ok'] ?? true) === false
        && ($incompleteRename['code'] ?? '') === Rebecca::ERR_INCOMPLETE_RESPONSE
        && ($incompleteRename['status'] ?? '') === 'review_required'
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='inc-inv'")->fetchColumn() === 'inc-old'
        && count(array_filter($calls('beta'), static fn ($c) => $c === 'PATCH /api/users/by-id/{id}')) === 1,
        'A malformed 2xx rename reply leaves local state unchanged and requires review');
    $setPanel('beta', ['renameIncompleteMode' => '']);
    $repeatAmbiguous = SubscriptionIdentity::rename($pdo, $provider, 'inc-inv', '20', 'inc-old', 'inc-new');
    rebeccaCheck(($repeatAmbiguous['ok'] ?? true) === false
        && count(array_filter($calls('beta'), static fn ($c) => $c === 'PATCH /api/users/by-id/{id}')) === 1,
        'Repeating an unresolved ambiguous rename does not send another PATCH');

    $addAccount('beta', $account('no-old', 607, 52, 72, 'beta'));
    $addInvoice('no-inv', 'no-old', 'beta', 607, $expire);
    $setPanel('beta', ['renameIncompleteMode' => 'not_applied'], true);
    $noEffect = SubscriptionIdentity::rename($pdo, $provider, 'no-inv', '20', 'no-old', 'no-new');
    rebeccaCheck(($noEffect['ok'] ?? true) === false && ($noEffect['code'] ?? '') === Rebecca::ERR_INCOMPLETE_RESPONSE
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='no-inv'")->fetchColumn() === 'no-old'
        && ($state()['beta']['renames'] ?? 0) === 4,
        'A malformed 2xx reply without provider effect is incomplete_response and does not change local state');
    $setPanel('beta', ['renameIncompleteMode' => '']);
    $retry = SubscriptionIdentity::rename($pdo, $provider, 'no-inv', '20', 'no-old', 'no-new');
    rebeccaCheck(($retry['ok'] ?? false) === true && ($retry['code'] ?? '') === 'renamed'
        && $pdo->query("SELECT username FROM invoice WHERE id_invoice='no-inv'")->fetchColumn() === 'no-new',
        'A confirmed no-effect rename can be retried once with a verified PATCH');

    // Guard tampering on read-back: refuse to trust a rename that altered protected fields.
    $addAccount('beta', $account('guard-old', 608, 52, 72, 'beta'));
    $setPanel('beta', ['renameWrongGuard' => 'used_traffic'], true);
    $guard = Rebecca::rebeccaRenameUser($beta, 'guard-old', 'guard-new', 608, 52);
    rebeccaCheck($guard['status'] === false && $guard['code'] === Rebecca::ERR_IDENTITY_MISMATCH
        && isset($state()['beta']['accounts']['guard-new'])
        && ($state()['beta']['renames'] ?? 0) === 6,
        'Rename read-back rejects changed usage, expiry, note or ownership fields');
    $setPanel('beta', ['renameWrongGuard' => '']);

    // Delete by ID and unknown ID handling.
    $setPanel('beta', [], true);
    $delete = Rebecca::rebeccaRemoveUser($beta, 'created-incomplete', null, 52);
    rebeccaCheck($delete['status'] && $hasCall('beta', 'GET /api/users')
        && $hasCall('beta', 'DELETE /api/users/by-id/{id}')
        && !$hasCall('beta', 'DELETE /api/user/{name}'),
        'Delete resolves the ID and calls DELETE by-id');
    $missingDelete = Rebecca::rebeccaRemoveUser($beta, 'created-incomplete', null, 52);
    rebeccaCheck($missingDelete['status'] === false && $missingDelete['code'] === Rebecca::ERR_NOT_FOUND,
        'Deleting a missing user reports typed not_found');

    // Checkout delivery/connection layer maps typed failures without breaking the RuntimeException contract.
    $delivery = new \Faoxima\Orders\Checkout\RebeccaCheckoutDelivery($pdo, ['alpha' => [21, 51], 'beta' => [22, 52]]);
    $setPanel('beta', ['adminRole' => 'full_access']);
    try {
        $delivery->checkConnection(22, '420001', ['panelCode' => 'beta', 'rebeccaAdminId' => 52, 'serviceId' => 72], null);
        throw new RuntimeException('Expected the full_access role to be rejected');
    } catch (RebeccaException $failure) {
        rebeccaCheck($failure->errorCode === Rebecca::ERR_INSUFFICIENT_ROLE,
            'Checkout role gate rejects full_access: ' . $failure->errorCode . ' ' . $failure->getMessage());
    }
    $setPanel('beta', ['adminRole' => 'reseller']);
    $delivery->checkConnection(22, '420001', ['panelCode' => 'beta', 'rebeccaAdminId' => 52, 'serviceId' => 72], null);
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (glob($dir . '/*') ?: [] as $path) {
        @unlink($path);
    }
    @rmdir($dir);
}

echo "Rebecca contract: version detection, typed errors, by-id reads/mutations, verified rename, lost replies and checkout gate passed.\n";
