<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use RuntimeException;

/** The trusted local provider owns address verification, rate limits and stable subjects. */
final class StorefrontLogin
{
    public static function setting(string $channel, int $seller): string
    {
        return "web_email_{$seller}_{$channel}";
    }

    public static function enabled(callable $connect, string $channel, int $seller): bool
    {
        if (!getenv('YASB_WEB_LOGIN_SOCKET', true)) {
            return false;
        }
        $query = $connect()->prepare('SELECT value FROM shopSetting WHERE Namevalue = ?');
        $query->execute([self::setting($channel, $seller)]);
        return $query->fetchColumn() === 'on';
    }

    /** Called under the browser's session lock. Only a verified subject may start a session. */
    public static function authenticate(string $action, array $scope): string
    {
        if (explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0] !== 'application/json') {
            Response::fail(415, 'JSON required');
        }
        $input = json_decode((string) file_get_contents('php://input', false, null, 0, 1025), true, 4);
        $binding = hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
        $pending = $_SESSION['emailLogin'] ?? [];
        if ($action === 'send') {
            $email = $input['email'] ?? null;
            if (!is_string($email) || strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Response::badRequest('Invalid address');
            }
            if (($pending['sent'] ?? 0) > time() - 60) {
                Response::fail(429, 'Please wait before requesting another code');
            }
            $result = self::provider(['action' => 'send', 'scope' => $binding, 'email' => $email]);
            $challenge = $result['challenge'] ?? null;
            if (!is_string($challenge) || $challenge === '' || strlen($challenge) > 256) {
                throw new RuntimeException('Invalid provider challenge');
            }
            $_SESSION['scope'] = $scope;
            $_SESSION['emailLogin'] = ['binding' => $binding, 'challenge' => $challenge, 'sent' => time(), 'tries' => 0];
            session_write_close();
            Response::ok(['sent' => true]);
        }

        $code = $input['code'] ?? null;
        if (($pending['binding'] ?? null) !== $binding || $pending['sent'] <= time() - 300
            || $pending['tries'] >= 5 || !is_string($code) || !preg_match('/\A[0-9]{6}\z/', $code)) {
            Response::unauthorized('Invalid or expired code');
        }
        ++$_SESSION['emailLogin']['tries'];
        $result = self::provider(['action' => 'verify', 'scope' => $binding, 'challenge' => $pending['challenge'], 'code' => $code]);
        $subject = $result['subject'] ?? null;
        if (!is_string($subject) || $subject === '' || strlen($subject) > 255) {
            throw new RuntimeException('Invalid provider subject');
        }
        return $subject;
    }

    private static function provider(array $request): array
    {
        $client = curl_init('http://localhost/login');
        curl_setopt_array($client, [
            CURLOPT_UNIX_SOCKET_PATH => getenv('YASB_WEB_LOGIN_SOCKET', true),
            CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($request, JSON_THROW_ON_ERROR),
        ]);
        $body = curl_exec($client);
        $status = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        if ($status === 401 || $status === 429) {
            Response::fail($status, 'Code rejected');
        }
        if ($status !== 200 || !is_string($body) || strlen($body) > 2048) {
            throw new RuntimeException('Login provider unavailable');
        }
        return json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    }
}
