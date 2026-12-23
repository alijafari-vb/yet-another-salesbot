<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

/** A record-sharing link alone never grants access to the browser account. */
final class StorefrontTelegramAuth
{
    private const SCOPE = 'tenant_id=? AND channel=? AND bot_id=?';
    private readonly array $scope;

    public function __construct(private PDO $db, string $channel, private array $config)
    {
        $this->scope = [$config['sellerId'], $channel, explode(':', $config['botToken'], 2)[0]];
    }

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS storefront_auth_grant (
                grant_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
                channel VARBINARY(64) NOT NULL, bot_id VARBINARY(32) NOT NULL,
                web_customer VARBINARY(68) NOT NULL, telegram_customer VARBINARY(16) NOT NULL,
                account_id BINARY(16) NOT NULL, granted_at DATETIME(6) NOT NULL,
                UNIQUE KEY owner (tenant_id,channel,bot_id,account_id),
                UNIQUE KEY sender (tenant_id,channel,bot_id,telegram_customer),
                FOREIGN KEY (tenant_id,channel,bot_id,web_customer)
                    REFERENCES checkout_identity_link(tenant_id,channel,bot_id,web_customer) ON DELETE CASCADE
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS storefront_auth_request (
                challenge_hash BINARY(32) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
                channel VARBINARY(64) NOT NULL, bot_id VARBINARY(32) NOT NULL,
                browser_hash BINARY(32) NOT NULL, purpose VARBINARY(8) NOT NULL,
                started_at DATETIME(6) NOT NULL, expires_at BIGINT UNSIGNED NOT NULL,
                sender VARBINARY(16), grant_id BINARY(16), revision BIGINT UNSIGNED,
                approved TINYINT NOT NULL DEFAULT 0, INDEX (expires_at)
            ) ENGINE=InnoDB',
        ];
    }

    public static function validGrant(PDO $db, array $account): bool
    {
        $q = $db->prepare('SELECT 1 FROM storefront_auth_grant WHERE grant_id=UNHEX(?) AND account_id=UNHEX(?)');
        $q->execute([$account['grant'], $account['id']]);
        return (bool) $q->fetchColumn();
    }

    public static function describe(array $pending, array $config): array
    {
        $challenge = $pending['challenge'];
        return ['purpose' => $pending['purpose'], 'challenge' => $challenge,
            'device' => CustomerIdentityLink::matchCode($challenge),
            'expiresIn' => max(0, $pending['until'] - time()),
            'url' => 'https://t.me/' . explode('/', $config['identityApp'])[0] . '?start=seller_' . $challenge];
    }

    public function begin(string $purpose): array
    {
        StorefrontAccounts::limitClient('tg:', $this->db, 20);
        $this->db->exec('DELETE FROM storefront_auth_request WHERE expires_at<=UNIX_TIMESTAMP() LIMIT 50');
        $challenge = bin2hex(random_bytes(24));
        $until = time() + 180;
        $this->db->prepare('INSERT INTO storefront_auth_request
            (tenant_id,channel,bot_id,challenge_hash,browser_hash,purpose,started_at,expires_at)
            VALUES (?,?,?,UNHEX(?),UNHEX(?),?,NOW(6),?)')->execute([...$this->scope,
                hash('sha256', $challenge), hash('sha256', session_id()), $purpose, $until]);
        return compact('purpose', 'challenge', 'until') + ['bot' => $this->scope[2]];
    }

    private function request(string $challenge): ?array
    {
        $q = $this->db->prepare('SELECT *, HEX(grant_id) AS grant_hex FROM storefront_auth_request WHERE '
            . self::SCOPE . ' AND challenge_hash=UNHEX(?) AND expires_at>UNIX_TIMESTAMP() FOR UPDATE');
        $q->execute([...$this->scope, hash('sha256', $challenge)]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // Both a derived web identity and a migrated identity must still resolve to the original owner.
    private function owner(array $request, string $sender): ?array
    {
        $q = $this->db->prepare('SELECT HEX(g.grant_id) AS grant_hex, LOWER(HEX(a.id)) AS id,
            a.login_key AS username, a.revision, g.web_customer FROM storefront_auth_grant g
            JOIN storefront_account a ON a.id=g.account_id
            JOIN checkout_identity_link l USING (tenant_id,channel,bot_id,web_customer,telegram_customer)
            LEFT JOIN storefront_shop_password p ON p.tenant_id=g.tenant_id AND p.account_id=g.account_id
            WHERE g.tenant_id=? AND g.channel=? AND g.bot_id=? AND g.telegram_customer=?
            AND g.granted_at<=? AND (p.changed_at IS NULL OR p.changed_at<=?) FOR UPDATE');
        $q->execute([...$this->scope, $sender, $request['started_at'], $request['started_at']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['web_customer'] !== StorefrontAccounts::customer($this->db, $this->scope[0], $row['id'])) {
            return null;
        }
        return ['id' => $row['id'], 'revision' => (int) $row['revision'], 'username' => $row['username'],
            'grant' => $row['grant_hex']];
    }

    private function verified(array $request): array
    {
        $account = $this->owner($request, $request['sender']);
        if (!$account || (int) $request['expires_at'] <= time() || $account['grant'] !== $request['grant_hex'] || $account['revision'] !== (int) $request['revision']) {
            throw new DomainException('Authorization changed');
        }
        return $account;
    }

    /** Called only by the authenticated private bot handler. Start binds but never approves. */
    public function bot(string $sender, string $challenge, bool $approve): ?string
    {
        return Store::tx($this->db, function () use ($sender, $challenge, $approve): ?string {
            $r = $this->request($challenge);
            if (!$r) {
                return null;
            }
            if ($r['approved'] || ($r['sender'] !== null && $r['sender'] !== $sender)) {
                throw new DomainException('Already claimed');
            }
            if ($approve) {
                if ($r['sender'] === null) {
                    throw new DomainException('Start first');
                }
                if ($r['grant_id'] !== null) {
                    $this->verified($r);
                }
                $this->db->prepare('UPDATE storefront_auth_request SET approved=1 WHERE challenge_hash=?')
                    ->execute([$r['challenge_hash']]);
            } elseif ($r['sender'] === null) {
                $owner = $this->owner($r, $sender);
                $this->db->prepare('UPDATE storefront_auth_request SET sender=?,grant_id=UNHEX(?),revision=?
                    WHERE challenge_hash=?')->execute([$sender, $owner['grant'] ?? null, $owner['revision'] ?? null, $r['challenge_hash']]);
            }
            return $r['purpose'];
        });
    }

    public function finish(string $action, array $input): array
    {
        $hash = null;
        if ($action === 'tg-reset') {
            StorefrontAccounts::limitClient('tg-reset:', $this->db, 10);
            $hash = StorefrontAccounts::replacement($input['password']);
        }
        return Store::tx($this->db, function () use ($action, $input, $hash): array {
            $r = $this->request($input['challenge']);
            if (!$r || $r['purpose'] !== $input['purpose'] || !hash_equals($r['browser_hash'], hash('sha256', session_id(), true))) {
                throw new DomainException('Invalid browser request');
            }
            if ($action === 'tg-cancel') {
                $result = ['state' => 'cancelled'];
            } elseif (!$r['approved']) {
                if ($hash !== null) {
                    throw new DomainException('Approval required');
                }
                return ['state' => 'pending'];
            } elseif ($r['grant_id'] === null) {
                $result = ['state' => 'unlinked'];
            } else {
                $account = $this->verified($r);
                if ($r['purpose'] === 'login') {
                    $result = ['state' => 'authenticated', 'account' => $account];
                } elseif ($hash === null) {
                    return ['state' => 'approved'];
                } else {
                    StorefrontAccounts::replacePassword($this->db, $account, $this->scope[0], $hash);
                    $result = ['authenticated' => false];
                }
            }
            $this->db->prepare('DELETE FROM storefront_auth_request WHERE challenge_hash=?')->execute([$r['challenge_hash']]);
            return $result;
        });
    }
}
