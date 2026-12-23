<?php

declare(strict_types=1);

// Run against an empty, disposable database and a writable archive of the candidate.
function checkTicket(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = realpath($argv[1] ?? '');
checkTicket($app !== false && is_file($app . '/config.php') && !is_dir($app . '/.git'), 'Use a disposable source archive');
$fixture = dirname($app);
$host = getenv('YASB_PREFLIGHT_DB_HOST') === 'localhost' ? 'localhost' : '127.0.0.1';
$database = getenv('YASB_TICKET_FIXTURE_DB');
$username = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$password = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
checkTicket(is_string($database) && preg_match('/\Ayasb_ticket_[a-z0-9_]+\z/', $database) === 1,
    'Use a newly created ticket fixture database');
$pdo = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $username, $password);
checkTicket($pdo->query('SHOW TABLES')->fetchColumn() === false, 'The fixture database must be empty');
$botKey = '123:' . bin2hex(random_bytes(24));
$webhookSecret = hash('sha256', $botKey . '_faoxima_webhook_secret');
$staffPassword = bin2hex(random_bytes(20));
$vars = ['dbname' => $database, 'usernamedb' => $username, 'passworddb' => $password, 'dbhost' => $host,
    'APIKEY' => $botKey, 'adminnumber' => '9100', 'domainhosts' => 'fixture.invalid', 'usernamebot' => 'FixtureTicketBot'];
$config = file_get_contents("$app/config.php");
foreach ($vars as $name => $value) {
    $config = preg_replace_callback('/^(\$' . $name . '\s*=\s*)\'\';/m',
        static fn (array $match): string => $match[1] . var_export($value, true) . ';', $config, 1, $changes);
    checkTicket($changes === 1, 'Expected empty configuration for ' . $name);
}
file_put_contents("$app/config.php", $config);

function startTicketServer(array $args, string $cwd, string $log): array
{
    $process = proc_open([PHP_BINARY, ...$args, '-S', '127.0.0.1:0'], [2 => ['file', $log, 'a']], $pipes, $cwd);
    checkTicket(is_resource($process), 'Could not start ticket fixture server');
    for ($check = 0; $check < 80; $check++) {
        if (preg_match('~http://127\.0\.0\.1:\d+~', file_get_contents($log) ?: '', $address)) {
            return [$process, $address[0]];
        }
        usleep(25000);
    }
    proc_terminate($process);
    proc_close($process);
    throw new RuntimeException('Ticket fixture server did not start');
}

