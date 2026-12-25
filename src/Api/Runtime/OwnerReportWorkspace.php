<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\OwnerReport;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

/** Owner financial report and expense documents on the v32 layout. */
final class OwnerReportWorkspace
{
    public const REPORT = 'owner/report';
    public const EXPENSE = 'owner/expense';
    public const ROUTES = [self::REPORT, self::EXPENSE];
    private const DAYS = [0, 7, 30];
    private const PERSIAN_DIGITS = ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'];

    public static function handle(PDO $db, string $name, array $channel, int $actor, array $request, ?int $sessionStart = null): array
    {
        $route = $request['route'] ?? null;
        if (!in_array($route, self::ROUTES, true)) throw new InvalidArgumentException();
        $phase = $request['phase'] ?? null;
        if (!in_array($phase, ['read', 'review', 'commit'], true)) throw new InvalidArgumentException();
        $sessionStart ??= time() - 86400;
        $result = Store::tx($db, static function () use ($db, $name, $channel, $actor, $route, $request, $phase, $sessionStart): array {
            TransferDestination::ownerScope($db, $name, $channel, $actor);
            $shop = (int) $channel['sellerId'];
            if ($route === self::REPORT) {
                if ($phase !== 'read') throw new InvalidArgumentException();
                $context = self::context($request, ['days', 'status']);
                $days = $context['days'] ?? 0;
                if (!is_int($days) && !is_string($days)) throw new InvalidArgumentException();
                $days = (int) $days;
                if (!in_array($days, self::DAYS, true)) throw new InvalidArgumentException();
                $status = $context['status'] ?? 'all';
                if (!is_string($status)) throw new InvalidArgumentException();
                $days = self::period($request, $context, $days);
                $until = time() + 1;
                $from = $days === 0 ? max(1, $sessionStart) : max(1, $until - $days * 86400);
                return ['model' => self::reportModel(OwnerReport::report($db, $shop, $from, $until, $status), $days, $from, $until)];
            }
            if ($phase === 'read') {
                if (self::context($request, []) !== []) throw new InvalidArgumentException();
                return ['model' => self::expenseModel($db, $shop, $sessionStart)];
            }
            $reference = $request['reference'] ?? null;
            if (!is_string($reference) || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $reference)) {
                throw new InvalidArgumentException();
            }
            $requestId = str_replace('-', '', $reference);
            if ($phase === 'review') return ['model' => self::reviewExpense($db, $shop, $actor, $requestId, $request)];
            return ['model' => self::commitExpense($db, $shop, $actor, $requestId, $request, $sessionStart)];
        });
        return $result['model'];
    }

    private static function context(array $request, array $allowed): array
    {
        $context = $request['context'] ?? [];
        if (!is_array($context) || array_diff(array_keys($context), $allowed)) throw new InvalidArgumentException();
        return $context;
    }

    private static function period(array $request, array $context, int $days): int
    {
        if (!isset($request['intent'])) {
            if (count($request) !== 3) throw new InvalidArgumentException();
            return $days;
        }
        if ($request['intent'] !== 'biPeriod' || ($request['values'] ?? null) !== []) throw new InvalidArgumentException();
        $slot = $request['slot'] ?? null;
        $map = ['n11' => 0, 'n12' => 7, 'n13' => 30];
        if (!isset($map[$slot])) throw new InvalidArgumentException();
        $requested = $request['id'] ?? $map[$slot];
        if (!is_int($requested) && !is_string($requested)) throw new InvalidArgumentException();
        if ((int) $requested !== $map[$slot]) throw new InvalidArgumentException();
        return $map[$slot];
    }

    private static function reportModel(array $data, int $days, int $from, int $until): array
    {
        $sales = $data['sales'];
        $cost = $data['cost'];
        $credit = $data['credit'];
        $collections = $data['collections'];
        $wallets = $data['wallets'];
        $expenses = $data['expenses'];
        $services = $data['services'];
        $receipts = $data['receipts'];
        $orders = $data['orders'];
        $margin = (int) $data['marginToman'];
        $net = (int) $sales['retailNetToman'] + (int) $sales['adminSalesToman'];
        $rate = $net > 0 ? self::amount((int) round($margin * 100 / $net)) . '٪' : 'نامعلوم';
        $summary = 'خدمات فعال ' . self::amount((int) $services['active'])
            . ' · سفارش مشکل‌دار ' . self::amount((int) $orders['problemCount'])
            . ' · رسید مشکل‌دار ' . self::amount((int) $receipts['problemCount']);
        $truncationGaps = array_values(array_filter($data['gaps'], static fn (string $gap): bool =>
            str_starts_with($gap, 'ریز رسیدها') || str_starts_with($gap, 'ریز سفارش‌ها')));
        $notices = array_merge([$summary], array_slice($data['gaps'], 0, 2), $truncationGaps);
        $actions = [
            'n9' => ['kind' => 'open', 'route' => 'owner/crm'],
            'n11' => ['kind' => 'query', 'id' => 0, 'selected' => $days === 0],
            'n12' => ['kind' => 'query', 'id' => 7, 'selected' => $days === 7],
            'n13' => ['kind' => 'query', 'id' => 30, 'selected' => $days === 30],
            'n40' => ['kind' => 'open', 'route' => self::EXPENSE],
            'n44' => ['kind' => 'open', 'route' => 'owner/analytics'],
            'n56' => ['kind' => 'open', 'route' => 'owner/creditHub'],
            'n57' => ['kind' => 'open', 'route' => 'owner/payg'],
            'n82' => ['kind' => 'open', 'route' => 'owner/inbox'],
            'n105' => ['kind' => 'open', 'route' => 'owner/orders'],
            'n109' => ['kind' => 'open', 'route' => 'owner/products'],
        ];
        return ['route' => self::REPORT, 'layout' => 'v32', 'actions' => $actions,
            'values' => [
                't1' => 'بازهٔ ' . self::range($from, $until),
                't2' => 'نشست + ۷ روز',
                't3' => 'نشست + ۳۰ روز',
                't4' => 'فروش خالص · تومان',
                't5' => self::amount((int) $sales['orderCount']) . ' سفارش',
                't6' => self::amount($net),
                't7' => self::amount((int) $sales['retailGrossToman']),
                't8' => 'بدون تخفیف / ' . self::amount((int) $sales['refundsToman']),
                't9' => self::amount((int) $cost['totalToman']),
                't10' => self::amount($margin) . ' · ' . $rate,
                't11' => self::amount((int) $expenses['feesToman']) . ' / ' . self::amount((int) $expenses['otherToman']),
                't12' => self::amount((int) $data['contributionToman']),
                't13' => implode(' · ', $notices),
                't14' => 'عمده · قرارداد سپهر',
                't15' => $credit === null ? 'نامعلوم' : self::amount((int) $credit['capturedToman']),
                't16' => $credit === null ? 'نامعلوم' : self::amount((int) $credit['reservedToman']),
                't17' => $credit === null ? 'نامعلوم' : self::amount((int) $credit['availableToman']),
                't18' => self::amount((int) $collections['externalReceiptsToman']),
                't19' => self::amount((int) $collections['walletTopupsToman']),
                't20' => self::amount((int) ($collections['walletRefundsToman'] ?? 0)),
                't21' => self::amount((int) $collections['walletPaymentsToman']),
                't22' => self::amount((int) $sales['adminSalesToman']),
                't23' => self::amount((int) $collections['pendingReceipts']),
                't24' => self::amount((int) $wallets['openingToman']),
                't25' => self::amount((int) $wallets['movementsToman']),
                't26' => self::amount((int) $wallets['currentToman']),
                't27' => $wallets['giftToman'] === null ? 'نامعلوم' : self::amount((int) $wallets['giftToman']),
                't28' => $wallets['gapToman'] === 0 ? 'تراز' : self::amount((int) $wallets['gapToman']),
                't29' => self::amount((int) $wallets['nonGiftToman']),
                't30' => 'سفارش‌ها و واریزها',
                't31' => 'پلن‌ها و قیمت فروش',
            ],
            'states' => ['n99' => ['tone' => $wallets['gapToman'] === 0 ? 'green' : 'red']],
            'filters' => ['status' => $data['statusFilter'], 'options' => $data['statusOptions']],
            'report' => $data];
    }

    private static function expenseModel(PDO $db, int $shop, int $sessionStart): array
    {
        $from = max(1, $sessionStart);
        $until = time() + 1;
        $data = OwnerReport::expenses($db, $shop, $from, $until);
        $totals = $data['totals'];
        $inputs = [
            'biType' => ['value' => 'support', 'options' => array_map(
                static fn (string $key, string $label): array => ['id' => $key, 'label' => $label],
                array_keys(OwnerReport::GROUPS), array_values(OwnerReport::GROUPS))],
            'biN' => ['value' => '', 'maxLength' => 12, 'required' => true],
            'biRef' => ['value' => '', 'maxLength' => 128, 'required' => true],
            'biNote' => ['value' => '', 'maxLength' => 300, 'required' => true],
        ];
        return ['route' => self::EXPENSE, 'layout' => 'v32',
            'actions' => ['n18' => ['kind' => 'review'], 'n35' => ['kind' => 'open', 'route' => self::REPORT]],
            'inputs' => $inputs,
            'values' => [
                't1' => self::amount($totals['node']),
                't2' => self::amount($totals['support']),
                't3' => self::amount($totals['fee']),
                't4' => self::amount($totals['other']),
            ],
            'message' => 'جمع هزینه‌های این نشست: ' . self::amount($data['totalToman']) . ' تومان.',
            'expenses' => $data['expenses']];
    }

    private static function reviewExpense(PDO $db, int $shop, int $actor, string $requestId, array $request): array
    {
        if (($request['intent'] ?? null) !== 'biCheck' || ($request['slot'] ?? null) !== 'n18') throw new InvalidArgumentException();
        $values = $request['values'] ?? null;
        if (!is_array($values) || array_diff(array_keys($values), ['biType', 'biN', 'biRef', 'biNote'])) {
            throw new InvalidArgumentException();
        }
        $group = $values['biType'] ?? null;
        $amountRaw = $values['biN'] ?? null;
        $reference = $values['biRef'] ?? null;
        $note = $values['biNote'] ?? null;
        if (!is_string($group) || !isset(OwnerReport::GROUPS[$group]) || !is_string($amountRaw)
            || !preg_match('/\A[0-9]{1,10}\z/', $amountRaw) || !is_string($reference) || !is_string($note)) {
            throw new InvalidArgumentException();
        }
        $amount = (int) $amountRaw;
        if ($amount <= 0 || $amount > 1000000000
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $reference)
            || trim($note) === '' || mb_strlen(trim($note)) > 300) {
            throw new InvalidArgumentException();
        }
        $exists = $db->prepare('SELECT 1 FROM checkout_owner_expense WHERE tenant_id=? AND reference=?');
        $exists->execute([$shop, $reference]);
        if ($exists->fetchColumn()) throw new DomainException('Expense reference already used');
        $note = trim($note);
        $token = bin2hex(random_bytes(24));
        $payload = json_encode(['reference' => $reference, 'group' => $group, 'amount' => $amount, 'note' => $note],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $db->prepare('DELETE FROM checkout_owner_expense_review WHERE tenant_id=? AND expires_at<=?')->execute([$shop, time()]);
        $db->prepare('DELETE FROM checkout_owner_expense_review WHERE tenant_id=? AND actor=?')->execute([$shop, 'tg/' . $actor]);
        $db->prepare('INSERT INTO checkout_owner_expense_review
            (tenant_id,request_id,actor,reference,group_key,amount_toman,note,token_hash,expires_at)
            VALUES (?,UNHEX(?),?,?,?,?,?,?,?)')
            ->execute([$shop, $requestId, 'tg/' . $actor, $reference, $group, $amount, $note,
                hash('sha256', $token, true), time() + 300]);
        return ['route' => self::EXPENSE, 'token' => $token, 'summary' => [
            ['label' => 'گروه هزینه', 'value' => OwnerReport::GROUPS[$group]],
            ['label' => 'مبلغ', 'value' => self::amount($amount) . ' تومان'],
            ['label' => 'مرجع یکتا', 'value' => $reference],
            ['label' => 'شرح', 'value' => $note],
        ]];
    }

    private static function commitExpense(PDO $db, int $shop, int $actor, string $requestId, array $request, int $sessionStart): array
    {
        $token = $request['token'] ?? null;
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{48}\z/', $token)) throw new InvalidArgumentException();
        $read = $db->prepare('SELECT actor,reference,group_key,amount_toman,note FROM checkout_owner_expense_review
            WHERE tenant_id=? AND request_id=UNHEX(?) AND token_hash=? AND expires_at>? FOR UPDATE');
        $read->execute([$shop, $requestId, hash('sha256', $token, true), time()]);
        $review = $read->fetch(PDO::FETCH_ASSOC);
        if (!$review) throw new DomainException('Expense review expired or unknown');
        if ($review['actor'] !== 'tg/' . $actor) throw new DomainException('Expense review scope mismatch');
        $outcome = OwnerReport::postExpense($db, $shop, 'tg/' . $actor, (string) $review['reference'],
            (string) $review['group_key'], (int) $review['amount_toman'], (string) $review['note'], time());
        // Keep the review row so repeating the same commit stays an idempotent replay.
        $model = self::expenseModel($db, $shop, $sessionStart);
        $model['message'] = $outcome === 'replayed' ? 'این سند هزینه قبلاً ثبت شده است.' : 'سند هزینه ثبت شد.';
        return $model;
    }

    private static function range(int $from, int $until): string
    {
        return self::digits(gmdate('Y-m-d H:i:s', $from)) . ' تا ' . self::digits(gmdate('Y-m-d H:i:s', $until));
    }

    private static function amount(int $value): string
    {
        $negative = $value < 0;
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) abs($value));
        return ($negative ? '-' : '') . self::digits($grouped);
    }

    private static function digits(string $value): string
    {
        return strtr($value, self::PERSIAN_DIGITS);
    }
}
