<?php
declare(strict_types=1);
$statePath = getenv('YASB_V107_TG_STATE');
$tokens = json_decode(getenv('YASB_V107_TG_TOKENS') ?: '{}', true);
$photo = base64_decode(getenv('YASB_V107_PHOTO') ?: '', true) ?: '';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (!$statePath || !is_array($tokens)) { http_response_code(404); exit; }
$token = null; $method = null;
if (preg_match('~\A/bot([^/]+)/([A-Za-z]+)\z~', $path, $m)) { $token = $m[1]; $method = $m[2]; }
elseif (preg_match('~\A/file/bot([^/]+)/(photos/[A-Za-z0-9_.-]+)\z~', $path, $m)) {
    $token = $m[1]; $method = 'file'; $filePath = $m[2];
} else { http_response_code(404); header('Content-Type: application/json'); echo '{"ok":false}'; exit; }
if (!isset($tokens[$token])) { http_response_code(401); header('Content-Type: application/json'); echo '{"ok":false}'; exit; }
$handle = fopen($statePath, 'c+'); flock($handle, LOCK_EX);
$state = json_decode((string) stream_get_contents($handle), true) ?: [];
$state += ['calls' => []];
if ($method === 'file') {
    ftruncate($handle, 0); rewind($handle); fwrite($handle, json_encode($state)); fflush($handle);
    flock($handle, LOCK_UN); fclose($handle);
    header('Content-Type: image/png'); echo $photo; exit;
}
$raw = file_get_contents('php://input'); $fields = json_decode((string) $raw, true) ?: [];
$state['calls'][] = ['token' => $token, 'method' => $method, 'fields' => $fields];
ftruncate($handle, 0); rewind($handle); fwrite($handle, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); fflush($handle);
flock($handle, LOCK_UN); fclose($handle);
header('Content-Type: application/json');
$result = match ($method) {
    'getFile' => ($fields['file_id'] ?? '') === 'receipt-photo' ? ['file_id' => 'receipt-photo', 'file_path' => 'photos/receipt.png', 'file_size' => strlen($photo)] : null,
    'sendMessage', 'answerCallbackQuery' => true,
    default => null,
};
if ($result === null) { http_response_code(400); echo json_encode(['ok' => false, 'description' => 'Bad Request']); exit; }
echo json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_UNICODE);
