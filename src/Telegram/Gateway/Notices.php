<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Gateway;

use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class Notices
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_gateway_notice (
            channel VARBINARY(64) NOT NULL,
            notice_id VARBINARY(64) NOT NULL,
            tenant_id BIGINT UNSIGNED NOT NULL,
            chat_id BIGINT UNSIGNED NOT NULL,
            invoice_id BINARY(16) NULL,
            kind ENUM('welcome','purchase','renewal') NOT NULL,
            state ENUM('pending','sending','sent','review') NOT NULL DEFAULT 'pending',
            grant_token BINARY(16) NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            updated_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (channel,notice_id),
            KEY idx_gateway_notice_pending (channel,state,created_at),
            CONSTRAINT fk_gateway_notice_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
        ) ENGINE=InnoDB";
    }

    /** Called in the same transaction that issues the invoice. */
    public static function invoice(PDO $pdo, string $channel, int $seller, string $customer, string $invoice, bool $renewal, int $now): void
    {
        self::enqueue($pdo, $channel, $invoice, $seller, (int) $customer, $invoice, $renewal ? 'renewal' : 'purchase', $now);
    }

    public static function start(PDO $pdo, string $channel, int $seller, string $botId, int $chatId, int $updateId): void
    {
        Store::tx($pdo, static function (PDO $pdo) use ($channel, $seller, $botId, $chatId, $updateId): void {
            $now = time();
            $insert = $pdo->prepare('INSERT IGNORE INTO seller_bot_updates (bot_id,update_id,received_at) VALUES (?,?,?)');
            $insert->execute([$botId, $updateId, $now]);
            if ($insert->rowCount() === 1) {
                self::enqueue($pdo, $channel, "start:$updateId", $seller, $chatId, null, 'welcome', $now);
            }
        });
    }

    /** Receipt photos remain in the core. Resolve the active owner again when claiming. */
    public static function pendingReceipts(PDO $db, int $shop): array
    {
        $q = $db->prepare("SELECT CONCAT('receipt:',LOWER(HEX(receipt_id))) FROM checkout_card_receipt
            WHERE tenant_id=? AND state='pending' AND notice_state='pending' ORDER BY submitted_at LIMIT 20");
        $q->execute([$shop]);
        return $q->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function claimReceipt(PDO $db, int $shop, string $id, int $owner): ?array
    {
        $claim = bin2hex(random_bytes(16));
        $q = $db->prepare("UPDATE checkout_card_receipt SET notice_state='sending',notice_token=UNHEX(?)
            WHERE tenant_id=? AND receipt_id=UNHEX(?) AND state='pending' AND notice_state='pending'");
        $q->execute([$claim, $shop, substr($id, 8)]);
        return $q->rowCount() === 1 ? ['claim' => $claim, 'chatId' => $owner, 'kind' => 'receipt'] : null;
    }

    public static function pending(PDO $pdo, string $channel, int $seller): array
    {
        $stmt = $pdo->prepare("SELECT n.notice_id FROM checkout_gateway_notice AS n
            LEFT JOIN checkout_seller_delivery AS j ON j.invoice_id = n.invoice_id
            WHERE n.channel = ? AND n.tenant_id = ? AND n.state = 'pending'
            AND (n.invoice_id IS NULL OR j.state = 'delivered')
            ORDER BY n.created_at, n.notice_id LIMIT 20");
        $stmt->execute([$channel, $seller]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function claim(PDO $pdo, string $channel, int $seller, string $id): ?array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($channel, $seller, $id): ?array {
            $claim = bin2hex(random_bytes(16));
            $write = $pdo->prepare("UPDATE checkout_gateway_notice AS n
                SET state = 'sending', grant_token = UNHEX(?), updated_at = ?
                WHERE n.channel = ? AND n.notice_id = ? AND n.tenant_id = ? AND n.state = 'pending'
                AND (n.invoice_id IS NULL OR EXISTS (SELECT 1 FROM checkout_seller_delivery AS j
                    WHERE j.invoice_id = n.invoice_id AND j.state = 'delivered'))");
            $write->execute([$claim, time(), $channel, $id, $seller]);
            if ($write->rowCount() !== 1) {
                return null;
            }
            $read = $pdo->prepare('SELECT chat_id,kind FROM checkout_gateway_notice WHERE channel = ? AND notice_id = ?');
            $read->execute([$channel, $id]);
            $record = $read->fetch(PDO::FETCH_ASSOC);
            return ['claim' => $claim, 'chatId' => (int) $record['chat_id'], 'kind' => $record['kind']];
        });
    }

    public static function ack(PDO $pdo, string $channel, int $seller, string $id, string $grant, string $outcome): bool
    {
        if (str_starts_with($id, 'receipt:')) {
            $stmt = $pdo->prepare("UPDATE checkout_card_receipt SET notice_state=?,notice_token=NULL
                WHERE tenant_id=? AND receipt_id=UNHEX(?) AND notice_state='sending' AND notice_token=UNHEX(?)");
            $stmt->execute([$outcome, $seller, substr($id, 8), $grant]);
            return $stmt->rowCount() === 1;
        }
        $stmt = $pdo->prepare("UPDATE checkout_gateway_notice SET state = ?, updated_at = ?
            WHERE channel = ? AND notice_id = ? AND tenant_id = ? AND state = 'sending' AND grant_token = UNHEX(?)");
        $stmt->execute([$outcome, time(), $channel, $id, $seller, $grant]);
        return $stmt->rowCount() === 1;
    }

    private static function enqueue(PDO $pdo, string $channel, string $id, int $seller, int $chat, ?string $invoice, string $kind, int $now): void
    {
        $pdo->prepare('INSERT INTO checkout_gateway_notice (channel,notice_id,tenant_id,chat_id,invoice_id,kind,created_at,updated_at)
            VALUES (?,?,?,?,UNHEX(?),?,?,?)')->execute([$channel, $id, $seller, $chat, $invoice, $kind, $now, $now]);
    }
}
