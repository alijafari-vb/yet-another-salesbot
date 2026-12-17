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
if (!preg_match('~\A/(alpha|beta)(/api/.*)\z~', $path, $parts)) {
    $respond(404, ['detail' => 'Unknown fixture path']);
}
[, $seller, $route] = $parts;
if ($route === '/api/admin/token' && $method === 'POST') {
    if ($_POST !== ['username' => $seller, 'password' => 'fixture-' . $seller]) {
        $respond(401, []);
    }
    $respond(200, ['access_token' => 'fixture-' . $seller]);
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-' . $seller) {
    $respond(401, []);
}
$state = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
if ($route === '/api/user' && $method === 'POST') {
    $service = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
    $name = $service['username'];
    $state[$seller]['creates']++;
    if (isset($state[$seller]['accounts'][$name])) {
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
        $respond(409, ['detail' => 'User already exists']);
    }
    $state[$seller]['accounts'][$name] = $service + ['status' => 'active', 'used_traffic' => 0,
        'subscription_url' => '/sub/' . $name];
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
if ($method === 'GET' && preg_match('~\A/api/user/([0-9a-f]{32})\z~', $route, $userRoute)) {
    if ($state[$seller]['readUnavailable']) {
        $state[$seller]['readUnavailable'] = false;
        file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
        $respond(503, ['detail' => 'Fixture read-back temporarily unavailable']);
    }
    $account = $state[$seller]['accounts'][$userRoute[1]] ?? null;
    $respond($account === null ? 404 : 200, $account ?? ['detail' => 'User not found']);
}
$respond(404, ['detail' => 'Unknown fixture path']);
