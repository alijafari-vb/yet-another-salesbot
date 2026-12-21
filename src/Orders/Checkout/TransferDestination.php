<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Wallet\Balance\ResellerCredit;
use PDO;

/** Only the trusted primary bot may complete a change requested in the seller store. */
final class TransferDestination
{
    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_card_policy (
                tenant_id BIGINT UNSIGNED NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                destination VARBINARY(16) NOT NULL, holder VARCHAR(80) CHARACTER SET utf8mb4 NOT NULL,
                actor VARBINARY(64) NOT NULL, changed_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id,revision)
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_card_binding (
                invoice_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id),
                FOREIGN KEY (tenant_id,revision) REFERENCES checkout_card_policy(tenant_id,revision)
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_card_change (
                tenant_id BIGINT UNSIGNED PRIMARY KEY, owner_id BIGINT UNSIGNED NOT NULL,
                scope_hash BINARY(32) NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                token_hash BINARY(32) NOT NULL UNIQUE, expires_at BIGINT UNSIGNED NOT NULL,
                destination VARBINARY(16) NOT NULL, holder VARCHAR(80) CHARACTER SET utf8mb4 NOT NULL,
                previewed TINYINT NOT NULL DEFAULT 0, KEY expiry (expires_at)
            ) ENGINE=InnoDB',
        ];
    }

    public static function purge(PDO $db): void
    {
        try {
            $db->prepare('DELETE FROM checkout_card_change WHERE expires_at<=? ORDER BY expires_at LIMIT 100')
                ->execute([time()]);
        } catch (\PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
        }
    }

    /** Serialize first use, rotation and issuance on the existing destination. */
    private static function current(PDO $db, int $shop): array
    {
        $read = $db->prepare('SELECT c.destination,c.registered_by,c.registered_at,h.holder
            FROM checkout_transfer_card c JOIN checkout_transfer_holder h ON h.tenant_id=c.tenant_id
            WHERE c.tenant_id=? FOR UPDATE');
        $read->execute([$shop]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException();
        $read = $db->prepare('SELECT * FROM checkout_card_policy WHERE tenant_id=? ORDER BY revision DESC LIMIT 1 FOR UPDATE');
        $read->execute([$shop]);
        $current = $read->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            $db->prepare('INSERT INTO checkout_card_policy (tenant_id,revision,destination,holder,actor,changed_at)
                VALUES (?,0,?,?,?,?)')->execute([$shop,$row['destination'],$row['holder'],$row['registered_by'],$row['registered_at']]);
            return $row + ['revision' => 0];
        }
        if ($current['destination'] !== $row['destination'] || $current['holder'] !== $row['holder']) throw new DomainException();
        return $current;
    }

    public static function bind(PDO $db, int $shop, string $invoice): void
    {
        $current = self::current($db, $shop);
        $db->prepare('INSERT INTO checkout_card_binding (invoice_id,tenant_id,revision) VALUES (UNHEX(?),?,?)')
            ->execute([$invoice,$shop,$current['revision']]);
    }

    /** Unversioned invoices predate rotation. They always use the initial pair, never the latest. */
    public static function forInvoice(PDO $db, int $shop, string $invoice): ?array
    {
        $read = $db->prepare('SELECT COALESCE(p.destination,c.destination) AS destination, COALESCE(p.holder,h.holder) AS holder
            FROM checkout_seller_invoice i JOIN checkout_draft d ON d.id=i.draft_id
            JOIN checkout_transfer_card c ON c.tenant_id=d.tenant_id
            JOIN checkout_transfer_holder h ON h.tenant_id=c.tenant_id
            LEFT JOIN checkout_card_binding b ON b.invoice_id=i.id AND b.tenant_id=d.tenant_id
            LEFT JOIN checkout_card_policy p ON p.tenant_id=d.tenant_id AND p.revision=COALESCE(b.revision,0)
            WHERE d.tenant_id=? AND i.id=UNHEX(?)');
        $read->execute([$shop,$invoice]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function authorize(PDO $db, string $name, array $channel, int $actor): string
    {
        if (!CheckoutChannels::directSupport($channel) || $channel['registrationOwner'] !== $actor) throw new DomainException();
        $read = $db->prepare('SELECT agent,expire,User_Status FROM user WHERE id=? FOR UPDATE');
        $read->execute([$actor]);
        $user = $read->fetch(PDO::FETCH_ASSOC);
        if (!$user || !isset(ResellerCredit::LEVELS[$user['agent']]) || strtolower($user['User_Status']) === 'block'
            || ($user['expire'] !== null && (int) $user['expire'] <= time())
            || SellerBotRegistry::status($db, $name, $channel, true) !== 'active') throw new DomainException();
        $member = SellerMembership::tenant($db, $channel['sellerId'], true);
        if ($member && $member['status'] !== 'active') throw new DomainException();
        return hash('sha256', json_encode([$name,$channel['botToken'],$channel['webhookSecret'],$actor], JSON_THROW_ON_ERROR), true);
    }

    public static function request(PDO $db, string $name, array $channel, int $actor, string $card, string $holder): array
    {
        $holder = SellerTransfer::validate($card, $holder);
        return Store::tx($db, static function () use ($db,$name,$channel,$actor,$card,$holder): array {
            $scope = self::authorize($db, $name, $channel, $actor);
            $shop = $channel['sellerId'];
            $current = self::current($db, $shop);
            if ($current['destination'] === $card && $current['holder'] === $holder) throw new DomainException();
            $token = bin2hex(random_bytes(16));
            $db->prepare('DELETE FROM checkout_card_change WHERE tenant_id=?')->execute([$shop]);
            $db->prepare('INSERT INTO checkout_card_change
                (tenant_id,owner_id,scope_hash,revision,token_hash,expires_at,destination,holder) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$shop,$actor,$scope,$current['revision'],hash('sha256',$token,true),time()+300,$card,$holder]);
            return ['command' => '/verifycard ' . $token];
        });
    }

    public static function respond(PDO $db, array $channels, int $actor, string $op, string $token): array
    {
        $hash = hash('sha256', $token, true);
        $find = $db->prepare('SELECT tenant_id FROM checkout_card_change WHERE owner_id=? AND token_hash=?');
        $find->execute([$actor,$hash]);
        $shop = (int) $find->fetchColumn();
        foreach ($channels as $name => $channel) {
            if ($channel['sellerId'] !== $shop || !CheckoutChannels::directSupport($channel)) continue;
            return Store::tx($db, static function () use ($db,$shop,$name,$channel,$actor,$op,$hash): array {
                $scope = self::authorize($db, $name, $channel, $actor);
                $current = self::current($db, $shop);
                $read = $db->prepare('SELECT * FROM checkout_card_change WHERE tenant_id=? AND owner_id=? AND token_hash=? FOR UPDATE');
                $read->execute([$shop,$actor,$hash]);
                $request = $read->fetch(PDO::FETCH_ASSOC);
                if (!$request || $request['expires_at'] <= time() || $request['scope_hash'] !== $scope
                    || (int) $request['revision'] !== (int) $current['revision']) throw new DomainException();
                $card = $request['destination'];
                $holder = $request['holder'];
                if ($op === 'preview') {
                    $nonce = bin2hex(random_bytes(16));
                    $db->prepare('UPDATE checkout_card_change SET previewed=1,token_hash=? WHERE tenant_id=?')
                        ->execute([hash('sha256',$nonce,true),$shop]);
                    $bot = explode('/', $channel['identityApp'])[0];
                    return ["تغییر کارت فروشگاه @$bot\nکارت فعلی با پایان " . substr($current['destination'],-4)
                        . "\nکارت جدید\n$card\nبه نام $holder\nفقط برای فاکتورهای جدید. اگر درخواست شما نیست، لغو کنید.",
                        ['inline_keyboard' => [[['text' => 'تأیید تغییر کارت', 'callback_data' => 'ys:cardyes:' . $nonce],
                            ['text' => 'لغو', 'callback_data' => 'ys:cardno:' . $nonce]]]]];
                }
                if (!$request['previewed']) throw new DomainException();
                $db->prepare('DELETE FROM checkout_card_change WHERE tenant_id=?')->execute([$shop]);
                if ($op === 'cardno') return ['تغییر کارت لغو شد.', null];
                if ($op !== 'cardyes') throw new DomainException();
                $owner = 'tg/' . $actor;
                $now = time();
                $db->prepare('INSERT INTO checkout_card_policy (tenant_id,revision,destination,holder,actor,changed_at)
                    VALUES (?,?,?,?,?,?)')->execute([$shop,$current['revision']+1,$card,$holder,$owner,$now]);
                $db->prepare('UPDATE checkout_transfer_card SET destination=?,registered_by=?,registered_at=? WHERE tenant_id=?')
                    ->execute([$card,$owner,$now,$shop]);
                $db->prepare('UPDATE checkout_transfer_holder SET holder=?,recorded_by=?,recorded_at=? WHERE tenant_id=?')
                    ->execute([$holder,$owner,$now,$shop]);
                return ['کارت فاکتورهای جدید تغییر کرد. مقصد فاکتورهای قبلی محفوظ است.', null];
            });
        }
        throw new DomainException();
    }
}
