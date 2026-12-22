<?php

declare(strict_types=1);

$file = getenv('FAOXIMA_MARZBAN_FIXTURE_STATE');
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$respond = static function (int $status, array $data): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
};
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if ($method === 'GET' && preg_match('~\A/(alpha|beta|gamma)/sub/([a-z0-9-]+)\z~', $path, $parts)) {
    $fixture = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    $links = array_column($fixture[$parts[1]]['accounts'], 'subscription_url');
    if (!empty($fixture[$parts[1]]['oldStillActive'])) $respond(200, []);
    $respond($auth === '' && in_array($path, $links, true) ? 200 : 410, []);
}
if (!preg_match('/\ABearer fixture-(alpha|beta|gamma|global)\z/', $auth, $identity)) {
    $respond(401, ['detail' => 'Invalid API key']);
}
$seller = $identity[1];
$adminId = ['alpha' => 51, 'beta' => 52, 'gamma' => 53, 'global' => 51][$seller];
if ($path === '/api/admin' && $method === 'GET') {
    $respond(200, ['id' => $adminId, 'role' => $seller === 'global' ? 'full_access' : 'reseller', 'status' => 'active']);
}
if ($seller === 'global') {
    $respond(403, []);
}

$state = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
if ($method === 'POST' && preg_match('~\A/api/user/([a-z0-9-]+)/revoke_sub\z~', $path, $match)) {
    $name = $match[1];
    if (!isset($state[$seller]['accounts'][$name])) $respond(404, []);
    $state[$seller]['rotations'] = ($state[$seller]['rotations'] ?? 0) + 1;
    $state[$seller]['accounts'][$name]['subscription_url'] = "/$seller/sub/" . bin2hex(random_bytes(16));
    $state[$seller]['readUnavailable'] = $state[$seller]['loseRotation'] ?? false;
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    $respond($state[$seller]['readUnavailable'] ? 503 : 200, []);
}
if ($path === '/api/v2/users' && $method === 'POST') {
    $service = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    $name = $service['username'];
    if ($service['service_id'] !== $adminId + 20 || $service['data_limit_reset_strategy'] !== 'no_reset') {
        $respond(403, ['detail' => 'Unexpected service or quota policy']);
    }
    $state[$seller]['creates']++;
    foreach ($state as $panel) {
        if (isset($panel['accounts'][$name])) {
            file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
            $respond(409, ['detail' => 'User username already exists']);
        }
    }
    $state[$seller]['accounts'][$name] = $service + ['used_traffic' => 2147483648, 'id' => 1000 * $adminId + $state[$seller]['creates'], 'admin_id' => $adminId, 'subscription_url' => "/$seller/sub/$name"];
    $loseReply = isset($state[$seller]['loseCreateFor'])
        ? $state[$seller]['loseCreateFor'] === $name : $seller === 'alpha';
    $state[$seller]['readUnavailable'] = $loseReply;
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    if ($loseReply) {
        for ($count = 0; $count < 80 && !file_exists($file . '.release'); $count++) {
            usleep(25000);
        }
        $respond(503, ['detail' => 'Fixture response lost after provisioning']);
    }
    $respond(200, $state[$seller]['accounts'][$name]);
}
if ($method === 'GET' && $path === '/api/users') {
    $name = $_GET['username'] ?? null;
    $account = is_string($name) ? ($state[$seller]['accounts'][$name] ?? null) : null;
    $respond(200, ['users' => $account === null ? [] : [$account]]);
}
if ($method === 'PUT' && preg_match('~\A/api/v2/users/([a-z0-9-]{1,100})\z~', $path, $userRoute)) {
    $account = $state[$seller]['accounts'][$userRoute[1]] ?? null;
    if ($account === null) {
        $respond(404, ['detail' => 'User not found']);
    }
    $change = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    if (array_keys($change) !== ['expire'] || !is_int($change['expire']) || $change['expire'] <= $account['expire']) {
        $respond(409, ['detail' => 'Unexpected renewal']);
    }
    $account['expire'] = $change['expire'];
    $state[$seller]['accounts'][$userRoute[1]] = $account;
    $state[$seller]['renewals'] = ($state[$seller]['renewals'] ?? 0) + 1;
    $loseReply = ($state[$seller]["loseRenewalReply"] ?? false) || ($state[$seller]["loseRenewalFor"] ?? null) === $userRoute[1];
    $state[$seller]['readUnavailable'] = $loseReply;
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    $respond($loseReply ? 503 : 200, $loseReply ? ['detail' => 'Fixture response lost after renewal'] : $account);
}
if ($method === 'GET' && preg_match('~\A/api/user/([a-z0-9-]{1,100})\z~', $path, $userRoute)) {
    if ($state[$seller]['readUnavailable']) {
        $state[$seller]['readUnavailable'] = false;
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
        $respond(503, ['detail' => 'Fixture read-back temporarily unavailable']);
    }
    $account = $state[$seller]['accounts'][$userRoute[1]] ?? null;
    if (($state[$seller]['wrongReadOwner'] ?? false) && $account !== null) {
        $account['admin_id'] = $seller === 'alpha' ? 52 : 51;
    }
    $respond($account === null ? 404 : 200, $account ?? ['detail' => 'User not found']);
}
$respond(404, ['detail' => 'not found']);
