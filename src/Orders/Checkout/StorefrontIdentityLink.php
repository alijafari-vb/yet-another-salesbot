<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Api\Runtime\CustomerIdentityLink;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Api\Runtime\StorefrontTelegramAuth;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class StorefrontIdentityLink
{
    public const PREFIX = 'seller_';
    // The string '0' (0x30 in SQL) means that the web user did not preselect a Telegram ID.
    // Only the authenticated private approval may replace it with a real ID.

    private const SCOPE = 'tenant_id = ? AND channel = ? AND bot_id = ?';
    private readonly array $scope;

    public function __construct(private PDO $pdo, int $seller, string $channel, string $token)
    {
        $this->scope = [$seller, $channel, explode(':', $token, 2)[0]];
    }

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_identity_reminder (
                tenant_id BIGINT UNSIGNED NOT NULL, channel VARBINARY(64) NOT NULL,
                bot_id VARBINARY(32) NOT NULL, web_customer VARBINARY(68) NOT NULL,
                due_at BIGINT UNSIGNED NOT NULL, PRIMARY KEY (tenant_id,channel,bot_id,web_customer)
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_identity_audit (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
                channel VARBINARY(64) NOT NULL, bot_id VARBINARY(32) NOT NULL,
                web_customer VARBINARY(68) NOT NULL, telegram_customer VARBINARY(16) NOT NULL,
                operation VARBINARY(16) NOT NULL, history_digest BINARY(32), recorded_at BIGINT UNSIGNED NOT NULL,
                KEY audit_customer (tenant_id,web_customer)
            ) ENGINE=InnoDB',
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
            ...StorefrontTelegramAuth::schema(),
        ];
    }

    public function allowsLogin(string $web): bool
    {
        $q = $this->pdo->prepare('SELECT 1 FROM storefront_auth_grant WHERE ' . self::SCOPE . ' AND web_customer=?');
        $q->execute([...$this->scope, $web]);
        return (bool) $q->fetchColumn();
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

    /** Explicit opt-in, one in-app notice only. Visiting another shop must not consume it. */
    public function reminder(string $web, string $action): string
    {
        $scope = [...$this->scope, $web];
        $where = self::SCOPE . ' AND web_customer=?';
        if ($action === 'dismiss' || $this->linkedCustomer($web) !== null) {
            $this->pdo->prepare('DELETE FROM checkout_identity_reminder WHERE ' . $where)->execute($scope);
            return 'off';
        }
        if ($action === 'later') {
            $this->pdo->prepare('INSERT INTO checkout_identity_reminder
                (tenant_id,channel,bot_id,web_customer,due_at) VALUES (?,?,?,?,UNIX_TIMESTAMP()+86400)
                ON DUPLICATE KEY UPDATE due_at=due_at')->execute($scope);
            return 'scheduled';
        }
        // Only the tab that deleted the due row can display it.
        $consume = $this->pdo->prepare('DELETE FROM checkout_identity_reminder WHERE ' . $where . ' AND due_at<=UNIX_TIMESTAMP()');
        $consume->execute($scope);
        if ($consume->rowCount() === 1) {
            return 'due';
        }
        $pending = $this->pdo->prepare('SELECT 1 FROM checkout_identity_reminder WHERE ' . $where);
        $pending->execute($scope);
        return $pending->fetchColumn() ? 'scheduled' : 'off';
    }

    // Preserve legacy 0/1 (pending/approved sharing). -1/2 require explicit browser
    // consent and private bot approval for login and password reset as well.
    public function begin(string $web, string $browser, string $telegram, bool $authConsent = false): string
    {
        if ($this->linkedCustomer($web) !== null) {
            throw new DomainException('Disconnect the existing web link first');
        }
        $this->pdo->prepare('DELETE FROM checkout_identity_request WHERE expires_at <= ? ORDER BY expires_at LIMIT 50')
            ->execute([time()]);
        $challenge = bin2hex(random_bytes(24));
        $hash = hash('sha256', $challenge);
        $expires = time() + 300;
        $pending = $authConsent ? -1 : 0;
        $this->pdo->prepare('INSERT INTO checkout_identity_request
            (tenant_id, channel, bot_id, browser_hash, challenge_hash, web_customer, telegram_customer, expires_at, confirmed)
            VALUES (?, ?, ?, UNHEX(?), UNHEX(?), ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE challenge_hash = UNHEX(?), web_customer = ?, telegram_customer = ?, expires_at = ?, confirmed = ?')
            ->execute([...$this->scope, $browser, $hash, $web, $telegram, $expires, $pending, $hash, $web, $telegram, $expires, $pending]);
        return $challenge;
    }

    public function review(string $telegram, string $challenge): array
    {
        $statement = $this->pdo->prepare('SELECT confirmed FROM checkout_identity_request WHERE ' . self::SCOPE . '
            AND challenge_hash = UNHEX(?) AND telegram_customer IN (?, 0x30) AND expires_at > ?');
        $statement->execute([...$this->scope, hash('sha256', $challenge), $telegram, time()]);
        $confirmed = $statement->fetchColumn();
        if ($confirmed === false || $this->linkedCustomer($telegram) !== null) {
            throw new DomainException('No valid link request');
        }
        return ['matchCode' => CustomerIdentityLink::matchCode($challenge),
            'state' => (int) $confirmed > 0 ? 'approved' : 'pending',
            'authConsent' => (int) $confirmed === -1];
    }

    public function confirm(string $telegram, string $challenge, bool $privateBot = false): void
    {
        $statement = $this->pdo->prepare('UPDATE checkout_identity_request SET confirmed = IF(confirmed=-1,2,1), telegram_customer = ? WHERE ' . self::SCOPE . '
            AND challenge_hash = UNHEX(?) AND telegram_customer IN (?, 0x30) AND expires_at > ? AND confirmed IN (0, ?)
            AND NOT EXISTS (SELECT 1 FROM checkout_identity_link WHERE ' . self::SCOPE . ' AND telegram_customer = ?)');
        $statement->execute([$telegram, ...$this->scope, hash('sha256', $challenge), $telegram, time(), $privateBot ? -1 : 0,
            ...$this->scope, $telegram]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('No valid link request');
        }
    }

    public function approved(string $web, string $browser, string $challenge): bool
    {
        $statement = $this->pdo->prepare('SELECT confirmed FROM checkout_identity_request WHERE ' . self::SCOPE . '
            AND web_customer = ? AND browser_hash = UNHEX(?) AND challenge_hash = UNHEX(?) AND expires_at > ?');
        $statement->execute([...$this->scope, $web, $browser, hash('sha256', $challenge), time()]);
        $value = $statement->fetchColumn();
        if ($value === false) {
            throw new DomainException('Request expired or replaced');
        }
        return (int) $value > 0;
    }

    public function preview(string $web, string $browser, string $challenge): array
    {
        return Store::tx($this->pdo, fn () => $this->history($web, $browser, $challenge, false));
    }

    private function history(string $web, string $browser, string $challenge, bool $lock, bool $privateOnly = false): array
    {
        $request = $this->pdo->prepare('SELECT telegram_customer FROM checkout_identity_request WHERE ' . self::SCOPE . '
            AND browser_hash = UNHEX(?) AND web_customer = ? AND challenge_hash = UNHEX(?) AND confirmed >= ?
            AND expires_at > ? FOR UPDATE');
        $request->execute([...$this->scope, $browser, $web, hash('sha256', $challenge), $privateOnly ? 2 : 1, time()]);
        $telegram = $request->fetchColumn();
        if (!$telegram || $this->linkedCustomer($telegram) !== null || $this->linkedCustomer($web) !== null) {
            throw new DomainException('No eligible pair');
        }
        $first = LinkHistory::read($this->pdo, $this->scope[0], $web, $lock);
        $second = LinkHistory::read($this->pdo, $this->scope[0], $telegram, $lock);
        return ['telegramId' => $telegram, 'web' => $first['totals'], 'telegram' => $second['totals'],
            'digest' => hash('sha256', serialize([$this->scope, $web, $telegram, $browser, $challenge,
                $first['digest'], $second['digest']]))];
    }

    public function redeem(string $web, string $browser, string $challenge, string $digest, ?array $account = null): string
    {
        return Store::tx($this->pdo, function (PDO $pdo) use ($web, $browser, $challenge, $digest, $account): string {
            $current = $this->history($web, $browser, $challenge, true, $account !== null);
            if (!hash_equals($current['digest'], $digest)) {
                throw new DomainException('History changed');
            }
            $telegram = $current['telegramId'];
            $pdo->prepare('INSERT INTO checkout_identity_link (tenant_id, channel, bot_id, web_customer, telegram_customer, linked_at)
                VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE linked_at = linked_at')
                ->execute([...$this->scope, $web, $telegram, time()]);
            if ($this->linkedCustomer($web) !== $telegram) {
                throw new DomainException('Account already linked');
            }
            if ($account !== null) {
                $lock = $pdo->prepare('SELECT revision FROM storefront_account WHERE id=UNHEX(?) FOR UPDATE');
                $lock->execute([$account['id']]);
                if ((int) $lock->fetchColumn() !== $account['revision']
                    || StorefrontAccounts::customer($pdo, $this->scope[0], $account['id']) !== $web) {
                    throw new DomainException('Account changed');
                }
                $pdo->prepare('INSERT INTO storefront_auth_grant
                    (tenant_id,channel,bot_id,web_customer,telegram_customer,grant_id,account_id,granted_at)
                    VALUES (?,?,?,?,?,?,UNHEX(?),NOW(6))')->execute([...$this->scope, $web, $telegram, random_bytes(16), $account['id']]);
            }
            $this->reminder($web, 'dismiss');
            $pdo->prepare('INSERT INTO checkout_identity_audit
                (tenant_id,channel,bot_id,web_customer,telegram_customer,operation,history_digest,recorded_at)
                VALUES (?,?,?,?,?,?,UNHEX(?),?)')->execute([...$this->scope, $web, $telegram, 'link', $digest, time()]);
            $pdo->prepare('DELETE FROM checkout_identity_request WHERE ' . self::SCOPE . '
                AND (web_customer=? OR telegram_customer=?)')->execute([...$this->scope, $web, $telegram]);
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
        Store::tx($this->pdo, function (PDO $pdo) use ($condition, $scope, $web): void {
            $pair = $pdo->prepare('SELECT telegram_customer FROM checkout_identity_link' . $condition . ' FOR UPDATE');
            $pair->execute($scope);
            $linked = $pair->fetchColumn();
            if ($linked === false) {
                $pdo->prepare('DELETE FROM checkout_identity_request' . $condition)->execute($scope);
                return;
            }
            // Retain the known start of a legacy link before removing its only active row.
            $pdo->prepare('INSERT INTO checkout_identity_audit
                (tenant_id,channel,bot_id,web_customer,telegram_customer,operation,recorded_at)
                SELECT l.tenant_id,l.channel,l.bot_id,l.web_customer,l.telegram_customer,?,l.linked_at
                FROM checkout_identity_link l LEFT JOIN checkout_identity_audit a
                    ON a.tenant_id=l.tenant_id AND a.channel=l.channel AND a.bot_id=l.bot_id
                    AND a.web_customer=l.web_customer AND a.telegram_customer=l.telegram_customer AND a.operation=?
                WHERE l.tenant_id=? AND l.channel=? AND l.bot_id=? AND l.web_customer=? AND l.telegram_customer=?
                    AND a.id IS NULL')->execute(['link', 'link', ...$this->scope, $web, $linked]);
            // Invalidate consent for both sides, including a request in another browser.
            $pdo->prepare('DELETE FROM checkout_identity_request WHERE ' . self::SCOPE . '
                AND (web_customer=? OR telegram_customer=?)')->execute([...$this->scope, $web, $linked]);
            $pdo->prepare('INSERT INTO checkout_identity_audit
                (tenant_id,channel,bot_id,web_customer,telegram_customer,operation,recorded_at)
                SELECT tenant_id,channel,bot_id,web_customer,telegram_customer,?,? FROM checkout_identity_link'
                . $condition)->execute(['disconnect', time(), ...$scope]);
            $pdo->prepare('DELETE FROM checkout_identity_link' . $condition)->execute($scope);
        });
    }
}
