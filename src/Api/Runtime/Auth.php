<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use InvalidArgumentException;
use Faoxima\Core\Database\Db;
use PDO;
use RuntimeException;

final class Auth
{
    private const INVALID_SIGNED_FIELDS = 'Telegram signed fields are malformed or ambiguous';


    public static function validateInitData($rawData, string $botToken): array
    {
        if (is_string($rawData)) {
            if (trim($rawData) === '') {
                throw new InvalidArgumentException('Telegram init data is missing or invalid');
            }
            $initData = self::parseSignedQuery($rawData);
        } elseif (is_array($rawData)) {
            $initData = $rawData;
        } else {
            throw new InvalidArgumentException('Telegram init data is missing or invalid');
        }

        if ($initData === []) {
            throw new InvalidArgumentException('Telegram init data payload is empty');
        }
        if (!isset($initData['hash'])) {
            throw new InvalidArgumentException('Telegram init data is missing required signature');
        }

        $receivedHash = $initData['hash'];
        if (!self::isSignatureHash($receivedHash)) {
            throw new RuntimeException('User verification failed');
        }
        unset($initData['hash']);

        // Telegram spec: build data_check_string from EVERY remaining field
        // (including empty ones), sorted by key, joined with \n as `key=value`.
        $checkString = self::signaturePayload($initData, 'Telegram init data payload is empty');

        self::requireBotToken($botToken);
        $secretKey = hash_hmac('sha256', $botToken, 'WebAppData', true);
        $calcHash = hash_hmac('sha256', $checkString, $secretKey);

        if (!hash_equals($calcHash, $receivedHash)) {
            throw new RuntimeException('User verification failed');
        }

        $authDate = self::parsePositiveInt($initData['auth_date'] ?? null);
        if ($authDate === null) {
            throw new RuntimeException('Telegram auth date is missing or invalid');
        }
        if (!self::isFresh($authDate, 3600)) {
            throw new RuntimeException('Telegram init data has expired or has an invalid date');
        }

        $userRaw = $initData['user'] ?? null;
        if (is_string($userRaw)) {
            $userData = json_decode($userRaw, true);
        } elseif (is_array($userRaw)) {
            $userData = $userRaw;
        } else {
            $userData = null;
        }

        if (!is_array($userData) || self::parsePositiveInt($userData['id'] ?? null) === null) {
            throw new RuntimeException('User data is missing or malformed in init data');
        }

        return $userData;
    }


    public static function validateContactResponse($rawData, string $botToken): array
    {
        if (!is_string($rawData)) {
            throw new InvalidArgumentException('Contact data is missing or invalid');
        }
        if (trim($rawData) === '') {
            throw new InvalidArgumentException('Contact data is missing or invalid');
        }

        $data = self::parseSignedQuery($rawData, allowContactForm: true);
        if (!isset($data['hash'])) {
            throw new InvalidArgumentException('Contact data is missing required signature');
        }

        $receivedHash = $data['hash'];
        if (!self::isSignatureHash($receivedHash)) {
            throw new RuntimeException('Contact verification failed');
        }
        unset($data['hash']);

        $checkString = self::signaturePayload($data, 'Contact data payload is empty');

        self::requireBotToken($botToken);
        $secrets = [
            hash_hmac('sha256', $botToken, 'WebAppData', true),
            $botToken,
        ];
        $valid = false;
        foreach ($secrets as $secret) {
            $calc = hash_hmac('sha256', $checkString, $secret);
            if (hash_equals($calc, $receivedHash)) {
                $valid = true;
                break;
            }
        }
        if (!$valid) {
            throw new RuntimeException('Contact verification failed');
        }

        $authDate = self::parsePositiveInt($data['auth_date'] ?? null);
        if ($authDate === null || !self::isFresh($authDate, 86400)) {
            throw new RuntimeException('Contact data has expired or has an invalid date');
        }

        $contactRaw = $data['contact'] ?? null;
        if (is_string($contactRaw)) {
            $contact = json_decode($contactRaw, true);
        } elseif (is_array($contactRaw)) {
            $contact = $contactRaw;
        } else {
            $contact = null;
        }
        if (!is_array($contact) || (!isset($contact['user_id']) && !isset($contact['phone_number']))
            || (array_key_exists('user_id', $contact) && self::parsePositiveInt($contact['user_id']) === null)) {
            throw new RuntimeException('Contact payload is missing or malformed');
        }

        return $contact;
    }


