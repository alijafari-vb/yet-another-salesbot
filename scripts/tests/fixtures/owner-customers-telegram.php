<?php

declare(strict_types=1);

// Local Telegram Bot API stand-in: records every call and answers ok.
$raw = (string) file_get_contents('php://input');
file_put_contents((string) getenv('OWNER_TEST_TG_LOG'), $_SERVER['REQUEST_URI'] . ' ' . $raw . "\n", FILE_APPEND);
header('Content-Type: application/json');
echo '{"ok":true,"result":{"message_id":1}}';
