<?php

declare(strict_types=1);

$path = $_SERVER['REQUEST_URI'] ?? '';
$body = json_decode(file_get_contents('php://input'), true, 12, JSON_THROW_ON_ERROR);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !preg_match('~\A/bot(101|202):[a-z0-9]+/sendMessage\z~', $path, $parts)
    || !is_int($body['chat_id'] ?? null)) {
    http_response_code(400);
    exit;
}
$bot = (int) $parts[1];
$chat = $body['chat_id'];
$link = $body['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '';
file_put_contents(getenv('YASB_TEST_CAMPAIGN_RELAY_LOG'), json_encode([$bot, $chat, $link], JSON_THROW_ON_ERROR) . PHP_EOL,
    FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if ($bot === 101 && $chat === 710006) {
    http_response_code(502);
    echo '{"ok":false}';
    exit;
}
echo '{"ok":true,"result":{"message_id":1}}';
