<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutRenewals;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

final class SellerReceiptWorkspace
{
    public const INBOX = 'owner/inbox';
    public const RECEIPT = 'owner/receipt';
    public const DESK = 'owner/receiptDesk';
    public const ROUTES = [self::INBOX, self::RECEIPT, self::DESK];

    private const PAGE_SIZE = 50;
    private const JOIN_RECEIPT = ' FROM checkout_card_receipt r
        JOIN checkout_seller_invoice i ON i.id=r.invoice_id
        JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=r.tenant_id
        LEFT JOIN checkout_receipt_review h ON h.receipt_id=r.receipt_id AND h.tenant_id=r.tenant_id
        LEFT JOIN checkout_seller_payment p ON p.tenant_id=r.tenant_id AND p.invoice_id=i.id
        WHERE r.tenant_id=?';
    private const COLUMNS = 'SELECT LOWER(HEX(r.receipt_id)) AS receipt, LOWER(HEX(i.id)) AS invoice,
        r.state,r.submitted_at,r.review_started_at,h.reason,p.payment_id,d.customer_id,
        d.final_price,d.operation_key,d.expires_at,d.expired_at';

    public static function handle(PDO $db, string $name, array $channel, int $actor, array $request): array
    {
        $route = $request['route'];
        $context = $request['context'] ?? null;
        $phase = $request['phase'] ?? null;
        if (!is_array($context) || !in_array($phase, ['read', 'review', 'commit'], true)) {
            throw new InvalidArgumentException();
        }
        return Store::tx($db, static function () use ($db, $name, $channel, $actor, $request, $route, $context, $phase): array {
            $scope = TransferDestination::ownerScope($db, $name, $channel, $actor);
            $shop = $channel['sellerId'];
            if ($route === self::INBOX && $phase === 'read') {
                return self::inbox($db, $shop, $context, $request);
            }
            $id = $context['id'] ?? null;
            if ($route === self::INBOX || count($context) !== 1 || !self::id($id)) throw new InvalidArgumentException();
            $read = $db->prepare(self::COLUMNS . self::JOIN_RECEIPT . ' AND r.receipt_id=UNHEX(?)');
            $read->execute([$shop, $id]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new DomainException();

            if ($phase === 'read' && count($request) === 3) return self::desk($db, $shop, $actor, $route, $row);
            $reference = $request['reference'] ?? null;
            if (!is_string($reference) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $reference)) {
                throw new InvalidArgumentException();
            }
            if ($phase === 'review') return self::review($db, $shop, $scope, $route, $row, $request, $reference);
            if ($phase !== 'commit' || count($request) !== 5) throw new InvalidArgumentException();
            return self::commit($db, $shop, $actor, $scope, $route, $row, $request['token'] ?? null, $reference);
        });
    }

    private static function inbox(PDO $db, int $shop, array $context, array $request): array
    {
        $tab = $context['tab'] ?? 0;
        $before = $context['before'] ?? null;
        if (array_diff(array_keys($context), ['tab', 'before']) || !in_array($tab, [0, 1, 2, 3], true)
            || ($before !== null && !self::id($before))) throw new InvalidArgumentException();
        if (isset($request['intent'])) {
            $tab = $request['id'] ?? null;
            if (count($request) !== 7 || $request['intent'] !== 'inb3' || !in_array($tab, [0, 1, 2, 3], true)
                || ($request['slot'] ?? null) !== 'n' . (8 + $tab) || ($request['values'] ?? null) !== []) {
                throw new InvalidArgumentException();
            }
            $before = null;
        } elseif (count($request) !== 3) throw new InvalidArgumentException();

        $rows = [];
        if ($tab !== 2) {
            $condition = [0 => '', 1 => " AND r.state='pending'", 3 => " AND r.state='approved'"][$tab];
            $params = [$shop];
            if ($before !== null) {
                $cursor = $db->prepare('SELECT submitted_at FROM checkout_card_receipt WHERE tenant_id=? AND receipt_id=UNHEX(?)');
                $cursor->execute([$shop, $before]);
                $time = $cursor->fetchColumn();
                if ($time === false) throw new DomainException();
                $condition .= ' AND (r.submitted_at<? OR (r.submitted_at=? AND r.receipt_id<UNHEX(?)))';
                array_push($params, $time, $time, $before);
            }
            $read = $db->prepare(self::COLUMNS . self::JOIN_RECEIPT . $condition
                . ' ORDER BY r.submitted_at DESC,r.receipt_id DESC LIMIT ' . (self::PAGE_SIZE + 1));
            $read->execute($params);
            $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        }
        $next = count($rows) > self::PAGE_SIZE;
        if ($next) array_pop($rows);
        $items = array_map(static function (array $row): array {
            return ['values' => [
                't1' => self::operation($row) . ' · ' . self::customer($row),
                't2' => substr($row['invoice'], -8),
                't3' => ' · ' . self::amount($row['final_price']) . ' تومان',
                't4' => self::status($row),
            ], 'states' => ['n19' => ['tone' => self::tone($row)]],
                'actions' => ['n13' => ['kind' => 'open', 'route' => self::RECEIPT, 'id' => $row['receipt']]]];
        }, $rows);
        $actions = [];
        for ($i = 0; $i < 4; $i++) {
            $actions['n' . (8 + $i)] = ['kind' => 'query', 'id' => $i, 'selected' => $i === $tab];
        }
        return ['route' => self::INBOX, 'layout' => 'v32', 'actions' => $actions, 'repeat' => ['n13' => $items],
            'states' => ['n20' => ['hidden' => true], 'n27' => ['hidden' => true]],
            'receiptEmpty' => !$items,
            'receiptNext' => $next ? ['tab' => $tab, 'before' => end($rows)['receipt']] : null];
    }

