<?php

declare(strict_types=1);

$statePath = getenv('YASB_V102_TG_STATE');
$tokens = json_decode(getenv('YASB_V102_TG_TOKENS') ?: '{}', true);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!$statePath || !preg_match('~\A/bot([^/]+)/([A-Za-z]+)\z~', $path, $match) || !is_array($tokens)) {
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error_code' => 404]);
    exit;
}
$token = $match[1];
$method = $match[2];
$raw = file_get_contents('php://input');
$fields = json_decode((string) $raw, true);
if (!is_array($fields)) $fields = [];
$handle = fopen($statePath, 'c+');
flock($handle, LOCK_EX);
$state = json_decode((string) stream_get_contents($handle), true);
if (!is_array($state)) $state = [];
$state += ['webhooks' => [], 'menus' => [], 'calls' => []];
$save = static function () use ($handle, &$state): void {
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    fflush($handle);
};
$entry = $tokens[$token] ?? null;
$respond = static function (array $body) use ($handle): void {
    flock($handle, LOCK_UN);
    fclose($handle);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
};
if (!is_array($entry) || !($entry['valid'] ?? true)) {
    $respond(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized']);
}
$state['calls'][] = ['token' => $token, 'method' => $method, 'fields' => $fields];
$result = match ($method) {
    'getMe' => ['id' => (int) $entry['id'], 'is_bot' => true, 'username' => (string) $entry['username']],
    'getWebhookInfo' => $state['webhooks'][$token] ?? ['url' => '', 'pending_update_count' => 0],
    'setWebhook' => (static function () use (&$state, $token, $fields): bool {
        $url = $fields['url'] ?? null;
        if (!is_string($url)) return false;
        if ($url === '') {
            $state['webhooks'][$token] = ['url' => '', 'pending_update_count' => 0];
            return true;
        }
        if (!preg_match('~\Ahttps://~', $url)) return false;
        $state['webhooks'][$token] = ['url' => $url, 'pending_update_count' => 0,
            'secret' => $fields['secret_token'] ?? null, 'allowed' => $fields['allowed_updates'] ?? null];
        return true;
    })(),
    'setChatMenuButton' => (static function () use (&$state, $token, $fields): bool {
        $chatId = $fields['chat_id'] ?? null;
        $menu = $fields['menu_button'] ?? null;
        if (!is_int($chatId) || !is_array($menu)) return false;
        $state['menus'][$token][(string) $chatId] = $menu;
        return true;
    })(),
    'getChatMenuButton' => (static function () use (&$state, $token, $fields): array {
        $chatId = $fields['chat_id'] ?? null;
        if (!is_int($chatId)) return ['type' => 'default'];
        return $state['menus'][$token][(string) $chatId] ?? ['type' => 'default'];
    })(),
    'sendMessage', 'answerCallbackQuery' => true,
    default => null,
};
$save();
if ($result === null) {
    $respond(['ok' => false, 'error_code' => 404, 'description' => 'Unknown method']);
}
$respond(['ok' => true, 'result' => $result]);
