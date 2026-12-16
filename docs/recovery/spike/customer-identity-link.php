<?php

declare(strict_types=1);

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

    public function begin(string $verifiedWebSubject, int $telegramId): string
    {
        if ($verifiedWebSubject === '' || strlen($verifiedWebSubject) > 255 || $telegramId <= 0) {
            throw new InvalidArgumentException('A web principal and Telegram customer are required.');
        }
        $challenge = bin2hex(random_bytes(24));
        $this->pdo->prepare('INSERT INTO identity_link_request
            (challenge_hash, issuer, external_id, expected_user_id, expires_at) VALUES (UNHEX(?), ?, ?, ?, ?)')
            ->execute([hash('sha256', $challenge), $this->webIssuer, $verifiedWebSubject, (string) $telegramId, time() + 300]);
        return $challenge;
    }

    public function complete(string $verifiedWebSubject, string $initData): void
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

        Store::tx($this->pdo, function (PDO $pdo) use ($verifiedWebSubject, $challenge, $telegramId): void {
            $digest = hash('sha256', $challenge);
            $request = $pdo->prepare('SELECT expected_user_id, expires_at FROM identity_link_request
                WHERE challenge_hash = UNHEX(?) AND issuer = ? AND external_id = ? FOR UPDATE');
            $request->execute([$digest, $this->webIssuer, $verifiedWebSubject]);
            $pending = $request->fetch(PDO::FETCH_ASSOC);
            if ($pending === false || $pending['expected_user_id'] !== (string) $telegramId
                || (int) $pending['expires_at'] <= time()) {
                throw new DomainException('Link request is invalid or expired.');
            }

            $pdo->prepare("INSERT INTO identity_method (type, issuer, external_id, user_id) VALUES ('web', ?, ?, ?)
                ON DUPLICATE KEY UPDATE user_id = user_id")
                ->execute([$this->webIssuer, $verifiedWebSubject, (string) $telegramId]);
            if ($this->linkedUser($verifiedWebSubject) !== (string) $telegramId) {
                throw new DomainException('Web identity already belongs to another customer.');
            }
            $this->requireCustomer((string) $telegramId);
            $pdo->prepare('DELETE FROM identity_link_request WHERE challenge_hash = UNHEX(?)')->execute([$digest]);
        });
    }

    public function issueSession(string $verifiedWebSubject): string
    {
        return Store::tx($this->pdo, function () use ($verifiedWebSubject): string {
            $userId = $this->linkedUser($verifiedWebSubject);
            if ($userId === null) {
                throw new DomainException('Web identity has no customer link.');
            }
            $this->requireCustomer($userId);
            return Auth::issueToken((int) $userId);
        });
    }

    private function linkedUser(string $verifiedWebSubject): ?string
    {
        $query = $this->pdo->prepare("SELECT user_id FROM identity_method
            WHERE type = 'web' AND issuer = ? AND external_id = ? FOR UPDATE");
        $query->execute([$this->webIssuer, $verifiedWebSubject]);
        $userId = $query->fetchColumn();
        return $userId === false ? null : $userId;
    }

    private function requireCustomer(string $userId): void
    {
        $query = $this->pdo->prepare('SELECT id, User_Status FROM user WHERE id = ? FOR UPDATE');
        $query->execute([$userId]);
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if ($user === false || $user['id'] !== $userId || $user['User_Status'] === 'block') {
            throw new DomainException('Customer account is unavailable.');
        }
    }
}
