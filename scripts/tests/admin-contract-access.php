<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelConfirmation;
use Faoxima\Admin\Web\Support\PanelSensitive;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkAccess(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function expectStatus(int $actual, int $expected, string $path, string $body = ''): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("Expected $expected from $path, got $actual: " . substr($body, 0, 240));
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty disposable database');
$db = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
checkAccess($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty test database');
$modes = array_values(array_filter(explode(',', (string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn())));
if (!in_array('ONLY_FULL_GROUP_BY', $modes, true)) $modes[] = 'ONLY_FULL_GROUP_BY';
$sqlMode = implode(',', $modes);
$db->prepare('SET SESSION sql_mode = ?')->execute([$sqlMode]);
checkAccess(str_contains((string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'ONLY_FULL_GROUP_BY'),
    'ONLY_FULL_GROUP_BY was not enabled for the admin access test');
putenv('FAOXIMA_TEST_SQL_MODE=' . $sqlMode);
$db->exec('CREATE TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, username VARCHAR(70), rule VARCHAR(40),
    password_hash VARCHAR(255), password VARCHAR(255), iplogin VARCHAR(200)) ENGINE=InnoDB');
$db->exec('CREATE TABLE admin_login_attempt (client_key CHAR(64) COLLATE utf8mb4_bin NOT NULL,
    window_started INT UNSIGNED NOT NULL, attempts SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (client_key, window_started)) ENGINE=InnoDB');
$db->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(500) PRIMARY KEY, value TEXT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE PaySetting (NamePay VARCHAR(150) PRIMARY KEY, ValuePay TEXT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE setting (Channel_Report VARCHAR(40), bot_status VARCHAR(40), miniapp_ticket_mode VARCHAR(20),
    receipt_topic_reporting VARCHAR(20)) ENGINE=InnoDB');
$db->exec("INSERT INTO setting VALUES ('', 'botstatuson', '0', '0')");
$db->exec('CREATE TABLE marzban_panel (id INT AUTO_INCREMENT PRIMARY KEY, position INT NOT NULL DEFAULT 0,
    code_panel VARCHAR(64), name_panel VARCHAR(191), status VARCHAR(32), type VARCHAR(32), api_key VARCHAR(255)) ENGINE=InnoDB');
$db->exec("INSERT INTO marzban_panel (code_panel,name_panel,status,type,api_key)
    VALUES ('fixture','FixturePanel','active','rebecca','fixture-panel-secret-do-not-leak')");
$db->exec('CREATE TABLE panel_health (panel_code VARCHAR(191) PRIMARY KEY, checked_at INT UNSIGNED NOT NULL,
    successful_at INT UNSIGNED NULL, reachable TINYINT UNSIGNED NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE queued_renewal (id INT AUTO_INCREMENT PRIMARY KEY, code_panel VARCHAR(64), status VARCHAR(32)) ENGINE=InnoDB');
$db->exec('CREATE TABLE invoice (id_invoice VARCHAR(64) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(64),
    time_sell VARCHAR(40), Status VARCHAR(40), Service_location VARCHAR(128), name_product VARCHAR(191)) ENGINE=InnoDB');
$db->exec('CREATE TABLE support_message (id INT AUTO_INCREMENT PRIMARY KEY, iduser VARCHAR(40), status VARCHAR(20),
    result VARCHAR(20), text TEXT, Tracking VARCHAR(32)) ENGINE=InnoDB');
$db->exec('CREATE TABLE cron_task_state (id INT AUTO_INCREMENT PRIMARY KEY, job_key VARCHAR(80), worker INT DEFAULT 0,
    workers INT DEFAULT 1, task_key VARCHAR(191), state VARCHAR(20), outcome VARCHAR(20), lease_expires INT DEFAULT 0,
    next_attempt_at INT DEFAULT 0, updated_at DATETIME) ENGINE=InnoDB');
$db->exec('CREATE TABLE cron_backup_delivery (id INT AUTO_INCREMENT PRIMARY KEY, occurrence DATETIME, state VARCHAR(20),
    attempts INT DEFAULT 0, updated_at DATETIME) ENGINE=InnoDB');
$db->exec('CREATE TABLE Payment_report (id INT PRIMARY KEY, id_order VARCHAR(80), id_user VARCHAR(40), id_invoice VARCHAR(40),
    time VARCHAR(30), at_updated VARCHAR(60), Payment_Method VARCHAR(40), payment_Status VARCHAR(40), price VARCHAR(30)) ENGINE=InnoDB');
$db->exec('CREATE TABLE checkout_card_receipt (id INT AUTO_INCREMENT PRIMARY KEY, invoice_id BINARY(16), tenant_id BIGINT UNSIGNED,
    receipt_id BINARY(16), photo_hash BINARY(32), state VARCHAR(20), submitted_at INT UNSIGNED) ENGINE=InnoDB');
foreach ([
    SellerBot::schema(), SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(), PanelSensitive::schema(),
] as $sql) {
    $db->exec($sql);
}

$password = 'owner-sensitive-pass-' . bin2hex(random_bytes(8));
$hash = password_hash($password, PASSWORD_DEFAULT);
$insert = $db->prepare('INSERT INTO admin (id_admin,username,rule,password_hash,password,iplogin) VALUES (?,?,?,?,?,NULL)');
foreach ([
    ['9100', 'sensitive-owner', 'administrator'],
    ['9101', 'support-reviewer', 'support'],
    ['9102', 'seller-reviewer', 'Seller'],
    ['9103', 'customer-reviewer', 'f'],
] as [$id, $user, $rule]) {
    $insert->execute([$id, $user, $rule, $hash, '']);
}

$sellerToken = '124:' . bin2hex(random_bytes(24));
$secondToken = '126:' . bin2hex(random_bytes(24));
$offer = ['standard' => ['target' => 'standard', 'label' => 'اشتراک', 'finalPrice' => 89000]];
$config = json_encode([
    'seller' => ['sellerId' => 22, 'registrationOwner' => 420001, 'botToken' => $sellerToken,
        'webhookSecret' => hash('sha256', 'seller-secret'), 'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => $offer],
    'second' => ['sellerId' => 23, 'registrationOwner' => 420001, 'botToken' => $secondToken,
        'webhookSecret' => hash('sha256', 'second-secret'), 'brand' => ['name' => 'فروشگاه دوم', 'mark' => 'د', 'accent' => '#155e75'],
        'offers' => $offer],
], JSON_THROW_ON_ERROR);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $config);
$channels = CheckoutChannels::parse($config);
foreach (['seller', 'second'] as $name) {
    $command = SellerBotRegistry::issue($db, $name, $channels[$name], 'fixture');
    checkAccess(SellerBotRegistry::confirm($db, $name, $channels[$name], 420001, substr($command, -32)), "Could not activate $name bot");
    checkAccess(SellerBotRegistry::active($db, $name, $channels[$name]), "$name bot is not active");
}

$lab = sys_get_temp_dir() . '/yasb-admin-access-' . bin2hex(random_bytes(6));
mkdir($lab, 0700);
$sessionDir = $lab . '/sessions';
mkdir($sessionDir, 0700);
$botLog = $lab . '/bot-api.log';
file_put_contents($botLog, '');
$serverLog = $lab . '/server.log';
$env = array_merge($_ENV, $_SERVER, [
    'FAOXIMA_TEST_DSN' => $dsn,
    'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    'FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => $config,
    'YASB_ADMIN_BOT_LOG' => $botLog,
    'FAOXIMA_TEST_SQL_MODE' => $sqlMode,
]);
$cleanEnv = [];
foreach ($env as $key => $value) {
    if (!is_string($key) || !is_scalar($value)) continue;
    if (in_array(strtolower($key), ['http_proxy', 'https_proxy', 'all_proxy'], true)) continue;
    $cleanEnv[$key] = (string) $value;
}
$cleanEnv['no_proxy'] = '127.0.0.1,localhost';
$cleanEnv['NO_PROXY'] = '127.0.0.1,localhost';
$botLogServer = $lab . '/bot-api-server.log';
$botServer = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0',
    __DIR__ . '/fixtures/admin-contract-bot-api.php'],
    [1 => ['file', $botLogServer, 'a'], 2 => ['file', $botLogServer, 'a']], $botPipes, dirname(__DIR__, 2), $cleanEnv);
checkAccess(is_resource($botServer), 'Could not start fake Telegram API');
$botApi = null;
for ($i = 0; $i < 80; $i++) {
    if (preg_match('~http://127\.0\.0\.1:[0-9]+~', file_get_contents($botLogServer) ?: '', $match)) {
        $botApi = $match[0];
        break;
    }
    usleep(50000);
}
checkAccess(is_string($botApi), 'Fake Telegram API did not start');
$cleanEnv['YASB_ADMIN_BOT_API'] = $botApi;
$server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessionDir, '-d', 'display_errors=0',
    '-S', '127.0.0.1:0', __DIR__ . '/fixtures/admin-contract-router.php'],
    [1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']], $pipes, dirname(__DIR__, 2), $cleanEnv);
checkAccess(is_resource($server), 'Could not start admin HTTP fixture');
$base = null;
for ($i = 0; $i < 80; $i++) {
    if (preg_match('~http://127\.0\.0\.1:[0-9]+~', file_get_contents($serverLog) ?: '', $match)) {
        $base = $match[0];
        break;
    }
    usleep(50000);
}
checkAccess(is_string($base), 'Admin HTTP fixture did not start');

$request = static function (CurlHandle $client, string $method, string $path, ?array $form = null, array $headers = []) use ($base): array {
    curl_setopt_array($client, [
        CURLOPT_URL => $base . $path,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($method === 'POST') {
        curl_setopt($client, CURLOPT_POST, true);
        curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($form ?? []));
    } else {
        curl_setopt($client, CURLOPT_HTTPGET, true);
    }
    $body = curl_exec($client);
    $status = (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE);
    $location = (string) curl_getinfo($client, CURLINFO_REDIRECT_URL);
    return [$status, is_string($body) ? $body : '', $client, $location];
};
$client = static function () use ($lab): CurlHandle {
    $handle = curl_init();
    $jar = tempnam($lab, 'cookies-');
    curl_setopt($handle, CURLOPT_COOKIEJAR, $jar);
    curl_setopt($handle, CURLOPT_COOKIEFILE, $jar);
    return $handle;
};
$csrf = static function (string $html): string {
    if (!preg_match('/name="_csrf"\s+value="([a-f0-9]{64})"/', $html, $match)) {
        throw new RuntimeException('CSRF token missing from page');
    }
    return $match[1];
};
$originHeader = static function () use ($base): array {
    return ['Origin: ' . $base, 'Content-Type: application/x-www-form-urlencoded'];
};
$login = static function (string $username) use ($client, $request, $csrf, $originHeader, $password): array {
    $handle = $client();
    [$status, $html] = $request($handle, 'GET', '/panel/login.php?next=index.php');
    expectStatus($status, 200, '/panel/login.php', $html);
    [$status, $html] = $request($handle, 'POST', '/panel/login.php?next=index.php', [
        '_csrf' => $csrf($html), 'login' => '1', 'username' => $username, 'password' => $password,
    ], $originHeader());
    return [$handle, $status, $html];
};

try {
    // Role checks: support, seller and customer never reach sensitive pages or bot settings.
    [$support] = $login('support-reviewer');
    [$seller] = $login('seller-reviewer');
    [$customer, $customerLoginStatus, $customerLoginBody] = $login('customer-reviewer');
    checkAccess($customerLoginStatus === 200 && str_contains($customerLoginBody, 'نام کاربری یا رمز عبور درست نیست'),
        'Customer role was allowed to sign in to the admin panel');

    foreach ([
        ['/panel/providers.php', 'FixturePanel'],
        ['/panel/finance.php?section=payments', 'تنظیمات پرداخت'],
        ['/panel/service_health.php', 'سلامت موقعیت‌ها'],
        ['/panel/readiness.php', 'آمادگی فروش'],
        ['/panel/payment.php', 'تراکنش‌ها'],
    ] as [$path, $secretText]) {
        foreach ([[$support, 'support'], [$seller, 'seller']] as [$roleClient, $role]) {
            [$status, $body] = $request($roleClient, 'GET', $path);
            expectStatus($status, 403, $role . ' ' . $path, $body);
            checkAccess(!str_contains($body, $secretText) && !str_contains($body, 'fixture-panel-secret-do-not-leak'),
                "$role received sensitive page data from $path");
        }
        [$status, $body] = $request($support, 'GET', '/panel/shopsettings.php');
        expectStatus($status, 403, 'support shopsettings', $body);
    }
    checkAccess(!PanelAccess::allows(['id_admin' => '9103', 'rule' => 'f'], 'providers.php')
        && PanelAccess::allows(['id_admin' => '9100', 'rule' => 'administrator'], 'providers.php'),
        'Panel role matrix does not restrict the main administration view to administrator');

    // Ordinary administrator session cannot read sensitive pages without re-authentication.
    [$owner, $ownerStatus, $ownerLocation] = $login('sensitive-owner');
    expectStatus($ownerStatus, 303, 'owner login', $ownerLocation);
    [$secondOwner] = $login('sensitive-owner');
    foreach ([
        '/panel/providers.php', '/panel/finance.php?section=payments', '/panel/service_health.php',
        '/panel/readiness.php', '/panel/payment.php', '/panel/maintenance.php',
    ] as $path) {
        [$status, $body] = $request($owner, 'GET', $path);
        expectStatus($status, 403, $path, $body);
        checkAccess(str_contains($body, 'احراز دوباره'), 'Sensitive page did not require re-authentication: ' . $path);
        checkAccess(!str_contains($body, 'fixture-panel-secret-do-not-leak') && !str_contains($body, 'FixturePanel'),
            'Ordinary session leaked sensitive page data: ' . $path);
    }
    [$status, $body] = $request($owner, 'POST', '/panel/shopsettings.php', [
        '_csrf' => 'invalid', 'reauth_action' => 'suspend_bot', 'reauth_channel' => 'seller', 'reauth_proof' => str_repeat('a', 48),
    ], $originHeader());
    expectStatus($status, 403, 'suspend without sensitive proof', $body);

    // Sensitive session is independent per administrator session, expires on its own and rejects non-admins.
    $grantAdmin = ['id_admin' => '9100', 'username' => 'sensitive-owner', 'rule' => 'administrator',
        'password_hash' => $hash, 'iplogin' => null];
    $session = [];
    PanelSensitive::grant($session, $grantAdmin, 1000);
    checkAccess(PanelSensitive::valid($session, $grantAdmin, 1000)
        && !PanelSensitive::valid($session, $grantAdmin, 1000 + PanelSensitive::SESSION_TTL)
        && !PanelSensitive::valid($session, array_replace($grantAdmin, ['password_hash' => 'rotated']), 1000)
        && !PanelSensitive::valid($session, array_replace($grantAdmin, ['rule' => 'support']), 1000),
        'Sensitive session did not enforce expiry, identity binding and administrator role');

    // Wrong password does not grant access.
    [$status, $html] = $request($owner, 'GET', '/panel/sensitive.php?next=providers.php');
    expectStatus($status, 200, 'sensitive form', $html);
    $token = $csrf($html);
    [$status, $html] = $request($owner, 'POST', '/panel/sensitive.php', [
        '_csrf' => $token, 'next' => 'providers.php', 'password' => 'wrong-password',
    ], $originHeader());
    expectStatus($status, 422, 'wrong password', $html);
    [$status, $body] = $request($owner, 'GET', '/panel/providers.php');
    expectStatus($status, 403, 'providers after wrong password', $body);

    // Correct password creates an independent sensitive session and unlocks contract/gateway/health views.
    [$status, $html, , $location] = $request($owner, 'POST', '/panel/sensitive.php', [
        '_csrf' => $token, 'next' => 'providers.php', 'password' => $password,
    ], $originHeader());
    expectStatus($status, 303, 'correct reauth', $html);
    checkAccess(str_contains($location, 'providers.php'), 'Re-authentication did not redirect to the requested page: ' . $location);
    [$status, $body] = $request($owner, 'GET', '/panel/providers.php');
    expectStatus($status, 200, 'providers with sensitive session', $body);
    checkAccess(!str_contains($body, 'fixture-panel-secret-do-not-leak'), 'Provider secret leaked in page body');
    foreach (['/panel/finance.php?section=payments', '/panel/service_health.php', '/panel/payment.php', '/panel/maintenance.php'] as $path) {
        [$status, $body] = $request($owner, 'GET', $path);
        expectStatus($status, 200, $path, $body);
    }
    [$status, $body] = $request($secondOwner, 'GET', '/panel/providers.php');
    expectStatus($status, 403, 'second session providers', $body);

    // Prepare a one-time proof from a real re-authentication POST.
    $issueProof = static function (string $action, string $channel) use ($owner, $request, $csrf, $originHeader, $password): array {
        [$status, $html] = $request($owner, 'GET', '/panel/sensitive.php?action=' . $action . '&channel=' . $channel . '&next=shopsettings.php');
        expectStatus($status, 200, 'proof form', $html);
        [$status, $html] = $request($owner, 'POST', '/panel/sensitive.php', [
            '_csrf' => $csrf($html), 'next' => 'shopsettings.php', 'action' => $action,
            'channel' => $channel, 'password' => $password,
        ], $originHeader());
        expectStatus($status, 200, 'proof confirm page', $html);
        if (!preg_match('/name="reauth_proof"\s+value="([a-f0-9]{48})"/', $html, $proof)) {
            throw new RuntimeException('Re-authentication proof missing');
        }
        return [$proof[1], $csrf($html)];
    };
    $postChange = static function (CurlHandle $handle, string $action, string $channel, string $proof, string $token = 'invalid')
        use ($request, $originHeader): array {
        [$status, $body] = $request($handle, 'POST', '/panel/shopsettings.php', [
            '_csrf' => $token, 'reauth_action' => $action, 'reauth_channel' => $channel, 'reauth_proof' => $proof,
        ], $originHeader());
        return [$status, $body];
    };
    // Obtain current shopsettings CSRF in the owner session.
    [$status, $settingsHtml] = $request($owner, 'GET', '/panel/shopsettings.php');
    expectStatus($status, 200, 'shopsettings', $settingsHtml);
    checkAccess(str_contains($settingsHtml, 'sensitive.php?action=suspend_bot') && str_contains($settingsHtml, 'channel=seller'),
        'Active seller bot does not expose the re-authenticated suspend path');
    $settingsToken = $csrf($settingsHtml);

    // A proof is bound to one administrator session and one target channel.
    [$proof, $confirmToken] = $issueProof('suspend_bot', 'seller');
    [$status, $body] = $postChange($secondOwner, 'suspend_bot', 'seller', $proof, $settingsToken);
    expectStatus($status, 403, 'proof in another session', $body);
    [$status, $body] = $postChange($owner, 'suspend_bot', 'second', $proof, $settingsToken);
    expectStatus($status, 403, 'proof on another channel', $body);
    checkAccess(SellerBotRegistry::active($db, 'seller', $channels['seller'])
        && SellerBotRegistry::active($db, 'second', $channels['second']), 'Cross-session or cross-channel proof changed state');

    // Cancelled proof cannot be used.
    [$cancelledProof] = $issueProof('suspend_bot', 'seller');
    [$status, $html] = $request($owner, 'POST', '/panel/sensitive.php', [
        '_csrf' => $confirmToken, 'cancel_action' => 'suspend_bot', 'cancel_channel' => 'seller', 'cancel_proof' => $cancelledProof,
    ], $originHeader());
    expectStatus($status, 303, 'cancel proof', $html);
    [$status, $body] = $postChange($owner, 'suspend_bot', 'seller', $cancelledProof, $settingsToken);
    expectStatus($status, 403, 'cancelled proof', $body);
    checkAccess(SellerBotRegistry::active($db, 'seller', $channels['seller']), 'Cancelled proof changed bot state');

    // Expired proof cannot be used.
    [$expiredProof] = $issueProof('suspend_bot', 'seller');
    $db->prepare('UPDATE admin_sensitive_proof SET expires_at = 1 WHERE token_hash = ?')
        ->execute([hash('sha256', $expiredProof)]);
    [$status, $body] = $postChange($owner, 'suspend_bot', 'seller', $expiredProof, $settingsToken);
    expectStatus($status, 403, 'expired proof', $body);
    checkAccess(SellerBotRegistry::active($db, 'seller', $channels['seller']), 'Expired proof changed bot state');

    // Valid suspend changes state once; replay is rejected and webhook processing stops.
    [$proof, $confirmToken] = $issueProof('suspend_bot', 'seller');
    [$status, $html] = $postChange($owner, 'suspend_bot', 'seller', $proof, $settingsToken);
    expectStatus($status, 303, 'suspend bot', $html);
    checkAccess(SellerBotRegistry::status($db, 'seller', $channels['seller']) === 'suspended'
        && !SellerBotRegistry::active($db, 'seller', $channels['seller'])
        && SellerBotRegistry::active($db, 'second', $channels['second']),
        'Suspend did not stop only the selected connection');
    $suspendedAt = $db->query("SELECT suspended_at FROM seller_bot_registry WHERE channel='seller'")->fetchColumn();
    checkAccess(is_string($suspendedAt) && $suspendedAt !== '', 'Suspended timestamp was not persisted');
    [$status, $suspendedHtml] = $request($owner, 'GET', '/panel/shopsettings.php');
    expectStatus($status, 200, 'shopsettings suspended', $suspendedHtml);
    checkAccess(str_contains($suspendedHtml, 'sensitive.php?action=restore_bot') && str_contains($suspendedHtml, 'اتصال ربات معلق است'),
        'Suspended seller bot does not expose the re-authenticated restore path');
    [$status, $body] = $postChange($owner, 'suspend_bot', 'seller', $proof, $settingsToken);
    expectStatus($status, 403, 'suspend proof replay', $body);
    checkAccess(SellerBotRegistry::status($db, 'seller', $channels['seller']) === 'suspended',
        'Replay changed suspended state');

    // Send the real JSON webhook through the API route with the configured secret.
    $webhook = static function (int $updateId) use ($base, $sellerToken, $channels, $botLog): array {
        $handle = curl_init();
        $payload = json_encode([
            'update_id' => $updateId,
            'message' => ['message_id' => $updateId, 'chat' => ['id' => 420001, 'type' => 'private'],
                'from' => ['id' => 420001, 'is_bot' => false], 'text' => '/start'],
        ], JSON_THROW_ON_ERROR);
        curl_setopt_array($handle, [
            CURLOPT_URL => $base . '/api/seller-bot.php?channel=seller',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json',
                'X-Telegram-Bot-Api-Secret-Token: ' . $channels['seller']['webhookSecret']],
        ]);
        $body = (string) curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return [$status, $body, is_file($botLog) ? trim((string) file_get_contents($botLog)) : ''];
    };
    $before = is_file($botLog) ? trim((string) file_get_contents($botLog)) : '';
    [$status, $body, $after] = $webhook(7001);
    expectStatus($status, 200, 'suspended webhook', $body);
    checkAccess($after === $before && $after === '', 'Suspended seller bot still called Telegram API: ' . $after);

    // Restore requires a fresh proof and resumes webhook processing.
    [$restoreProof] = $issueProof('restore_bot', 'seller');
    [$status, $html] = $postChange($owner, 'restore_bot', 'seller', $restoreProof, $settingsToken);
    expectStatus($status, 303, 'restore bot', $html);
    checkAccess(SellerBotRegistry::status($db, 'seller', $channels['seller']) === 'active',
        'Restore did not reactivate the connection');
    [$status, $body] = $postChange($owner, 'restore_bot', 'seller', $restoreProof, $settingsToken);
    expectStatus($status, 403, 'restore proof replay', $body);
    [$status, $body, $after] = $webhook(7002);
    expectStatus($status, 200, 'restored webhook', $body);
    checkAccess(str_contains($after, 'sendMessage'), 'Restored seller bot did not process the webhook: ' . $after);

    // Sensitive pages require the independent short-lived session again after switching to a fresh login.
    [$freshOwner] = $login('sensitive-owner');
    [$status, $body] = $request($freshOwner, 'GET', '/panel/providers.php');
    expectStatus($status, 403, 'fresh login providers', $body);

    // Class-level role guard rejects non-administrator writes even when invoked outside the routing layer.
    $supportRow = $db->query("SELECT * FROM admin WHERE id_admin='9101'")->fetch(PDO::FETCH_ASSOC);
    try {
        PanelConfirmation::requireCurrent($db, $supportRow);
        throw new RuntimeException('Support role passed the administrator confirmation guard');
    } catch (InvalidArgumentException) {
    }

    echo "Admin contract access passed: role isolation, independent re-authentication, one-time proof, suspend and restore webhook effects.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "ADMIN SERVER LOG:\n" . @file_get_contents($serverLog) . "\n");
    throw $error;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_resource($botServer)) {
        proc_terminate($botServer);
        proc_close($botServer);
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lab, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($lab);
}
