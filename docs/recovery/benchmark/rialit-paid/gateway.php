<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (($_SERVER['HTTP_AUTHORIZATION'] ?? null) !== 'Bearer test-fixture') {
    http_response_code(401);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !preg_match('~^/api/v1/status/Fixture([0-9]+)$~D', $path, $parts)) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json');
echo json_encode(['token' => 'Fixture' . $parts[1], 'order_id' => 'bench-order-' . $parts[1], 'payer_id' => 101,
    'amount' => 60000, 'status' => 'paid', 'payer_amount' => 60000, 'payer_fee' => 0], JSON_THROW_ON_ERROR);
