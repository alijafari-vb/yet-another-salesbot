<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Admin\Telegram\ChannelNavigation;
use Faoxima\Api\Handlers\VerifyHandler;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class CustomerIdentityLink
{
    public const START_PREFIX = 'identity_';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $webIssuer,
        private readonly string $botToken,
    )
    {
        if ($webIssuer === '' || strlen($webIssuer) > 191 || $botToken === '') {
            throw new InvalidArgumentException('Identity issuers must be configured.');
        }
    }

    public function begin(string $verifiedWebSubject, string $browserBinding, int $telegramId): string
    {
        if ($verifiedWebSubject === '' || strlen($verifiedWebSubject) > 255 || $telegramId <= 0
            || preg_match('/\A[0-9a-f]{64}\z/', $browserBinding) !== 1) {
            throw new InvalidArgumentException('A web principal, browser session and Telegram customer are required.');
        }
        $challenge = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO customer_identity_request
            (challenge_hash, issuer, external_id, browser_hash, expected_user_id, expires_at)
            VALUES (UNHEX(?), ?, ?, UNHEX(?), ?, ?)')
            ->execute([hash('sha256', $challenge), $this->webIssuer, $verifiedWebSubject,
                hash('sha256', $browserBinding), (string) $telegramId, time() + 300]);
        return $challenge;
    }

    public static function matchCode(string $challenge): string
    {
        return strtoupper(substr($challenge, -6));
    }

    public function reviewTelegramRequest(string $initData): array
    {
        [$challenge, $telegramId] = $this->telegramRequest($initData);
        $query = $this->pdo->prepare('SELECT confirmed FROM customer_identity_request
            WHERE challenge_hash = UNHEX(?) AND issuer = ? AND expected_user_id = ? AND expires_at > ?');
        $query->execute([hash('sha256', $challenge), $this->webIssuer, $telegramId, time()]);
        $confirmed = $query->fetchColumn();
        if ($confirmed === false) {
            throw new DomainException('Link request is invalid or expired.');
        }
        return ['matchCode' => self::matchCode($challenge), 'confirmed' => (int) $confirmed === 1];
    }

    public function confirmFromTelegram(string $initData): void
    {
        [$challenge, $telegramId] = $this->telegramRequest($initData);
        $confirm = $this->pdo->prepare('UPDATE customer_identity_request SET confirmed = 1
            WHERE challenge_hash = UNHEX(?) AND issuer = ? AND expected_user_id = ? AND expires_at > ? AND confirmed = 0');
        $confirm->execute([hash('sha256', $challenge), $this->webIssuer, $telegramId, time()]);
        if ($confirm->rowCount() !== 1) {
            throw new DomainException('Link request is invalid, expired or already confirmed.');
        }
    }

    private function telegramRequest(string $initData): array
    {
        parse_str($initData, $fields);
        try {
            $telegramUser = Auth::validateInitData($fields, $this->botToken);
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw new DomainException('Invalid Telegram confirmation.', 0, $e);
        }

        $startParam = $fields['start_param'] ?? null;
        $telegramId = $telegramUser['id'];
        if (is_string($startParam) && str_starts_with($startParam, self::START_PREFIX)) {
            $startParam = substr($startParam, strlen(self::START_PREFIX));
        }
        if (!is_string($startParam) || preg_match('/\A[0-9a-f]{48}\z/', $startParam) !== 1
            || !is_int($telegramId) || $telegramId <= 0) {
            throw new DomainException('Invalid Telegram confirmation.');
        }
        return [$startParam, (string) $telegramId];
    }

    public function redeem(string $verifiedWebSubject, string $browserBinding, string $challenge): string
    {
        $read = $this->approvedRequest($verifiedWebSubject, $browserBinding, $challenge);
        $userId = $read['expected_user_id'];
        $channels = $this->requiredChannels($userId);
        self::requireMembership($channels, $userId);

        return Store::tx($this->pdo, function (PDO $pdo) use ($verifiedWebSubject, $browserBinding, $challenge, $userId, $channels): string {
            $approved = $this->approvedRequest($verifiedWebSubject, $browserBinding, $challenge, true);
            $pdo->prepare("INSERT INTO customer_identity_method (type, issuer, external_id, user_id) VALUES ('web', ?, ?, ?)
                ON DUPLICATE KEY UPDATE user_id = user_id")
                ->execute([$this->webIssuer, $verifiedWebSubject, $approved['expected_user_id']]);
            if ($this->linkedUser($verifiedWebSubject, true) !== $userId) {
                throw new DomainException('Web identity already belongs to another customer.');
            }
            $token = $this->issueWithCurrentPolicy($verifiedWebSubject, $browserBinding, $userId, $channels);
            $pdo->prepare('DELETE FROM customer_identity_request WHERE challenge_hash = UNHEX(?)')->execute([hash('sha256', $challenge)]);
            return $token;
        });
    }

    public function issueSession(string $verifiedWebSubject, string $browserBinding): string
    {
        $userId = $this->linkedUser($verifiedWebSubject);
        if ($userId === null) {
            throw new DomainException('Web identity has no customer link.');
        }
        $channels = $this->requiredChannels($userId);
        self::requireMembership($channels, $userId);

        return Store::tx($this->pdo, function () use ($verifiedWebSubject, $browserBinding, $userId, $channels): string {
            if ($this->linkedUser($verifiedWebSubject, true) !== $userId) {
                throw new DomainException('Web identity has no customer link.');
            }
            return $this->issueWithCurrentPolicy($verifiedWebSubject, $browserBinding, $userId, $channels);
        });
    }

    public function customerForSession(string $subject, string $browserBinding, string $token): ?string
    {
        $query = $this->pdo->prepare("SELECT web.user_id FROM customer_web_session AS web
            JOIN customer_identity_method AS method
                ON method.type = 'web' AND method.issuer = web.issuer AND method.external_id = web.external_id
                AND method.user_id = web.user_id
            WHERE web.issuer = ? AND web.external_id = ? AND web.browser_hash = UNHEX(?)
                AND web.token_hash = UNHEX(?) AND web.expires_at > ?");
        $query->execute([$this->webIssuer, $subject, hash('sha256', $browserBinding), hash('sha256', $token), time()]);
        $userId = $query->fetchColumn();
        if ($userId === false) {
            return null;
        }
        self::requireMembership($this->requiredChannels($userId), $userId);
        return $userId;
    }

    public function logout(string $subject, string $browserBinding): void
    {
        Store::tx($this->pdo, function (PDO $pdo) use ($subject, $browserBinding): void {
            $binding = [$this->webIssuer, $subject, hash('sha256', $browserBinding)];
            $pdo->prepare('DELETE FROM customer_identity_request WHERE issuer = ? AND external_id = ? AND browser_hash = UNHEX(?)')
                ->execute($binding);
            $pdo->prepare('DELETE FROM customer_web_session WHERE issuer = ? AND external_id = ? AND browser_hash = UNHEX(?)')
                ->execute($binding);
        });
    }

    public function browserRequest(string $subject, string $browserBinding, string $challenge, bool $lock = false): ?array
    {
        $request = $this->pdo->prepare('SELECT expected_user_id, expires_at, confirmed FROM customer_identity_request
            WHERE challenge_hash = UNHEX(?) AND issuer = ? AND external_id = ? AND browser_hash = UNHEX(?)'
            . ($lock ? ' FOR UPDATE' : ''));
        $request->execute([hash('sha256', $challenge), $this->webIssuer, $subject, hash('sha256', $browserBinding)]);
        $row = $request->fetch(PDO::FETCH_ASSOC);
        return $row === false || (int) $row['expires_at'] <= time() ? null : $row;
    }

    public function cancelRequest(string $subject, string $browserBinding, string $challenge): void
    {
        $statement = $this->pdo->prepare('DELETE FROM customer_identity_request
            WHERE challenge_hash = UNHEX(?) AND issuer = ? AND external_id = ? AND browser_hash = UNHEX(?)');
        $statement->execute([hash('sha256', $challenge), $this->webIssuer, $subject, hash('sha256', $browserBinding)]);
    }

    public function hasWebLink(string $subject): bool
    {
        return $this->linkedUser($subject) !== null;
    }

    private function approvedRequest(string $subject, string $browserBinding, string $challenge, bool $lock = false): array
    {
        $approved = $this->browserRequest($subject, $browserBinding, $challenge, $lock);
        if ($approved === null || (int) $approved['confirmed'] !== 1) {
            throw new DomainException('Link request is invalid, unconfirmed or expired.');
        }
        return $approved;
    }

    private function linkedUser(string $verifiedWebSubject, bool $lock = false): ?string
    {
        $query = $this->pdo->prepare("SELECT user_id FROM customer_identity_method
            WHERE type = 'web' AND issuer = ? AND external_id = ?" . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$this->webIssuer, $verifiedWebSubject]);
        $userId = $query->fetchColumn();
        return $userId === false ? null : $userId;
    }

    private function requiredChannels(string $userId, bool $lockUser = false): array
    {
        $query = $this->pdo->prepare('SELECT id, User_Status, number, verify FROM user WHERE id = ?' . ($lockUser ? ' FOR UPDATE' : ''));
        $query->execute([$userId]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if ($user === false || $user['id'] !== $userId || $user['User_Status'] === 'block') {
            throw new DomainException('Customer account is unavailable.');
        }
        $settings = $this->pdo->query('SELECT get_number, iran_number, verifystart FROM setting LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $isAdmin = Auth::isMiniAppAdministrator((int) $userId);
        if ($settings === false || VerifyHandler::needsPhoneVerification($user, $settings, $isAdmin)) {
            throw new DomainException('Customer verification is required.');
        }
        return $isAdmin ? [] : $this->pdo->query('SELECT link FROM channels ORDER BY link')->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function requireMembership(array $channels, string $userId): void
    {
        $missing = ChannelNavigation::channelForUser($channels, $userId, $failed);
        if ($missing !== [] || $failed !== []) {
            throw new DomainException('Required channel membership could not be verified.');
        }
    }

    private function issueWithCurrentPolicy(string $subject, string $browserBinding, string $userId, array $checkedChannels): string
    {
        // Telegram I/O runs before taking SQL locks. Changed local policy requires a fresh check.
        if ($this->requiredChannels($userId, true) !== $checkedChannels) {
            throw new DomainException('Customer verification policy changed.');
        }
        $token = bin2hex(random_bytes(32));
        $digest = hash('sha256', $token);
        $expiry = time() + 86400;
        $this->pdo->prepare('INSERT INTO customer_web_session
            (issuer, external_id, browser_hash, token_hash, user_id, expires_at) VALUES (?, ?, UNHEX(?), UNHEX(?), ?, ?)
            ON DUPLICATE KEY UPDATE token_hash = UNHEX(?), user_id = ?, expires_at = ?')
            ->execute([$this->webIssuer, $subject, hash('sha256', $browserBinding), $digest, $userId, $expiry,
                $digest, $userId, $expiry]);
        return $token;
    }
}
