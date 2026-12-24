<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!preg_match('~\A/bot[^/]+/([A-Za-z]+)\z~', $path, $method)) {
    http_response_code(404);
    exit;
}
$log = getenv('YASB_ADMIN_BOT_LOG');
if (is_string($log) && $log !== '') {
    file_put_contents($log, $method[1] . PHP_EOL, FILE_APPEND | LOCK_EX);
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true, 'result' => ['message_id' => 1, 'id' => 124, 'username' => 'FixtureShopBot']]);
