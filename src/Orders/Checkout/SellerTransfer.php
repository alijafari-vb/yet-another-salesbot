<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class SellerTransfer
{
    public const REVIEW_REASONS = [
        'unreadable' => 'تصویر ناخواناست',
        'destination' => 'مقصد اشتباه',
        'unmatched' => 'تطبیق ممکن نیست',
        'amount' => 'مبلغ نادرست',
    ];

    public static function reviewProgress(PDO $db, int $shop, string $invoice): array
    {
        $read = $db->prepare('SELECT r.review_started_at, h.reason FROM checkout_card_receipt r
            LEFT JOIN checkout_receipt_review h ON h.receipt_id=r.receipt_id AND h.tenant_id=r.tenant_id
            WHERE r.tenant_id=? AND r.invoice_id=UNHEX(?)');
        $read->execute([$shop, $invoice]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        $progress = empty($row['review_started_at']) ? [] : ['receiptReviewStarted' => true];
        if (isset(self::REVIEW_REASONS[$row['reason'] ?? ''])) {
            $progress['receiptReason'] = self::REVIEW_REASONS[$row['reason']];
        }
        return $progress;
    }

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

    public static function validateHolder(?string $holder): ?string
    {
        if ($holder === null) return null;
        $holder = preg_replace('/ +/', ' ', trim($holder, ' '));
        if (!preg_match('/\A(?=.{2,80}\z)\p{L}[\p{L}\p{Mn}]*(?:[ \x{200C}-]\p{L}[\p{L}\p{Mn}]*)*\z/u', $holder)) {
            throw new DomainException('invalid_holder');
        }
        return $holder;
    }

    public static function validate(string $card, ?string $holder): ?string
    {
        if (!preg_match('/\A[0-9]{16}\z/', $card) || strlen(count_chars($card, 3)) < 2) throw new DomainException('invalid_card');
        if ($holder !== null) $holder = self::validateHolder($holder);
        $sum = 0;
        foreach (str_split($card) as $index => $digit) {
            $value = (int) $digit * ($index % 2 === 0 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }
        if ($sum % 10 !== 0) throw new DomainException();
        return $holder;
    }

    /** Initial activation only. Changes require primary-bot confirmation. */
    public static function register(PDO $db, int $shop, string $owner, string $card, ?string $holder = null): void
    {
        $holder = self::validate($card, $holder);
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

    public static function instructions(PDO $db, array $channel, ?string &$card = null, ?string &$holder = null, ?string $invoice = null): ?string
    {
        if (empty($channel['manualCardOnly'])) {
            if ($invoice && !empty($channel['paymentInstructions']) && StorePolicy::walletOnly($db,$invoice)) return null;
            return $channel['paymentInstructions'] ?? null;
        }
        if (CheckoutChannels::directSupport($channel)) {
            $pair = $invoice ? TransferDestination::forInvoice($db, $channel['sellerId'], $invoice) : null;
            $card = $pair['destination'] ?? null;
            $holder = $pair['holder'] ?? null;
        } else {
            // Do not downgrade a versioned store to the unversioned card path on configuration drift.
            $legacy = $db->prepare('SELECT c.destination FROM checkout_transfer_card c
                WHERE c.tenant_id=? AND NOT EXISTS (SELECT 1 FROM checkout_card_policy p WHERE p.tenant_id=c.tenant_id)');
            $legacy->execute([$channel['sellerId']]);
            $card = $legacy->fetchColumn() ?: null;
            $holder = null;
        }
        return "کارت‌به‌کارت (تأیید دستی)\n"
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
    public static function upload(PDO $db, int $shop, string $customer, ?string $linked, string $invoice, string $encoded, bool $reviewLate = false): void
    {
        $bytes = base64_decode($encoded, true);
        $image = $bytes && strlen($bytes) <= 1048576 ? @getimagesizefromstring($bytes) : false;
        if (!$image || !in_array($image[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $image[0] * $image[1] > 12000000 || !preg_match('/\A[a-f0-9]{32}\z/', $invoice)) throw new DomainException();
        $work = static function () use ($db, $shop, $customer, $linked, $invoice, $bytes, $reviewLate): void {
            $q = $db->prepare("SELECT i.id,d.expired_at,d.expires_at FROM checkout_seller_invoice i JOIN checkout_draft d ON d.id=i.draft_id
                JOIN checkout_seller_delivery s ON s.invoice_id=i.id
                WHERE i.id=UNHEX(?) AND d.tenant_id=? AND d.customer_id IN (?,?) AND s.state='awaiting_payment' FOR UPDATE");
            $q->execute([$invoice, $shop, $customer, $linked]);
            $order = $q->fetch(PDO::FETCH_ASSOC);
            if (!$order || !self::card($db, $shop)) throw new DomainException();
            if (($order['expired_at'] !== null || $order['expires_at'] <= time())
                && (!$reviewLate || !TransferDestination::forInvoice($db, $shop, $invoice))) throw new DomainException();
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
                state='pending',submitted_at=?,reviewed_at=NULL,reviewed_by=NULL,review_started_at=NULL,notice_state='pending',notice_token=NULL")
                ->execute([$invoice, $shop, $id, $bytes, $hash, time(), $id, $bytes, $hash, time()]);
        };
        if ($db->inTransaction()) $work();
        else Store::tx($db, $work);
    }

    public static function owner(PDO $db, int $shop, string $actor, string $action, array $data,
        bool $named = false, ?string $reason = null): array
    {
        $work = static function () use ($db, $shop, $actor, $action, $data, $named, $reason): array {
            $member = SellerMembership::tenant($db, $shop, true);
            if ($member && $member['status'] !== 'active') throw new DomainException();
            if ($action === 'inbox') {
                $q = $db->prepare("SELECT LOWER(HEX(r.receipt_id)) AS receipt, LOWER(HEX(r.invoice_id)) AS invoice,
                    d.final_price AS amount, d.expires_at AS expires,
                    (d.expired_at IS NOT NULL OR d.expires_at <= ?) AS is_expired FROM checkout_card_receipt r
                    JOIN checkout_seller_invoice i ON i.id=r.invoice_id JOIN checkout_draft d ON d.id=i.draft_id
                    WHERE r.tenant_id=? AND r.state='pending' ORDER BY r.submitted_at, r.receipt_id LIMIT 30");
                $q->execute([time(), $shop]);
                $items = $q->fetchAll(PDO::FETCH_ASSOC);
                $pair = $db->prepare('SELECT RIGHT(c.destination,4) AS last4,h.holder FROM checkout_transfer_card c
                    LEFT JOIN checkout_transfer_holder h ON h.tenant_id=c.tenant_id WHERE c.tenant_id=?');
                $pair->execute([$shop]);
                $row = $pair->fetch(PDO::FETCH_ASSOC);
                return ['items' => $items, 'last4' => $row['last4'] ?? ''] + ($named ? ['holder' => $row['holder'] ?? null] : []);
            }
            $id = $data['receipt'] ?? null;
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) throw new DomainException();
            if ($action === 'photo') {
                $q = $db->prepare("SELECT r.photo, d.expires_at, d.expired_at, LOWER(HEX(i.id)) AS invoice FROM checkout_card_receipt r
                    JOIN checkout_seller_invoice i ON i.id=r.invoice_id JOIN checkout_draft d ON d.id=i.draft_id
                    WHERE r.tenant_id=? AND r.receipt_id=UNHEX(?) AND r.state='pending'");
                $q->execute([$shop, $id]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                if (empty($row['photo'])) throw new DomainException();
                $destination = $named ? TransferDestination::forInvoice($db, $shop, $row['invoice']) : null;
                return ($destination ? ['destinationLast4' => substr($destination['destination'], -4)] : [])
                    + ['photo' => base64_encode($row['photo']), 'type' => getimagesizefromstring($row['photo'])['mime'],
                    'expired' => $row['expired_at'] !== null || (int) $row['expires_at'] <= time()];
            }
            $q = $db->prepare('SELECT LOWER(HEX(i.id)) AS invoice,r.state FROM checkout_card_receipt r
                JOIN checkout_seller_invoice i ON i.id=r.invoice_id WHERE r.tenant_id=? AND r.receipt_id=UNHEX(?) FOR UPDATE');
            $q->execute([$shop, $id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException();
            if ($action === 'reject') {
                if ($row['state'] === 'approved') throw new DomainException();
                if ($reason !== null && !isset(self::REVIEW_REASONS[$reason])) throw new DomainException();
                if ($reason !== null && $row['state'] === 'rejected') {
                    $decision = $db->prepare('SELECT reason FROM checkout_receipt_review
                        WHERE tenant_id=? AND receipt_id=UNHEX(?) FOR UPDATE');
                    $decision->execute([$shop,$id]);
                    if ($decision->fetchColumn() !== $reason) throw new DomainException();
                }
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
            if ($row['state'] === 'pending') {
                $db->prepare('INSERT INTO checkout_receipt_review
                    (receipt_id,tenant_id,invoice_id,photo_hash,submitted_at,decision,reviewed_by,reviewed_at,reason)
                    SELECT receipt_id,tenant_id,invoice_id,photo_hash,submitted_at,?,?,?,?
                    FROM checkout_card_receipt WHERE tenant_id=? AND receipt_id=UNHEX(?)')
                    ->execute([$state,$actor,time(),$reason,$shop,$id]);
            }
            $db->prepare("UPDATE checkout_card_receipt SET state=?, reviewed_by=?, reviewed_at=?,photo=NULL
                WHERE receipt_id=UNHEX(?) AND state='pending'")->execute([$state, $actor, time(), $id]);
            return ['status' => $state];
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }
}
