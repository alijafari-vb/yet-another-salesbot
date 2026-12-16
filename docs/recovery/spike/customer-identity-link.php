<?php

declare(strict_types=1);

use Faoxima\Admin\Telegram\ChannelNavigation;
use Faoxima\Api\Handlers\VerifyHandler;
use Faoxima\Api\Runtime\Auth;
use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;

/** Experimental contract. The caller supplies the subject of an authenticated browser principal. */
final class CustomerIdentityLink
{
    private readonly PDO $pdo;

    public function __construct(private readonly string $webIssuer, private readonly string $botToken)
    {
        if ($webIssuer === '' || strlen($webIssuer) > 191 || $botToken === '') {
            throw new InvalidArgumentException('Identity issuers must be configured.');
        }
        $this->pdo = Db::getDatabaseConnection();
    }

    public function begin(string $verifiedWebSubject, string $browserBinding, int $telegramId): string
    {
        if ($verifiedWebSubject === '' || strlen($verifiedWebSubject) > 255 || $telegramId <= 0
            || preg_match('/\A[0-9a-f]{64}\z/', $browserBinding) !== 1) {
            throw new InvalidArgumentException('A web principal, browser session and Telegram customer are required.');
        }
        $challenge = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO identity_link_request
            (challenge_hash, issuer, external_id, browser_hash, expected_user_id, expires_at)
            VALUES (UNHEX(?), ?, ?, UNHEX(?), ?, ?)')
            ->execute([hash('sha256', $challenge), $this->webIssuer, $verifiedWebSubject,
                hash('sha256', $browserBinding), (string) $telegramId, time() + 300]);
        return $challenge;
    }

    public function confirmFromTelegram(string $initData): void
    {
        parse_str($initData, $fields);
        try {
            $telegramUser = Auth::validateInitData($fields, $this->botToken);
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw new DomainException('Invalid Telegram confirmation.', 0, $e);
        }

        $challenge = $fields['start_param'] ?? null;
        $telegramId = $telegramUser['id'];
        if (!is_string($challenge) || preg_match('/\A[0-9a-f]{48}\z/', $challenge) !== 1
            || !is_int($telegramId) || $telegramId <= 0) {
            throw new DomainException('Invalid Telegram confirmation.');
        }

        $confirm = $this->pdo->prepare('UPDATE identity_link_request SET confirmed = 1
            WHERE challenge_hash = UNHEX(?) AND issuer = ? AND expected_user_id = ? AND expires_at > ? AND confirmed = 0');
        $confirm->execute([hash('sha256', $challenge), $this->webIssuer, (string) $telegramId, time()]);
        if ($confirm->rowCount() !== 1) {
            throw new DomainException('Link request is invalid, expired or already confirmed.');
        }
    }

    public function redeem(string $verifiedWebSubject, string $browserBinding, string $challenge): string
    {
        $read = $this->approvedRequest($verifiedWebSubject, $browserBinding, $challenge);
        $userId = $read['expected_user_id'];
        $channels = $this->requiredChannels($userId);
        self::requireMembership($channels, $userId);

        return Store::tx($this->pdo, function (PDO $pdo) use ($verifiedWebSubject, $browserBinding, $challenge, $userId, $channels): string {
            $approved = $this->approvedRequest($verifiedWebSubject, $browserBinding, $challenge, true);
            $pdo->prepare("INSERT INTO identity_method (type, issuer, external_id, user_id) VALUES ('web', ?, ?, ?)
                ON DUPLICATE KEY UPDATE user_id = user_id")
                ->execute([$this->webIssuer, $verifiedWebSubject, $approved['expected_user_id']]);
            if ($this->linkedUser($verifiedWebSubject, true) !== $userId) {
                throw new DomainException('Web identity already belongs to another customer.');
            }
            $token = $this->issueWithCurrentPolicy($userId, $channels);
            $pdo->prepare('DELETE FROM identity_link_request WHERE challenge_hash = UNHEX(?)')->execute([hash('sha256', $challenge)]);
            return $token;
        });
    }

    public function issueSession(string $verifiedWebSubject): string
    {
        $userId = $this->linkedUser($verifiedWebSubject);
        if ($userId === null) {
            throw new DomainException('Web identity has no customer link.');
        }
        $channels = $this->requiredChannels($userId);
        self::requireMembership($channels, $userId);

        return Store::tx($this->pdo, function () use ($verifiedWebSubject, $userId, $channels): string {
            if ($this->linkedUser($verifiedWebSubject, true) !== $userId) {
                throw new DomainException('Web identity has no customer link.');
            }
            return $this->issueWithCurrentPolicy($userId, $channels);
        });
    }

    private function approvedRequest(string $subject, string $browserBinding, string $challenge, bool $lock = false): array
    {
        $request = $this->pdo->prepare('SELECT expected_user_id, expires_at FROM identity_link_request
            WHERE challenge_hash = UNHEX(?) AND issuer = ? AND external_id = ? AND browser_hash = UNHEX(?) AND confirmed = 1'
            . ($lock ? ' FOR UPDATE' : ''));
        $request->execute([hash('sha256', $challenge), $this->webIssuer, $subject, hash('sha256', $browserBinding)]);
        $approved = $request->fetch(PDO::FETCH_ASSOC);
        if ($approved === false || (int) $approved['expires_at'] <= time()) {
            throw new DomainException('Link request is invalid, unconfirmed or expired.');
        }
        return $approved;
    }

    private function linkedUser(string $verifiedWebSubject, bool $lock = false): ?string
    {
        $query = $this->pdo->prepare("SELECT user_id FROM identity_method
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

    private function issueWithCurrentPolicy(string $userId, array $checkedChannels): string
    {
        // Telegram I/O runs before taking SQL locks. Changed local policy requires a fresh check.
        if ($this->requiredChannels($userId, true) !== $checkedChannels) {
            throw new DomainException('Customer verification policy changed.');
        }
        return Auth::issueToken((int) $userId);
    }
}
