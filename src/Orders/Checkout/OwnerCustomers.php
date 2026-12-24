<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

/**
 * Owner-side customer directory and per-customer operations for one storefront.
 * Every read and write is scoped by tenant; effects are audited in checkout_customer_action.
 */
final class OwnerCustomers
{
    public const KINDS = ['note', 'message', 'block', 'unblock', 'resend', 'bulk_message'];
    /** Seconds a sender keeps an unfinished recipient reserved before another retry may take it. */
    private const LEASE = 30;

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_customer_note (
                tenant_id BIGINT UNSIGNED NOT NULL, customer_id VARBINARY(128) NOT NULL,
                note VARCHAR(500) CHARACTER SET utf8mb4 NOT NULL, revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
                actor VARBINARY(64) NOT NULL, request_id BINARY(16) NOT NULL, updated_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, customer_id), UNIQUE KEY uq_customer_note_request (tenant_id, request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS checkout_customer_control (
                tenant_id BIGINT UNSIGNED NOT NULL, customer_id VARBINARY(128) NOT NULL,
                blocked TINYINT(1) NOT NULL DEFAULT 0, reason VARCHAR(300) CHARACTER SET utf8mb4 NOT NULL,
                revision BIGINT UNSIGNED NOT NULL DEFAULT 1, actor VARBINARY(64) NOT NULL,
                request_id BINARY(16) NOT NULL, updated_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, customer_id), UNIQUE KEY uq_customer_control_request (tenant_id, request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS checkout_customer_action (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
                request_id BINARY(16) NOT NULL, customer_id VARBINARY(128) NOT NULL,
                kind ENUM(\'note\',\'message\',\'block\',\'unblock\',\'resend\',\'bulk_message\') NOT NULL,
                actor VARBINARY(64) NOT NULL, state ENUM(\'done\',\'failed\',\'skipped\') NOT NULL,
                detail VARCHAR(1000) CHARACTER SET utf8mb4 NOT NULL,
                created_at BIGINT UNSIGNED NOT NULL,
                UNIQUE KEY uq_customer_action_once (tenant_id, request_id, customer_id, kind),
                KEY idx_customer_action_history (tenant_id, customer_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            'CREATE TABLE IF NOT EXISTS checkout_customer_review (
                tenant_id BIGINT UNSIGNED NOT NULL, request_id BINARY(16) NOT NULL,
                actor VARBINARY(64) NOT NULL, route VARCHAR(40) NOT NULL,
                customer_id VARBINARY(128) NOT NULL, kind VARCHAR(24) NOT NULL,
                draft TEXT NOT NULL, token_hash BINARY(32) NOT NULL, expires_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, request_id), KEY idx_customer_review_expiry (expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    /** True once this shop has any customer-shaped record to manage. */
    public static function exists(PDO $db, int $shop): bool
    {
        $parts = [];
        foreach (['checkout_draft', 'checkout_customer_wallet', 'checkout_subscription_snapshot',
            'checkout_customer_note', 'checkout_customer_control'] as $table) {
            $parts[] = 'SELECT customer_id FROM ' . $table . ' WHERE tenant_id=?';
        }
        $read = $db->prepare('SELECT 1 FROM (' . implode(' UNION ', $parts) . ') c LIMIT 1');
        $read->execute(array_fill(0, count($parts), $shop));
        return (bool) $read->fetchColumn();
    }

    /** @return list<array{customer:string,blocked:bool,balance:int,note:string,subscriptions:int}> */
    public static function search(PDO $db, int $shop, string $query, string $filter): array
    {
        $parts = [];
        foreach (['checkout_draft', 'checkout_customer_wallet', 'checkout_subscription_snapshot',
            'checkout_customer_note', 'checkout_customer_control'] as $table) {
            $parts[] = 'SELECT customer_id FROM ' . $table . ' WHERE tenant_id=?';
        }
        $sql = 'SELECT c.customer_id, COALESCE(w.balance_toman,0) AS balance,
                COALESCE(k.blocked,0) AS blocked, COALESCE(n.note,\'\') AS note,
                (SELECT COUNT(*) FROM checkout_subscription_snapshot s
                    WHERE s.tenant_id=? AND s.customer_id=c.customer_id) AS subscriptions
            FROM (' . implode(' UNION ', $parts) . ') c
            LEFT JOIN checkout_customer_wallet w ON w.tenant_id=? AND w.customer_id=c.customer_id
            LEFT JOIN checkout_customer_control k ON k.tenant_id=? AND k.customer_id=c.customer_id
            LEFT JOIN checkout_customer_note n ON n.tenant_id=? AND n.customer_id=c.customer_id
            WHERE 1=1';
        $args = [$shop, ...array_fill(0, count($parts), $shop), $shop, $shop, $shop];
        if ($filter === 'active') {
            $sql .= ' AND COALESCE(k.blocked,0)=0';
        } elseif ($filter === 'blocked') {
            $sql .= ' AND COALESCE(k.blocked,0)=1';
        }
        // Broadcasts always respect a block, even when the owner picks the whole directory.
        elseif ($filter === 'reachable') {
            $sql .= ' AND COALESCE(k.blocked,0)=0';
        }
        $needle = trim($query);
        if ($needle !== '') {
            if (strlen($needle) > 80) throw new InvalidArgumentException('Search query too long');
            $sql .= ' AND LOCATE(?, CAST(c.customer_id AS CHAR)) > 0';
            $args[] = $needle;
        }
        $sql .= ' ORDER BY COALESCE(k.blocked,0) ASC, CAST(c.customer_id AS CHAR) ASC LIMIT 21';
        $read = $db->prepare($sql);
        $read->execute($args);
        $rows = [];
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (count($rows) >= 20) break;
            $rows[] = ['customer' => (string) $row['customer_id'], 'blocked' => (bool) $row['blocked'],
                'balance' => (int) $row['balance'], 'note' => (string) $row['note'],
                'subscriptions' => (int) $row['subscriptions']];
        }
        return $rows;
    }

    public static function blocked(PDO $db, int $shop, string $customer): bool
    {
        try {
            $read = $db->prepare('SELECT blocked FROM checkout_customer_control WHERE tenant_id=? AND customer_id=?');
            $read->execute([$shop, $customer]);
            return (int) $read->fetchColumn() === 1;
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') throw $error;
            return false;
        }
    }

    public static function existsCustomer(PDO $db, int $shop, string $customer): bool
    {
        foreach (['checkout_draft', 'checkout_customer_wallet', 'checkout_subscription_snapshot',
            'checkout_customer_note', 'checkout_customer_control'] as $table) {
            $read = $db->prepare('SELECT 1 FROM ' . $table . ' WHERE tenant_id=? AND customer_id=? LIMIT 1');
            $read->execute([$shop, $customer]);
            if ($read->fetchColumn()) return true;
        }
        return false;
    }

    public static function detail(PDO $db, int $shop, string $customer): array
    {
        if (!self::existsCustomer($db, $shop, $customer)) throw new \DomainException('Unknown customer');
        $state = $db->prepare('SELECT blocked, reason, revision FROM checkout_customer_control
            WHERE tenant_id=? AND customer_id=?');
        $state->execute([$shop, $customer]);
        $control = $state->fetch(PDO::FETCH_ASSOC) ?: ['blocked' => 0, 'reason' => '', 'revision' => 0];
        $note = $db->prepare('SELECT note, revision, updated_at FROM checkout_customer_note
            WHERE tenant_id=? AND customer_id=?');
        $note->execute([$shop, $customer]);
        $memo = $note->fetch(PDO::FETCH_ASSOC) ?: ['note' => '', 'revision' => 0, 'updated_at' => null];
        $subs = $db->prepare('SELECT COUNT(*) FROM checkout_subscription_snapshot WHERE tenant_id=? AND customer_id=?');
        $subs->execute([$shop, $customer]);
        $orders = $db->prepare('SELECT COUNT(*) FROM checkout_draft WHERE tenant_id=? AND customer_id=?');
        $orders->execute([$shop, $customer]);
        return ['customer' => $customer, 'blocked' => (bool) $control['blocked'], 'reason' => (string) $control['reason'],
            'control_revision' => (int) $control['revision'], 'balance' => CustomerWallet::balance($db, $shop, $customer),
            'note' => (string) $memo['note'], 'note_revision' => (int) $memo['revision'],
            'note_updated_at' => $memo['updated_at'] === null ? null : (int) $memo['updated_at'],
            'subscriptions' => (int) $subs->fetchColumn(), 'orders' => (int) $orders->fetchColumn()];
    }

    /** @return list<array<string,mixed>> */
    public static function ledger(PDO $db, int $shop, string $customer): array
    {
        $read = $db->prepare('SELECT kind, reference_id, delta_toman, posted_at, LOWER(HEX(invoice_id)) AS invoice
            FROM checkout_customer_wallet_entry WHERE tenant_id=? AND customer_id=?
            ORDER BY posted_at DESC, kind ASC, reference_id DESC LIMIT 20');
        $read->execute([$shop, $customer]);
        return array_map(static fn (array $row): array => [
            'kind' => (string) $row['kind'], 'reference' => (string) $row['reference_id'],
            'delta' => (int) $row['delta_toman'], 'posted_at' => (int) $row['posted_at'],
            'invoice' => $row['invoice'] ?: null,
        ], $read->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string,mixed>> */
    public static function orders(PDO $db, int $shop, string $customer): array
    {
        $read = $db->prepare('SELECT LOWER(HEX(i.id)) AS invoice, d.operation_key, d.final_price, i.issued_at,
                f.state AS delivery, p.payment_id
            FROM checkout_seller_invoice i JOIN checkout_draft d ON d.id=i.draft_id
            LEFT JOIN checkout_seller_delivery f ON f.invoice_id=i.id
            LEFT JOIN checkout_seller_payment p ON p.invoice_id=i.id AND p.tenant_id=d.tenant_id
            WHERE d.tenant_id=? AND d.customer_id=? ORDER BY i.issued_at DESC, i.id DESC LIMIT 20');
        $read->execute([$shop, $customer]);
        return array_map(static fn (array $row): array => [
            'invoice' => (string) $row['invoice'], 'operation' => (string) $row['operation_key'],
            'price' => (int) $row['final_price'], 'issued_at' => (int) $row['issued_at'],
            'delivery' => (string) ($row['delivery'] ?? 'awaiting_payment'),
            'paid' => $row['payment_id'] !== null,
        ], $read->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string,mixed>> */
    public static function subscriptions(PDO $db, int $shop, string $customer): array
    {
        $read = $db->prepare('SELECT source, LOWER(HEX(service_id)) AS service, observed_at, observation
            FROM checkout_subscription_snapshot WHERE tenant_id=? AND customer_id=?
            ORDER BY observed_at IS NULL, observed_at DESC, first_seen DESC LIMIT 30');
        $read->execute([$shop, $customer]);
        return array_map(static function (array $row): array {
            $info = json_decode((string) $row['observation'], true);
            $info = is_array($info) ? $info : [];
            return ['source' => (string) $row['source'], 'service' => (string) $row['service'],
                'observed_at' => $row['observed_at'] === null ? null : (int) $row['observed_at'],
                'used_bytes' => isset($info['used_traffic']) && is_int($info['used_traffic']) ? $info['used_traffic'] : null,
                'limit_bytes' => isset($info['data_limit']) && is_int($info['data_limit']) ? $info['data_limit'] : null,
                'expire' => isset($info['expire']) && is_int($info['expire']) ? $info['expire'] : null,
                'status' => isset($info['status']) && is_string($info['status']) ? $info['status'] : ''];
        }, $read->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<array<string,mixed>> */
    public static function audit(PDO $db, int $shop, string $customer, int $limit = 20): array
    {
        $read = $db->prepare('SELECT LOWER(HEX(request_id)) AS request, kind, state, actor, detail, created_at
            FROM checkout_customer_action WHERE tenant_id=? AND customer_id=? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
        $read->execute([$shop, $customer]);
        return array_map(static fn (array $row): array => [
            'request' => (string) $row['request'], 'kind' => (string) $row['kind'], 'state' => (string) $row['state'],
            'actor' => (string) $row['actor'], 'detail' => (string) $row['detail'], 'at' => (int) $row['created_at'],
        ], $read->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function note(PDO $db, int $shop, string $customer, string $actor, string $request, string $note): array
    {
        $note = trim($note);
        if (mb_strlen($note) > 500) throw new InvalidArgumentException('Note too long');
        $read = $db->prepare('SELECT revision FROM checkout_customer_note WHERE tenant_id=? AND customer_id=? FOR UPDATE');
        $read->execute([$shop, $customer]);
        $revision = (int) ($read->fetchColumn() ?: 0) + 1;
        $db->prepare('INSERT INTO checkout_customer_note (tenant_id,customer_id,note,revision,actor,request_id,updated_at)
            VALUES (?,?,?,?,?,UNHEX(?),?)
            ON DUPLICATE KEY UPDATE note=VALUES(note),revision=VALUES(revision),actor=VALUES(actor),
                request_id=VALUES(request_id),updated_at=VALUES(updated_at)')
            ->execute([$shop, $customer, $note, $revision, $actor, $request, time()]);
        self::auditWrite($db, $shop, $request, $customer, 'note', $actor, 'done', 'یادداشت خصوصی ذخیره شد');
        return ['note' => $note, 'revision' => $revision];
    }

    public static function block(PDO $db, int $shop, string $customer, string $actor, string $request, bool $block, string $reason): array
    {
        $reason = trim($reason);
        if ($block && ($reason === '' || mb_strlen($reason) > 300)) throw new InvalidArgumentException('Block reason required');
        if (mb_strlen($reason) > 300) throw new InvalidArgumentException('Reason too long');
        $read = $db->prepare('SELECT revision FROM checkout_customer_control WHERE tenant_id=? AND customer_id=? FOR UPDATE');
        $read->execute([$shop, $customer]);
        $revision = (int) ($read->fetchColumn() ?: 0) + 1;
        $db->prepare('INSERT INTO checkout_customer_control (tenant_id,customer_id,blocked,reason,revision,actor,request_id,updated_at)
            VALUES (?,?,?,?,?,?,UNHEX(?),?)
            ON DUPLICATE KEY UPDATE blocked=VALUES(blocked),reason=VALUES(reason),revision=VALUES(revision),
                actor=VALUES(actor),request_id=VALUES(request_id),updated_at=VALUES(updated_at)')
            ->execute([$shop, $customer, $block ? 1 : 0, $reason, $revision, $actor, $request, time()]);
        self::auditWrite($db, $shop, $request, $customer, $block ? 'block' : 'unblock', $actor, 'done',
            $block ? 'دسترسی مشتری مسدود شد: ' . $reason : 'مسدودی مشتری برداشته شد');
        return ['blocked' => $block, 'reason' => $reason, 'revision' => $revision];
    }

    /** @return array{state:string,detail:string} */
    public static function deliver(callable $send, string $customer, string $body, string $kind): array
    {
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $customer)) {
            return ['state' => 'skipped', 'detail' => 'مشتری کانال تلگرام ندارد'];
        }
        try {
            $result = $send($customer, $body, $kind);
            $ok = $result === true || (is_array($result) && ($result['ok'] ?? false) === true);
            return ['state' => $ok ? 'done' : 'failed',
                'detail' => $ok ? ($kind === 'resend' ? 'لینک اشتراک دوباره ارسال شد' : 'پیام ارسال شد')
                    : ($kind === 'resend' ? 'ارسال دوباره ناموفق بود' : 'ارسال پیام ناموفق بود')];
        } catch (\Throwable) {
            return ['state' => 'failed', 'detail' => $kind === 'resend' ? 'ارسال دوباره ناموفق بود' : 'ارسال پیام ناموفق بود'];
        }
    }

    /** Atomically claims one in-progress delivery. A new request inserts a pending row. */
    public static function claim(PDO $db, int $shop, string $request, string $customer, string $kind, string $actor): void
    {
        if (!in_array($kind, self::KINDS, true) || !preg_match('/\A[a-f0-9]{32}\z/', $request)) {
            throw new InvalidArgumentException('Invalid audit entry');
        }
        $db->prepare('INSERT IGNORE INTO checkout_customer_action
            (tenant_id,request_id,customer_id,kind,actor,state,detail,created_at)
            VALUES (?,UNHEX(?),?,?,?,\'skipped\',\'pending\',?)')
            ->execute([$shop, $request, $customer, $kind, $actor, time()]);
    }

    /**
     * Atomically takes a short lease on one unfinished recipient before any Telegram send.
     * Only rows still waiting (pending) or whose sender lease expired are claimable, so a retried
     * request can finish interrupted work without sending to a delivered or failed customer again.
     */
    public static function begin(PDO $db, int $shop, string $request, string $customer, string $kind, ?int $now = null): bool
    {
        $now ??= time();
        $lease = 'sending:' . ($now + self::LEASE);
        $take = $db->prepare('UPDATE checkout_customer_action SET detail=?
            WHERE tenant_id=? AND request_id=UNHEX(?) AND customer_id=? AND kind=?
              AND state=\'skipped\' AND (detail=\'pending\' OR (detail LIKE \'sending:%\' AND CAST(SUBSTRING(detail,9) AS UNSIGNED)<=?))');
        $take->execute([$lease, $shop, $request, $customer, $kind, $now]);
        return $take->rowCount() === 1;
    }

    public static function finish(PDO $db, int $shop, string $request, string $customer, string $kind, string $state, string $detail): void
    {
        if (!in_array($state, ['done', 'failed', 'skipped'], true)) throw new InvalidArgumentException('Invalid delivery state');
        $db->prepare('UPDATE checkout_customer_action SET state=?, detail=? WHERE tenant_id=? AND request_id=UNHEX(?)
            AND customer_id=? AND kind=? AND state=\'skipped\' AND detail LIKE \'sending:%\'')
            ->execute([$state, mb_substr($detail, 0, 1000), $shop, $request, $customer, $kind]);
    }

    /** True while any recipient of this request has not reached a final state. */
    public static function pendingExists(PDO $db, int $shop, string $request): bool
    {
        $read = $db->prepare('SELECT 1 FROM checkout_customer_action WHERE tenant_id=? AND request_id=UNHEX(?)
            AND state=\'skipped\' AND (detail=\'pending\' OR detail LIKE \'sending:%\') LIMIT 1');
        $read->execute([$shop, $request]);
        return (bool) $read->fetchColumn();
    }

    /** @return list<array{customer:string,kind:string,state:string,detail:string}> audit rows for one request */
    public static function actions(PDO $db, int $shop, string $request): array
    {
        $read = $db->prepare('SELECT customer_id, kind, state, detail FROM checkout_customer_action
            WHERE tenant_id=? AND request_id=UNHEX(?) ORDER BY id ASC');
        $read->execute([$shop, $request]);
        $rows = [];
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = ['customer' => (string) $row['customer_id'], 'kind' => (string) $row['kind'],
                'state' => (string) $row['state'], 'detail' => (string) $row['detail']];
        }
        return $rows;
    }

    /** Default Telegram delivery over the seller bot token. Returns the raw API result array. */
    public static function transport(string $token): callable
    {
        return static function (string $chat, string $text, string $kind) use ($token): array {
            $client = new CurlRequest('https://api.telegram.org/bot' . $token . '/sendMessage');
            $client->redactUrl();
            $client->requireTlsVerification();
            $client->setTimeout(8);
            $client->setHeaders(['Content-Type: application/json']);
            $response = $client->post(json_encode(['chat_id' => (int) $chat, 'text' => $text,
                'link_preview_options' => ['is_disabled' => true]], JSON_THROW_ON_ERROR));
            $body = json_decode((string) ($response['body'] ?? ''), true);
            return is_array($body) ? $body : ['ok' => false];
        };
    }

    public static function ownsInvoice(PDO $db, int $shop, string $customer, string $invoice): bool
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $invoice)) return false;
        $read = $db->prepare('SELECT 1 FROM checkout_seller_invoice i JOIN checkout_draft d ON d.id=i.draft_id
            WHERE d.tenant_id=? AND d.customer_id=? AND i.id=UNHEX(?) LIMIT 1');
        $read->execute([$shop, $customer, $invoice]);
        return (bool) $read->fetchColumn();
    }

    /** First delivered subscription with an authorized link for resend, or null. */
    public static function resendLink(PDO $db, int $shop, string $customer, string $invoice): ?string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $invoice)) return null;
        return CheckoutInvoices::subscriptionUrl($db, $shop, $customer, $invoice);
    }

    /** @return list<string> numeric Telegram customers that can receive a broadcast */
    public static function audience(PDO $db, int $shop, string $filter, array $selected = []): array
    {
        $rows = self::search($db, $shop, '', $filter === 'active' ? 'active' : 'reachable');
        $ids = [];
        foreach ($rows as $row) {
            if ($selected !== [] && !in_array($row['customer'], $selected, true)) continue;
            if (preg_match('/\A[1-9][0-9]{0,15}\z/', $row['customer'])) $ids[] = $row['customer'];
        }
        return array_values(array_unique($ids));
    }

    private static function auditWrite(PDO $db, int $shop, string $request, string $customer, string $kind,
        string $actor, string $state, string $detail): void
    {
        if (!in_array($kind, self::KINDS, true) || !preg_match('/\A[a-f0-9]{32}\z/', $request)) {
            throw new InvalidArgumentException('Invalid audit entry');
        }
        $db->prepare('INSERT INTO checkout_customer_action
            (tenant_id,request_id,customer_id,kind,actor,state,detail,created_at)
            VALUES (?,UNHEX(?),?,?,?,?,?,?)')
            ->execute([$shop, $request, $customer, $kind, $actor, $state, mb_substr($detail, 0, 1000), time()]);
    }
}