    private static function desk(PDO $db, int $shop, int $actor, string $route, array $row): array
    {
        $pending = $row['state'] === 'pending';
        $destination = TransferDestination::forInvoice($db, $shop, $row['invoice']);
        $photo = $pending ? SellerTransfer::owner($db, $shop, 'tg/' . $actor, 'photo', ['receipt' => $row['receipt']], true) : null;
        $actions = ['n46' => self::payable($row, $destination) ? ['kind' => 'review'] : null];
        if ($pending) {
            $options = [];
            foreach (SellerTransfer::REVIEW_REASONS as $key => $reason) $options[] = ['id' => $key, 'label' => $reason];
            $actions['n48'] = ['kind' => 'dialog', 'dialog' => 'owner/deny3', 'model' => [
                'inputs' => ['denial3' => ['options' => $options, 'value' => 'unreadable', 'required' => true]],
                'actions' => ['n8' => ['kind' => 'review']],
            ]];
            $actions['n49'] = ['kind' => 'review'];
        }
        $reference = str_starts_with($row['payment_id'] ?? '', 'card/') ? substr($row['payment_id'], 5) : null;
        return ['route' => $route, 'layout' => 'v32', 'actions' => $actions, 'values' => [
            't1' => 'رسید واریز', 't2' => 'کارت‌به‌کارت', 't3' => self::amount($row['final_price'] . '0') . ' ریال',
            't4' => $destination ? '•••• ' . self::amount(substr($destination['destination'], -4), false) : 'ثبت نشده',
            't5' => substr($row['invoice'], -8), 't6' => $photo ? 'تصویر رسید' : '—', 't7' => self::customer($row),
            't8' => self::operation($row), 't9' => self::amount($row['final_price']) . ' تومان',
            't10' => self::status($row), 't11' => 'مرجع مستقل بانک',
        ], 'states' => ['n37' => ['tone' => self::tone($row)]],
            'inputs' => $pending ? ['ref' => ['value' => '', 'maxLength' => 32], 'checked' => ['value' => false]] : [],
            'receiptEvidence' => [
                'photo' => $photo['photo'] ?? null, 'type' => $photo['type'] ?? null, 'pending' => $pending,
                'expired' => $pending && self::expired($row),
                'message' => $row['state'] === 'approved' ? 'اثر مالی یک‌بار ثبت شده است.' : 'در انتظار اقدام مشتری',
                'reason' => SellerTransfer::REVIEW_REASONS[$row['reason'] ?? ''] ?? null, 'reference' => $reference,
                'invoice' => $row['invoice'],
            ],
        ];
    }

    private static function review(PDO $db, int $shop, string $scope, string $route, array $row, array $request, string $reference): array
    {
        $intent = $request['intent'] ?? null;
        $values = $request['values'] ?? null;
        $shapes = ['approve3' => 'n46', 'hold3' => 'n49', 'reason3' => 'n8'];
        if (!is_string($intent) || !isset($shapes[$intent]) || ($request['slot'] ?? null) !== $shapes[$intent]
            || !is_array($values) || array_key_exists('id', $request)
            || count($request) !== ($intent === 'reason3' ? 9 : 7)) throw new InvalidArgumentException();
        if ($row['state'] !== 'pending') throw new DomainException();

        $detail = null;
        if ($intent === 'approve3') {
            if (count($values) !== 2 || ($values['checked'] ?? null) !== true || !is_string($values['ref'] ?? null)) {
                throw new InvalidArgumentException();
            }
            $detail = trim(strtr($values['ref'], self::LATIN_DIGITS));
            if (!preg_match('/\A[0-9]{6,32}\z/', $detail) || trim($detail, '0') === '') throw new InvalidArgumentException();
            if (!self::payable($row, TransferDestination::forInvoice($db, $shop, $row['invoice']))) throw new DomainException();
        } elseif ($intent === 'reason3') {
            $detail = $values['denial3'] ?? null;
            if (count($values) !== 1 || !is_string($detail) || !isset(SellerTransfer::REVIEW_REASONS[$detail])
                || ($request['dialog'] ?? null) !== 'owner/deny3'
                || ($request['source']['intent'] ?? null) !== 'deny3'
                || ($request['source']['slot'] ?? null) !== 'n48') throw new InvalidArgumentException();
        } elseif ($values !== []) throw new InvalidArgumentException();
        $summary = [
            ['label' => 'درخواست', 'value' => $row['invoice']],
            ['label' => 'عملیات', 'value' => ['approve3' => 'تأیید واریز', 'hold3' => 'بررسی بیشتر', 'reason3' => 'ارسال برای اصلاح'][$intent]],
        ];
        if ($intent === 'approve3') {
            $summary[] = ['label' => 'مبلغ درخواست', 'value' => self::amount($row['final_price']) . ' تومان'];
            $summary[] = ['label' => 'مرجع مستقل بانک', 'value' => $detail];
        } elseif ($intent === 'reason3') {
            $summary[] = ['label' => 'علت', 'value' => SellerTransfer::REVIEW_REASONS[$detail]];
        }
        $claims = bin2hex(json_encode([$route, $row['receipt'], $reference, time() + 300, $intent, $detail], JSON_THROW_ON_ERROR));
        return ['route' => $route, 'summary' => $summary, 'token' => $claims . '.' . self::signature($scope, $claims)];
    }

