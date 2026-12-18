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
if (!preg_match('/\ABearer fixture-(alpha|beta|global)\z/', $auth, $identity)) {
    $respond(401, ['detail' => 'Invalid API key']);
}
$seller = $identity[1];
$adminId = ['alpha' => 51, 'beta' => 52, 'global' => 51][$seller];
if ($path === '/api/admin' && $method === 'GET') {
    $respond(200, ['id' => $adminId, 'role' => $seller === 'global' ? 'full_access' : 'reseller', 'status' => 'active']);
}
if ($seller === 'global') {
    $respond(403, []);
}

$state = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
if ($path === '/api/v2/users' && $method === 'POST') {
    $service = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    $name = $service['username'];
    if ($service['service_id'] !== ($seller === 'alpha' ? 71 : 72) || $service['data_limit_reset_strategy'] !== 'no_reset') {
        $respond(403, ['detail' => 'Unexpected service or quota policy']);
    }
    $state[$seller]['creates']++;
    if (isset($state['alpha']['accounts'][$name]) || isset($state['beta']['accounts'][$name])) {
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
        $respond(409, ['detail' => 'User username already exists']);
    }
    $state[$seller]['accounts'][$name] = $service + ['admin_id' => $adminId, 'subscription_url' => "/$seller/sub/$name"];
    $state[$seller]['readUnavailable'] = $seller === 'alpha';
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    if ($seller === 'alpha') {
        for ($count = 0; $count < 80 && !file_exists($file . '.release'); $count++) {
            usleep(25000);
        }
        $respond(503, ['detail' => 'Fixture response lost after provisioning']);
    }
    $respond(200, $state[$seller]['accounts'][$name]);
}
if ($method === 'GET' && preg_match('~\A/api/user/([0-9a-f]{32})\z~', $path, $userRoute)) {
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
