<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class SellerTransfer
{
    public static function pending(PDO $db, int $shop): int
    {
        $q = $db->prepare("SELECT COUNT(*) FROM checkout_card_receipt WHERE tenant_id=? AND state='pending'");
        $q->execute([$shop]);
        return (int) $q->fetchColumn();
    }

    public static function card(PDO $db, int $shop): ?string
    {
        $query = $db->prepare('SELECT destination FROM checkout_transfer_card WHERE tenant_id=?');
        $query->execute([$shop]);
        return $query->fetchColumn() ?: null;
    }

    public static function holder(PDO $db, int $shop): ?string
    {
        $query = $db->prepare('SELECT holder FROM checkout_transfer_holder WHERE tenant_id=?');
        $query->execute([$shop]);
        return $query->fetchColumn() ?: null;
    }

    /** Initial activation only. Never silently redirect payments on outstanding invoices. */
    public static function register(PDO $db, int $shop, string $owner, string $card, ?string $holder = null): void
    {
        if (!preg_match('/\A[0-9]{16}\z/', $card) || strlen(count_chars($card, 3)) < 2) throw new DomainException();
        if ($holder !== null) {
            $holder = preg_replace('/ +/', ' ', trim($holder, ' '));
            if (!preg_match('/\A(?=.{2,80}\z)\p{L}[\p{L}\p{Mn}]*(?:[ \x{200C}-]\p{L}[\p{L}\p{Mn}]*)*\z/u', $holder)) {
                throw new DomainException();
            }
        }
        $sum = 0;
        foreach (str_split($card) as $index => $digit) {
            $value = (int) $digit * ($index % 2 === 0 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }
        if ($sum % 10 !== 0) throw new DomainException();
        $work = static function () use ($db, $shop, $owner, $card, $holder): void {
            $member = SellerMembership::tenant($db, $shop, true);
            if ($member && $member['status'] !== 'active') throw new DomainException();
            $db->prepare('INSERT INTO checkout_transfer_card (tenant_id,destination,registered_by,registered_at)
                VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE registered_at=registered_at')
                ->execute([$shop, $card, $owner, time()]);
            if (self::card($db, $shop) !== $card) throw new DomainException();
            if ($holder !== null) {
                $db->prepare('INSERT INTO checkout_transfer_holder (tenant_id,holder,recorded_by,recorded_at)
                    VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE recorded_at=recorded_at')
                    ->execute([$shop, $holder, $owner, time()]);
                if (self::holder($db, $shop) !== $holder) throw new DomainException();
            }
        };
        if ($db->inTransaction()) $work();
        else Store::tx($db, $work);
    }

    public static function instructions(PDO $db, array $channel, ?string &$card = null, ?string &$holder = null): ?string
    {
        if (empty($channel['manualCardOnly'])) return $channel['paymentInstructions'] ?? null;
        $card = self::card($db, $channel['sellerId']);
        $holder = $card && CheckoutChannels::directSupport($channel) ? self::holder($db, $channel['sellerId']) : null;
        return "فقط کارت‌به‌کارت با تأیید دستی نماینده\n"
            . ($card ? "شماره کارت نماینده\n" . $card
                    . ($holder ? "\nبه نام " . $holder . "\nنام را در برنامه بانک تطبیق دهید." : '')
                    . "\nپس از واریز، عکس رسید را در همین سفارش بفرستید. دوباره پرداخت نکنید."
                : 'شماره کارت ثبت نشده است. واریز نکنید و با نماینده تماس بگیرید.');
    }

    public static function status(PDO $db, int $shop, string $invoice): ?string
    {
        $q = $db->prepare('SELECT state FROM checkout_card_receipt WHERE tenant_id=? AND invoice_id=UNHEX(?)');
        $q->execute([$shop, $invoice]);
        return $q->fetchColumn() ?: null;
    }

    /** The original buyer is resolved through the same account linkage as invoice details. */
    public static function upload(PDO $db, int $shop, string $customer, ?string $linked, string $invoice, string $encoded): void
    {
        $bytes = base64_decode($encoded, true);
        $image = $bytes && strlen($bytes) <= 1048576 ? @getimagesizefromstring($bytes) : false;
        if (!$image || !in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $image[0] * $image[1] > 12000000 || !preg_match('/\A[a-f0-9]{32}\z/', $invoice)) throw new DomainException();
        $work = static function () use ($db, $shop, $customer, $linked, $invoice, $bytes): void {
            $q = $db->prepare("SELECT i.id FROM checkout_seller_invoice i JOIN checkout_draft d ON d.id=i.draft_id
                JOIN checkout_seller_delivery s ON s.invoice_id=i.id
                WHERE i.id=UNHEX(?) AND d.tenant_id=? AND d.customer_id IN (?,?) AND d.expired_at IS NULL
                AND d.expires_at>? AND s.state='awaiting_payment' FOR UPDATE");
            $q->execute([$invoice, $shop, $customer, $linked, time()]);
            if (!$q->fetchColumn() || !self::card($db, $shop)) throw new DomainException();
            $existing = $db->prepare('SELECT state,photo_hash FROM checkout_card_receipt WHERE invoice_id=UNHEX(?) FOR UPDATE');
            $existing->execute([$invoice]);
            $previous = $existing->fetch(PDO::FETCH_ASSOC);
            $hash = hash('sha256', $bytes, true);
            if ($previous && $previous['state'] !== 'rejected') {
                if ($previous['state'] === 'pending' && $previous['photo_hash'] === $hash) return;
                throw new DomainException();
            }
            $id = random_bytes(16);
            $db->prepare("INSERT INTO checkout_card_receipt
                (invoice_id,tenant_id,receipt_id,photo,photo_hash,state,submitted_at)
                VALUES (UNHEX(?),?,?,?,?,'pending',?) ON DUPLICATE KEY UPDATE receipt_id=?,photo=?,photo_hash=?,
                state='pending',submitted_at=?,reviewed_at=NULL,reviewed_by=NULL,notice_state='pending',notice_token=NULL")
                ->execute([$invoice, $shop, $id, $bytes, $hash, time(), $id, $bytes, $hash, time()]);
        };
        if ($db->inTransaction()) $work();
        else Store::tx($db, $work);
    }

    public static function owner(PDO $db, int $shop, string $actor, string $action, array $data): array
    {
        $work = static function () use ($db, $shop, $actor, $action, $data): array {
            $member = SellerMembership::tenant($db, $shop, true);
            if ($member && $member['status'] !== 'active') throw new DomainException();
            if ($action === 'inbox') {
                $q = $db->prepare("SELECT LOWER(HEX(r.receipt_id)) AS receipt, LOWER(HEX(r.invoice_id)) AS invoice,
                    d.final_price AS amount, d.expires_at AS expires,
                    (d.expired_at IS NOT NULL OR d.expires_at <= ?) AS is_expired FROM checkout_card_receipt r
                    JOIN checkout_seller_invoice i ON i.id=r.invoice_id JOIN checkout_draft d ON d.id=i.draft_id
                    WHERE r.tenant_id=? AND r.state='pending' ORDER BY is_expired, d.expires_at, r.submitted_at, r.receipt_id LIMIT 30");
                $q->execute([time(), $shop]);
                return ['items' => $q->fetchAll(PDO::FETCH_ASSOC), 'last4' => substr(self::card($db, $shop) ?? '', -4)];
            }
            $id = $data['receipt'] ?? null;
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new DomainException();
            if ($action === 'photo') {
                $q = $db->prepare("SELECT r.photo, d.expires_at, d.expired_at FROM checkout_card_receipt r
                    JOIN checkout_seller_invoice i ON i.id=r.invoice_id JOIN checkout_draft d ON d.id=i.draft_id
                    WHERE r.tenant_id=? AND r.receipt_id=UNHEX(?) AND r.state='pending'");
                $q->execute([$shop, $id]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                if (empty($row['photo'])) throw new DomainException();
                return ['photo' => base64_encode($row['photo']), 'type' => getimagesizefromstring($row['photo'])['mime'],
                    'expired' => $row['expired_at'] !== null || (int) $row['expires_at'] <= time()];
            }
            $q = $db->prepare('SELECT LOWER(HEX(i.id)) AS invoice,r.state FROM checkout_card_receipt r
                JOIN checkout_seller_invoice i ON i.id=r.invoice_id WHERE r.tenant_id=? AND r.receipt_id=UNHEX(?) FOR UPDATE');
            $q->execute([$shop, $id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException();
            if ($action === 'reject') {
                if ($row['state'] === 'approved') throw new DomainException();
                $state = 'rejected';
            } elseif ($action === 'approve' && $row['state'] !== 'rejected') {
                $amount = $data['amount'] ?? null;
                $code = $data['tracking'] ?? null;
                if (!is_string($amount) || !preg_match('/\A[1-9][0-9]{0,17}\z/', $amount)
                    || !is_string($code) || !preg_match('/\A[0-9]{6,32}\z/', $code) || trim($code, '0') === '') throw new DomainException();
                $result = CheckoutInvoices::recordVerifiedPayment($db, $shop, $row['invoice'], 'card/' . ltrim($code, '0'), (int) $amount);
                if (in_array($result, ['not_found', 'conflict'], true)) throw new DomainException();
                $state = 'approved';
            } else throw new DomainException();
            $db->prepare("UPDATE checkout_card_receipt SET state=?, reviewed_by=?, reviewed_at=?,photo=NULL
                WHERE receipt_id=UNHEX(?) AND state='pending'")->execute([$state, $actor, time(), $id]);
            return ['status' => $state];
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }
}