    private static function commit(PDO $db, int $shop, int $actor, string $scope, string $route, array $row, mixed $token, string $reference): array
    {
        if (!is_string($token) || !preg_match('/\A([0-9a-f]{2,760})\.([0-9a-f]{64})\z/', $token, $parts)
            || !hash_equals(self::signature($scope, $parts[1]), $parts[2])) throw new DomainException();
        [$boundRoute, $receipt, $boundReference, $expires, $intent, $detail] = json_decode(hex2bin($parts[1]), true, 4, JSON_THROW_ON_ERROR);
        if ($boundRoute !== $route || $receipt !== $row['receipt'] || $boundReference !== $reference || time() >= $expires) {
            throw new DomainException();
        }
        if ($intent === 'hold3') {
            $lock = $db->prepare('SELECT state FROM checkout_card_receipt WHERE tenant_id=? AND receipt_id=UNHEX(?) FOR UPDATE');
            $lock->execute([$shop, $receipt]);
            if ($lock->fetchColumn() !== 'pending') throw new DomainException();
            $db->prepare("UPDATE checkout_card_receipt SET review_started_at=COALESCE(review_started_at,?)
                WHERE tenant_id=? AND receipt_id=UNHEX(?) AND state='pending'")->execute([time(), $shop, $receipt]);
            $message = 'در صف تطبیق قرار گرفت';
        } elseif ($intent === 'reason3') {
            SellerTransfer::owner($db, $shop, 'tg/' . $actor, 'reject', ['receipt' => $receipt], true, $detail);
            $message = 'درخواست اصلاح ثبت شد';
        } else {
            if ($row['state'] !== 'approved' && !self::payable($row, TransferDestination::forInvoice($db, $shop, $row['invoice']))) {
                throw new DomainException();
            }
            SellerTransfer::owner($db, $shop, 'tg/' . $actor, 'approve', [
                'receipt' => $receipt, 'tracking' => $detail, 'amount' => (string) $row['final_price'],
            ], true);
            $message = 'واریز تأیید شد';
        }
        return ['route' => $route, 'message' => $message];
    }

    private static function signature(string $scope, string $claims): string
    {
        return hash_hmac('sha256', 'seller-receipt-workspace-v1/' . $claims, $scope);
    }

    private static function id(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1;
    }

    private static function expired(array $row): bool
    {
        return $row['expired_at'] !== null || (int) $row['expires_at'] <= time();
    }

    private static function payable(array $row, ?array $destination): bool
    {
        return $row['state'] === 'pending' && $destination !== null && !self::expired($row);
    }

    private static function operation(array $row): string
    {
        if (str_starts_with($row['operation_key'], CheckoutRenewals::KEY)) return 'تمدید اشتراک';
        return str_starts_with($row['operation_key'], CheckoutChannels::PURCHASE_KEY) ? 'خرید اشتراک' : 'سفارش';
    }

    private static function customer(array $row): string
    {
        $id = preg_replace('/\A(?:tg\/|web\/)/', '', $row['customer_id']);
        return 'مشتری ' . self::amount(substr($id, -8), false);
    }

    private static function status(array $row): string
    {
        return match ($row['state']) {
            'approved' => 'واریز تأیید شد',
            'rejected' => 'نیاز به اصلاح',
            default => $row['review_started_at'] === null ? 'در انتظار بررسی' : 'در حال تطبیق',
        };
    }

    private static function tone(array $row): string
    {
        return ['approved' => 'green', 'rejected' => 'red'][$row['state']] ?? 'gold';
    }

    private const LATIN_DIGITS = [
        '۰'=>'0', '۱'=>'1', '۲'=>'2', '۳'=>'3', '۴'=>'4', '۵'=>'5', '۶'=>'6', '۷'=>'7', '۸'=>'8', '۹'=>'9',
        '٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4', '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9',
    ];

    private static function amount(int|string $value, bool $group = true): string
    {
        $value = (string) $value;
        if ($group) $value = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', $value);
        return strtr($value, array_flip(array_slice(self::LATIN_DIGITS, 0, 10, true)));
    }
}