    private static function requireBotToken(string $botToken): void
    {
        // Match the installer token shape and require the complete value.
        if (preg_match('/\A[0-9]{6,12}:[A-Za-z0-9_-]{35}\z/', $botToken) !== 1) {
            throw new RuntimeException('Telegram bot credential is invalid');
        }
    }

    private static function isSignatureHash(mixed $hash): bool
    {
        return is_string($hash) && preg_match('/\A[0-9a-f]{64}\z/', $hash) === 1;
    }

    private static function parsePositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }

        $max = (string) PHP_INT_MAX;
        $length = strlen($value);
        if ($length > strlen($max) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1
            || ($length === strlen($max) && strcmp($value, $max) > 0)) {
            return null;
        }
        return (int) $value;
    }

    private static function isFresh(int $authDate, int $ttl): bool
    {
        $age = time() - $authDate;
        return $age >= -30 && $age <= $ttl;
    }

    private static function parseSignedQuery(string $query, bool $allowContactForm = false): array
    {
        if (preg_match('/[\x00-\x20\x7f]|%(?![0-9A-Fa-f]{2})/', $query) !== 0) {
            throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
        }

        $fields = [];
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
            }
            $key = urldecode($parts[0]);
            $value = urldecode($parts[1]);
            if (!self::isSignedFieldValue($value)) {
                throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
            }

            // Legacy contact forms sign one flat contact object, in wire order.
            if ($allowContactForm && preg_match('/\Acontact\[([^\[\]]+)\]\z/', $key, $matches) === 1) {
                $member = $matches[1];
                if (!self::isSignedFieldName($member) || (isset($fields['contact'])
                    && (!is_array($fields['contact']) || array_key_exists($member, $fields['contact'])))) {
                    throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
                }
                $fields['contact'][$member] = $value;
                continue;
            }
            if (!self::isSignedFieldName($key) || array_key_exists($key, $fields)) {
                throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
            }
            $fields[$key] = $value;
        }
        return $fields;
    }

    private static function isSignedFieldName(string $name): bool
    {
        return $name !== '' && preg_match('/[.\[\]=\p{Z}\p{Cc}]/u', $name) === 0;
    }

    private static function isSignedFieldValue(string $value): bool
    {
        return preg_match('/[\x00\r\n]/u', $value) === 0;
    }

    private static function signaturePayload(array $fields, string $emptyMessage): string
    {
        $parts = [];
        foreach ($fields as $key => $value) {
            $value = self::normalize($value);
            if (!self::isSignedFieldName((string) $key) || !self::isSignedFieldValue($value)) {
                throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
            }
            $parts[] = $key . '=' . $value;
        }
        if ($parts === []) {
            throw new InvalidArgumentException($emptyMessage);
        }
        sort($parts, SORT_STRING);
        return implode("\n", $parts);
    }

    public static function isMiniAppAdministrator(int $userId): bool
    {
        $adminIds = \Faoxima\Core\Database\Db::select('admin', 'id_admin', null, null, 'FETCH_COLUMN', ['cache' => false]);
        return is_array($adminIds) && in_array($userId, array_map('intval', $adminIds), true);
    }

    public static function collectInitDataCandidates(): array
    {
        $candidates = [];

        $headers = self::getAllHeadersCompat();
        $headerKeys = ['X-Telegram-Init-Data', 'X-Telegram-Web-App-Init-Data', 'Telegram-Init-Data'];
        foreach ($headerKeys as $hk) {
            foreach ($headers as $name => $value) {
                if (strcasecmp($name, $hk) === 0) {
                    $value = (string) $value;
                    if (trim($value) !== '') {
                        $candidates[] = $value;
                    }
                }
            }
        }

        $rawInput = file_get_contents('php://input');
        $rawInput = $rawInput === false ? '' : $rawInput;
        $jsonBody = null;
        if (trim($rawInput) !== '') {
            $jsonBody = json_decode($rawInput, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $jsonBody = null;
            }
        }

        $candidateSources = [
            $_POST['initData'] ?? null,
            $_POST['init_data'] ?? null,
            $_POST['initDataUnsafe'] ?? null,
            $_GET['initData'] ?? null,
            $_GET['init_data'] ?? null,
        ];

        if (is_array($jsonBody)) {
            $candidateSources[] = $jsonBody;
            $candidateSources[] = $jsonBody['initData'] ?? null;
            $candidateSources[] = $jsonBody['init_data'] ?? null;
            $candidateSources[] = $jsonBody['initDataUnsafe'] ?? null;
        } elseif (trim($rawInput) !== '') {
            $candidateSources[] = $rawInput;
        }

        foreach ($candidateSources as $value) {
            if ($value === null) continue;
            if (is_string($value) && trim($value) === '') continue;
            $candidates[] = $value;
        }

        return $candidates;
    }


    public static function extractBearerToken(): ?string
    {
        $headers = self::getAllHeadersCompat();
        $auth = null;
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $auth = $v;
                break;
            }
        }
        if ($auth === null) {
            $auth = $_SERVER['HTTP_AUTHORIZATION']
                 ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                 ?? null;
        }
        if (empty($auth)) {
            return null;
        }
        if (!preg_match('/^\s*Bearer\s+(\S.*)$/i', $auth, $m)) {
            return null;
        }
        return trim($m[1]);
    }


    public static function userFromToken(string $token): ?array
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return null;
        }
        $pdo = Db::getDatabaseConnection();
        $query = $pdo->prepare('SELECT user.* FROM miniapp_session JOIN user ON user.id = miniapp_session.user_id
            WHERE miniapp_session.token_hash = UNHEX(?) AND miniapp_session.expires_at > ?');
        $query->execute([hash('sha256', $token), time()]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }


    public static function issueToken(int $userId): string
    {
        $pdo = Db::getDatabaseConnection();
        $token = bin2hex(random_bytes(32));
        $now = time();
        $pdo->prepare('INSERT INTO miniapp_session (token_hash, user_id, expires_at) VALUES (UNHEX(?), ?, ?)')
            ->execute([hash('sha256', $token), (string) $userId, $now + 86400]);
        if (random_int(1, 32) === 1) {
            $pdo->prepare('DELETE FROM miniapp_session WHERE expires_at <= ? ORDER BY expires_at LIMIT 500')->execute([$now]);
        }
        return $token;
    }

    public static function sessionTableDefinition(): string
    {
        return 'CREATE TABLE IF NOT EXISTS miniapp_session (
            token_hash BINARY(32) NOT NULL PRIMARY KEY,
            user_id VARCHAR(32) NOT NULL,
            expires_at INT UNSIGNED NOT NULL,
            KEY idx_miniapp_session_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    private static function getAllHeadersCompat(): array
    {
        if (function_exists('getallheaders')) {
            $h = getallheaders();
            return is_array($h) ? $h : [];
        }
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
                $headers[$name] = $v;
            }
        }
        return $headers;
    }

    private static function normalize($value): string
    {
        if (is_bool($value)) return $value ? 'true' : 'false';
        if ($value === null || is_scalar($value)) return (string) $value;
        if (is_array($value)) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($json)) {
                return $json;
            }
        }
        throw new RuntimeException(self::INVALID_SIGNED_FIELDS);
    }
}