$relay = $server = $replica = null;
try {
    mkdir("$fixture/telegram", 0700);
    file_put_contents("$fixture/telegram/index.php", <<<'PHP'
    <?php
    $method = strtolower($_GET['method'] ?? '');
    file_put_contents(__DIR__ . '/calls.jsonl', json_encode([$method, $_POST], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'result' => ['message_id' => 999, 'id' => 123, 'username' => 'FixtureTicketBot']]);
    PHP);
    [$relay, $telegram] = startTicketServer([], "$fixture/telegram", "$fixture/telegram.log");
    putenv("YASB_TICKET_RELAY=$telegram");
    file_put_contents("$fixture/gateway.php", <<<'PHP'
    <?php
    $_SERVER['HTTPS'] = 'on';
    function faoxima_apply_curl_proxy(CurlHandle $handle, string $service): void {
        $url = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        if ($service === 'telegram' && preg_match('~\Ahttps://api\.telegram\.org/bot[^/]+/([A-Za-z]+)\z~', $url, $parts)) {
            curl_setopt($handle, CURLOPT_URL, getenv('YASB_TICKET_RELAY') . '/?method=' . $parts[1]);
        }
    }
    PHP);
    $install = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$fixture/gateway.php", 'table.php'],
        [1 => ['file', "$fixture/install.log", 'a'], 2 => ['file', "$fixture/install.log", 'a']], $pipes, $app);
    checkTicket(is_resource($install) && proc_close($install) === 0, 'Ticket fixture installation failed');
    $pdo->exec("UPDATE setting SET miniapp_ticket_mode = '0', Channel_Report = ''");
    $pdo->exec("UPDATE departman SET idsupport = '9101' WHERE id = 1");
    $staff = $pdo->prepare("INSERT INTO admin (id_admin, rule, username, password, password_hash) VALUES (?, ?, ?, '', ?)");
    $staff->execute(['9101', 'support', 'ticket-support', password_hash($staffPassword, PASSWORD_DEFAULT)]);
    $staff->execute(['9102', 'seller', 'ticket-seller', password_hash($staffPassword, PASSWORD_DEFAULT)]);
    $pdo->prepare("INSERT INTO admin (id_admin, rule, username, password, password_hash) VALUES
        ('9100','administrator','ticket-owner','',?) ON DUPLICATE KEY UPDATE
        rule='administrator',username='ticket-owner',password='',password_hash=VALUES(password_hash)")
        ->execute([password_hash($staffPassword, PASSWORD_DEFAULT)]);

    $offer = ['offers' => ['fixture' => ['target' => 'fixture', 'finalPrice' => 1]]];
    putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode([
        'alpha' => ['sellerId' => 21, 'botToken' => '101:fixture'] + $offer,
        'beta' => ['sellerId' => 22, 'botToken' => '202:fixture'] + $offer,
    ], JSON_THROW_ON_ERROR));
    [$server, $base] = startTicketServer(['-d', "auto_prepend_file=$fixture/gateway.php", '-d', 'display_errors=0'],
        $app, "$fixture/http.log");
    $request = static function (string $path, int $status, ?string $body = null, array $headers = [], ?CurlHandle $client = null, ?string $origin = null) use ($base): string {
        $client ??= curl_init();
        curl_setopt_array($client, [CURLOPT_URL => ($origin ?? $base) . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers]);
        if ($body === null) {
            curl_setopt($client, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($client, CURLOPT_POST, true);
            curl_setopt($client, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($client);
        $actual = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        $error = $actual >= 400 && is_string($response) ? (json_decode($response, true)['msg'] ?? '') : '';
        checkTicket($actual === $status && is_string($response), "Expected $status from $path, got $actual $error " . curl_error($client));
        return $response;
    };
    $json = static function (string $path, int $status, array $body, array $headers = []) use ($request): array {
        $response = $request($path, $status, json_encode($body, JSON_THROW_ON_ERROR), ['Content-Type: application/json', ...$headers]);
        return json_decode($response, true, 16, JSON_THROW_ON_ERROR);
    };
    $verify = static function (int $id) use ($json, $botKey): string {
        $fields = ['auth_date' => time(), 'user' => json_encode(['id' => $id, 'first_name' => 'Fixture'], JSON_THROW_ON_ERROR)];
        $key = hash_hmac('sha256', $botKey, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $key);
        $result = $json('/api/verify.php', 200, ['initData' => http_build_query($fields, '', '&', PHP_QUERY_RFC3986)]);
        checkTicket(is_string($result['token'] ?? null), 'Mini App verification did not issue a session');
        return 'Authorization: Bearer ' . $result['token'];
    };
    $customer = $verify(420001);
    $other = $verify(420002);
    $created = $json('/api/miniapp.php', 200, ['actions' => 'ticket_create', 'department_id' => 1,
        'subject' => 'Fixture support request', 'text' => 'Initial ticket message'], [$customer]);
    $tracking = $created['obj']['tracking'] ?? '';
    checkTicket(is_string($tracking) && preg_match('/\A[0-9a-f]{8}\z/', $tracking) === 1, 'The Mini App did not create a ticket');
    $thread = "/api/miniapp.php?actions=ticket_thread&t=$tracking";
    $request($thread, 404, null, [$other]);

    $tokenFromForm = static function (string $html): string {
        checkTicket(preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $token) === 1, 'Panel form has no CSRF token');
        return $token[1];
    };
    $form = ['Content-Type: application/x-www-form-urlencoded'];
    $login = static function (string $account) use ($request, $tokenFromForm, $staffPassword, $form): CurlHandle {
        $client = curl_init();
        curl_setopt($client, CURLOPT_COOKIEFILE, '');
        $path = '/panel/login.php?next=tickets.php';
        $token = $tokenFromForm($request($path, 200, null, [], $client));
        $request($path, 303, http_build_query(['_csrf' => $token, 'login' => '1', 'username' => $account, 'password' => $staffPassword]), $form, $client);
        return $client;
    };
    $support = $login('ticket-support');
    $seller = $login('ticket-seller');
    $panel = "/panel/tickets.php?t=$tracking";
    $panelPage = $request($panel, 200, null, [], $support);
    checkTicket(str_contains($panelPage, 'Initial ticket message'), 'Support must see the initial Mini App message');
    $action = static fn (string $verb, string $text = ''): string => http_build_query([
        '_csrf' => $tokenFromForm($panelPage), '_action' => $verb, 't' => $tracking, 'text' => $text,
    ]);
    $request($panel, 303, $action('reply', 'Anonymous reply'), $form);
    $request($panel, 403, null, [], $seller);
    $request($panel, 403, $action('delete'), $form, $seller);
    $sellerHome = $request('/panel/index.php', 200, null, [], $seller);
    checkTicket(!str_contains($sellerHome, 'تیکت‌های منتظر پاسخ') && !str_contains($sellerHome, $tracking),
        'A shared installation does not expose legacy ticket queues or identifiers on the unassigned seller dashboard');
    checkTicket(preg_match('/data-search-csrf="([^"]+)"/', $sellerHome, $searchToken) === 1, 'Search token is missing');
    $sellerSearch = json_decode($request('/panel/index.php?ajax=search', 200,
        http_build_query(['_csrf' => $searchToken[1], 'q' => 'Fixture support request']), $form, $seller),
        true, 16, JSON_THROW_ON_ERROR);
    checkTicket(!in_array('tickets', array_column($sellerSearch['groups'], 'type'), true),
        'Global search follows the legacy inbox permission');
    $request($panel, 302, $action('reply', 'Support reply from panel'), $form, $support);
    $ownerThread = $request($thread, 200, null, [$customer]);
    checkTicket(str_contains($ownerThread, 'Support reply from panel'), 'Panel reply must be visible to the ticket owner');
    $request($thread, 404, null, [$other]);

    $sequence = 801;
    $makeUpdate = static function (int $id, string $text, bool $isCallback) use (&$sequence): array {
        $sequence++;
        $from = ['id' => $id, 'is_bot' => false, 'first_name' => 'Fixture', 'language_code' => 'fa'];
        $message = ['message_id' => 999, 'chat' => ['id' => $id, 'type' => 'private'], 'date' => time()];
        return $isCallback
            ? ['update_id' => $sequence, 'callback_query' => ['id' => (string) $sequence, 'from' => $from,
                'message' => $message + ['text' => 'Fixture bot'], 'chat_instance' => 'fixture', 'data' => $text]]
            : ['update_id' => $sequence, 'message' => $message + ['from' => $from, 'text' => $text]];
    };
    $postUpdate = static function (array $update, string $secret, int $status = 200) use ($request): void {
        $request('/index.php', $status, json_encode($update, JSON_THROW_ON_ERROR),
            ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: ' . $secret]);
    };
    $postUpdate($makeUpdate(420001, "ticketreply_$tracking", true), 'wrong-secret', 403);
    $postUpdate($makeUpdate(420001, 'acceptrule', true), $webhookSecret);
    $postUpdate($makeUpdate(420002, 'acceptrule', true), $webhookSecret);
    $postUpdate($makeUpdate(420002, "ticketreply_$tracking", true), $webhookSecret);
    $postUpdate($makeUpdate(420001, "ticketreply_$tracking", true), $webhookSecret);
    $postUpdate($makeUpdate(420001, 'tk_media_no', true), $webhookSecret);
    $reply = $makeUpdate(420001, 'Reply received through bot webhook', false);
    $postUpdate($reply, $webhookSecret);
    $postUpdate($reply, $webhookSecret);
    $ownerThread = $request($thread, 200, null, [$customer]);
    checkTicket(str_contains($ownerThread, 'Reply received through bot webhook'), 'The webhook reply must reach the same Mini App thread');
    $request($thread, 404, null, [$other]);
    $request($panel, 302, $action('close'), $form, $support);
    $request($panel, 302, $action('close'), $form, $support);
    $closed = json_decode($request($thread, 200, null, [$customer]), true, 16, JSON_THROW_ON_ERROR);
    checkTicket(($closed['obj']['open'] ?? null) === false, 'The same thread must close in the Mini App');
    $request($panel, 302, $action('reopen'), $form, $support);
    $request($panel, 302, $action('reopen'), $form, $support);
    $reopened = json_decode($request($thread, 200, null, [$customer]), true, 16, JSON_THROW_ON_ERROR);
    checkTicket(($reopened['obj']['open'] ?? null) === true, 'The same thread must reopen in the Mini App');

    $messages = $pdo->prepare('SELECT iduser, result, text FROM support_message WHERE Tracking = ? ORDER BY id');
    $messages->execute([$tracking]);
    $rows = $messages->fetchAll(PDO::FETCH_ASSOC);
    checkTicket(array_column($rows, 'iduser') === ['420001', '420001', '420001']
        && array_column($rows, 'result') === ['user', 'admin', 'user']
        && $rows[2]['text'] === 'Reply received through bot webhook', 'The thread must contain only one message for each permitted action');
    $notices = [];
    foreach (file("$fixture/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $call) {
        [$method, $data] = json_decode($call, true, 16, JSON_THROW_ON_ERROR);
        if ($method === 'sendmessage' && ($data['chat_id'] ?? null) === '420001') {
            $notices[] = $data['text'] ?? '';
        }
    }
    $noticeCount = static fn (string $text): int =>
        count(array_filter($notices, static fn (string $notice): bool => str_contains($notice, $text)));
    checkTicket($noticeCount('Support reply from panel') === 1
        && $noticeCount('توسط پشتیبانی بسته شد') === 1 && $noticeCount('دوباره باز شد') === 1,
        'Each panel change must send one notice to the ticket owner');
    echo "Ticket flow passed: Mini App creation, staff-only reply, signed bot webhook, duplicate update, customer isolation and close/reopen.\n";

    [$replica, $secondOrigin] = startTicketServer(['-d', "auto_prepend_file=$fixture/gateway.php", '-d', 'display_errors=0'],
        $app, "$fixture/http-replica.log");
    $secondSupport = $login('ticket-support');
    $ownerPanel = $login('ticket-owner');
    $operatorPath = '/panel/operators.php';
    $ownerToken = $tokenFromForm($request($operatorPath, 200, null, [], $ownerPanel));
    $supportToken = $tokenFromForm($request($operatorPath, 200, null, [], $support));
    $disable = static fn (string $csrf, string $id): string =>
        http_build_query(['_csrf' => $csrf, 'action' => 'disable', 'id' => $id]);
    $request($operatorPath, 422, $disable($supportToken, '9102'), $form, $support);

    $searchPath = '/panel/index.php?ajax=search';
    $searches = [];
    foreach ([[$support, $base], [$secondSupport, $secondOrigin]] as [$client, $origin]) {
        $retained = $request($panel, 200, null, [], $client, $origin);
        checkTicket(str_contains($retained, 'Initial ticket message'), 'Authorized colleague could not open the retained link');
        $home = $request('/panel/index.php', 200, null, [], $client, $origin);
        checkTicket(preg_match('/data-search-csrf="([^"]+)"/', $home, $match) === 1, 'Search token is missing');
        $query = http_build_query(['_csrf' => $match[1], 'q' => 'Initial ticket message']);
        $search = json_decode($request($searchPath, 200, $query, $form, $client, $origin), true, 16, JSON_THROW_ON_ERROR);
        checkTicket(in_array('tickets', array_column($search['groups'], 'type'), true)
            && str_contains(json_encode($search, JSON_THROW_ON_ERROR), $tracking), 'Authorized search did not return this ticket');
        $searches[] = [$client, $origin, $query];
    }

    $request($operatorPath, 303, $disable($ownerToken, '9101'), $form, $ownerPanel);
    $oldPage = $request($panel, 303, null, [], $secondSupport, $secondOrigin);
    checkTicket(!str_contains($oldPage, 'Initial ticket message'), 'Retained link disclosed the ticket to a revoked session');
    foreach ($searches as [$client, $origin, $query]) {
        $denied = json_decode($request($searchPath, 401, $query, $form, $client, $origin), true, 16, JSON_THROW_ON_ERROR);
        checkTicket($denied === ['ok' => false, 'error' => 'auth'], 'Revoked session disclosed search data');
    }
    $request($panel, 303, null, [], $support, $base);
    $request('/panel/index.php', 200, null, [], $seller, $secondOrigin);
    $request($panel, 200, null, [], $ownerPanel, $secondOrigin);
    echo "Panel revocation passed: owner action, retained link and search rejected on two HTTP workers, other sessions preserved.\n";
} finally {
    foreach ([$server, $replica, $relay] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
}
