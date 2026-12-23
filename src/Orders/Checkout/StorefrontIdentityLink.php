<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Api\Runtime\CustomerIdentityLink;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class StorefrontIdentityLink
{
    public const PREFIX = 'seller_';

    private const SCOPE = 'tenant_id = ? AND channel = ? AND bot_id = ?';
    private readonly array $scope;

    public function __construct(private PDO $pdo, int $seller, string $channel, string $token)
    {
        $this->scope = [$seller, $channel, explode(':', $token, 2)[0]];
    }

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_identity_request (
                tenant_id BIGINT UNSIGNED NOT NULL,
                channel VARBINARY(64) NOT NULL,
                bot_id VARBINARY(32) NOT NULL,
                browser_hash BINARY(32) NOT NULL,
                challenge_hash BINARY(32) NOT NULL,
                web_customer VARBINARY(68) NOT NULL,
                telegram_customer VARBINARY(16) NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL,
                confirmed TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, channel, bot_id, browser_hash),
                UNIQUE KEY uq_checkout_identity_challenge (challenge_hash),
                KEY idx_checkout_identity_expiry (expires_at),
                KEY idx_checkout_identity_account (tenant_id, channel, bot_id, web_customer)
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_identity_link (
                tenant_id BIGINT UNSIGNED NOT NULL,
                channel VARBINARY(64) NOT NULL,
                bot_id VARBINARY(32) NOT NULL,
                web_customer VARBINARY(68) NOT NULL,
                telegram_customer VARBINARY(16) NOT NULL,
                linked_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, channel, bot_id, web_customer),
                UNIQUE KEY uq_checkout_identity_telegram (tenant_id, channel, bot_id, telegram_customer)
            ) ENGINE=InnoDB',
        ];
    }

    public function linkedCustomer(string $customer): ?string
    {
        $statement = $this->pdo->prepare(str_starts_with($customer, 'web:')
            ? 'SELECT telegram_customer FROM checkout_identity_link WHERE ' . self::SCOPE . ' AND web_customer = ?'
            : 'SELECT web_customer FROM checkout_identity_link WHERE ' . self::SCOPE . ' AND telegram_customer = ?');
        $statement->execute([...$this->scope, $customer]);
        $linked = $statement->fetchColumn();
        return is_string($linked) ? $linked : null;
    }

    public function begin(string $web, string $browser, string $telegram): string
    {
        if ($this->linkedCustomer($web) !== null) {
            throw new DomainException('Disconnect the existing web link first');
        }
        $this->pdo->prepare('DELETE FROM checkout_identity_request WHERE expires_at <= ? ORDER BY expires_at LIMIT 50')
            ->execute([time()]);
        $challenge = bin2hex(random_bytes(24));
        $hash = hash('sha256', $challenge);
        $expires = time() + 300;
        $this->pdo->prepare('INSERT INTO checkout_identity_request
            (tenant_id, channel, bot_id, browser_hash, challenge_hash, web_customer, telegram_customer, expires_at)
            VALUES (?, ?, ?, UNHEX(?), UNHEX(?), ?, ?, ?)
            ON DUPLICATE KEY UPDATE challenge_hash = UNHEX(?), web_customer = ?, telegram_customer = ?, expires_at = ?, confirmed = 0')
            ->execute([...$this->scope, $browser, $hash, $web, $telegram, $expires, $hash, $web, $telegram, $expires]);
        return $challenge;
    }

    public function review(string $telegram, string $challenge): array
    {
        $statement = $this->pdo->prepare('SELECT confirmed FROM checkout_identity_request WHERE ' . self::SCOPE . '
            AND challenge_hash = UNHEX(?) AND telegram_customer = ? AND expires_at > ?');
        $statement->execute([...$this->scope, hash('sha256', $challenge), $telegram, time()]);
        $confirmed = $statement->fetchColumn();
        if ($confirmed === false) {
            throw new DomainException('No valid link request');
        }
        return ['matchCode' => CustomerIdentityLink::matchCode($challenge), 'state' => (int) $confirmed === 1 ? 'approved' : 'pending'];
    }

    public function confirm(string $telegram, string $challenge): void
    {
        $statement = $this->pdo->prepare('UPDATE checkout_identity_request SET confirmed = 1 WHERE ' . self::SCOPE . '
            AND challenge_hash = UNHEX(?) AND telegram_customer = ? AND expires_at > ? AND confirmed = 0');
        $statement->execute([...$this->scope, hash('sha256', $challenge), $telegram, time()]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('No valid link request');
        }
    }

    public function redeem(string $web, string $browser, string $challenge): string
    {
        return Store::tx($this->pdo, function (PDO $pdo) use ($web, $browser, $challenge): string {
            $request = $pdo->prepare('SELECT telegram_customer FROM checkout_identity_request WHERE ' . self::SCOPE . '
                AND browser_hash = UNHEX(?) AND web_customer = ? AND challenge_hash = UNHEX(?) AND confirmed = 1
                AND expires_at > ? FOR UPDATE');
            $request->execute([...$this->scope, $browser, $web, hash('sha256', $challenge), time()]);
            $telegram = $request->fetchColumn();
            if ($telegram === false) {
                throw new DomainException('No approved link request in this browser session');
            }
            $pdo->prepare('INSERT INTO checkout_identity_link (tenant_id, channel, bot_id, web_customer, telegram_customer, linked_at)
                VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE linked_at = linked_at')
                ->execute([...$this->scope, $web, $telegram, time()]);
            if ($this->linkedCustomer($web) !== $telegram) {
                throw new DomainException('Account already linked');
            }
            $this->cancel($web, $browser);
            return $telegram;
        });
    }

    public function cancel(string $web, string $browser): void
    {
        $this->pdo->prepare('DELETE FROM checkout_identity_request WHERE ' . self::SCOPE . '
            AND browser_hash = UNHEX(?) AND web_customer = ?')->execute([...$this->scope, $browser, $web]);
    }

    public function disconnect(string $web, ?string $telegram = null): void
    {
        $scope = [...$this->scope, $web];
        $condition = ' WHERE ' . self::SCOPE . ' AND web_customer = ?';
        if ($telegram !== null) {
            $condition .= ' AND telegram_customer = ?';
            $scope[] = $telegram;
        }
        Store::tx($this->pdo, static function (PDO $pdo) use ($condition, $scope): void {
            $pdo->prepare('DELETE FROM checkout_identity_request' . $condition)->execute($scope);
            $pdo->prepare('DELETE FROM checkout_identity_link' . $condition)->execute($scope);
        });
    }
}
