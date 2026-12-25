<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Admin\Web\Support\Csrf;
use InvalidArgumentException;

/**
 * Server-side validation plus escaped HTML fragments shared by the manual sales web pages.
 */
final class ManualSalesWeb
{
    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function money(int|string $amount): string
    {
        $value = (int) $amount;
        $sign = $value < 0 ? '−' : '';
        return $sign . number_format(abs($value));
    }

    public static function csrfField(): string
    {
        return Csrf::fx_csrf_field();
    }

    public static function intInput(mixed $value, int $min, int $max, string $error): int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException($error);
        }
        $number = ManualSales::number($value, $min, $max);
        if ($number === null) {
            throw new InvalidArgumentException($error);
        }
        return $number;
    }

    public static function parseSaleInput(array $input): array
    {
        $personId = trim((string) ($input['person_id'] ?? ''));
        $panel = trim((string) ($input['panel'] ?? ''));
        $username = ManualSales::username((string) ($input['username'] ?? ''));
        if (!ManualSales::validId($personId)) {
            throw new InvalidArgumentException('پروندهٔ مشتری را انتخاب کنید.');
        }
        if ($panel === '' || $username === null) {
            throw new InvalidArgumentException('نام اشتراک انگلیسی ۳ تا ۳۲ نویسه‌ای و موقعیت معتبر لازم است.');
        }
        $volume = self::intInput($input['volume'] ?? null, 1, 100000, 'حجم را بین ۱ تا ۱۰۰۰۰۰ گیگابایت وارد کنید.');
        $days = self::intInput($input['days'] ?? null, 1, 3650, 'مدت را بین ۱ تا ۳۶۵۰ روز وارد کنید.');
        $price = self::intInput($input['price'] ?? null, 0, ManualSales::MAX_PRICE, 'مبلغ را به تومان صحیح وارد کنید.');
        $commandKey = ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''));
        return ['person_id' => $personId, 'panel' => $panel, 'username' => $username,
            'volume' => $volume, 'days' => $days, 'price' => $price, 'command_key' => $commandKey];
    }

    public static function parseRenewInput(array $input): array
    {
        $subscriptionId = trim((string) ($input['subscription_id'] ?? ''));
        if (!ManualSales::validId($subscriptionId)) {
            throw new InvalidArgumentException('اشتراک را انتخاب کنید.');
        }
        $volume = self::intInput($input['volume'] ?? null, 1, 100000, 'حجم را بین ۱ تا ۱۰۰۰۰۰ گیگابایت وارد کنید.');
        $days = self::intInput($input['days'] ?? null, 1, 3650, 'مدت را بین ۱ تا ۳۶۵۰ روز وارد کنید.');
        $price = self::intInput($input['price'] ?? null, 0, ManualSales::MAX_PRICE, 'مبلغ را به تومان صحیح وارد کنید.');
        $commandKey = ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''));
        return ['subscription_id' => $subscriptionId, 'volume' => $volume, 'days' => $days,
            'price' => $price, 'command_key' => $commandKey];
    }

    public static function parsePaymentInput(array $input): array
    {
        $amount = self::intInput($input['amount'] ?? null, 1, ManualSales::MAX_PRICE, 'مبلغ پرداخت را به تومان صحیح وارد کنید.');
        $orderId = trim((string) ($input['order_id'] ?? ''));
        if ($orderId !== '' && !ManualSales::validId($orderId)) {
            throw new InvalidArgumentException('سفارش ارجاع‌شده معتبر نیست.');
        }
        $method = trim((string) ($input['method'] ?? 'transfer'));
        if ($method !== '' && !isset(ManualSaleReceipts::METHODS[$method])) {
            throw new InvalidArgumentException('روش دریافت معتبر نیست.');
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) > 250 || str_contains($reason, '://') || preg_match('/[\x00-\x1F\x7F]/', $reason)) {
            throw new InvalidArgumentException('توضیح را تا ۲۵۰ نویسه و بدون لینک وارد کنید.');
        }
        return ['amount' => $amount, 'order_id' => $orderId !== '' ? $orderId : null,
            'method' => $method !== '' ? $method : null, 'reason' => $reason,
            'command_key' => ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''))];
    }

    public static function parseAdjustInput(array $input): array
    {
        $kind = (string) ($input['kind'] ?? '');
        if (!in_array($kind, ['manual_increase', 'manual_decrease'], true)) {
            throw new InvalidArgumentException('نوع تعدیل معتبر نیست.');
        }
        $amount = self::intInput($input['amount'] ?? null, 1, ManualSales::MAX_PRICE, 'مبلغ تعدیل را به تومان صحیح وارد کنید.');
        $reason = ManualLedger::validateReason((string) ($input['reason'] ?? ''), true);
        return ['kind' => $kind, 'amount' => $amount, 'reason' => $reason,
            'allow_creditor' => !empty($input['allow_creditor']),
            'command_key' => ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''))];
    }

    public static function parsePriceInput(array $input): array
    {
        $amount = self::intInput($input['amount'] ?? null, 0, ManualSales::MAX_PRICE, 'مبلغ جدید را به تومان صحیح وارد کنید.');
        $reason = ManualLedger::validateReason((string) ($input['reason'] ?? ''), true);
        return ['amount' => $amount, 'reason' => $reason,
            'allow_creditor' => !empty($input['confirm_creditor']),
            'command_key' => ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''))];
    }

    public static function creditNotice(int $personBalance, string $orderStatus = ''): string
    {
        $credit = ManualLedger::personCredit($personBalance);
        if ($credit <= 0) {
            return '';
        }
        $tail = in_array($orderStatus, ['unpaid', 'partial'], true)
            ? ' این سفارش هنوز به‌طور کامل تخصیص نیافته است.' : '';
        return '<div class="aw-notice" role="status"><p>این مشتری ' . self::escape(self::money($credit))
            . ' تومان اعتبار (بستانکار) دارد؛ پیش از دریافت وجه جدید دوباره بررسی کنید.' . $tail . '</p></div>';
    }

    public static function similarWarning(array $similar): string
    {
        if ($similar === []) {
            return '';
        }
        $items = '';
        foreach ($similar as $person) {
            $items .= '<li><strong>' . self::escape($person['display_name']) . '</strong> <small><bdi>'
                . self::escape($person['id']) . '</bdi></small></li>';
        }
        return '<div class="aw-notice aw-notice--error" role="alert"><p>نام مشابه وجود دارد. پرونده‌ها ادغام نمی‌شوند؛ '
            . 'اگر شخص دیگری است، پروندهٔ جدید بسازید یا پروندهٔ درست را از روی شناسه انتخاب کنید.</p><ul>'
            . $items . '</ul></div>';
    }

    public static function peopleTable(array $directory, array $query): string
    {
        if ($directory['items'] === []) {
            return '<div class="ms-dossier-empty"><p>پرونده‌ای مطابق این جست‌وجو و فیلتر پیدا نشد.</p></div>';
        }
        $html = '<div class="aw-table-wrap"><table class="aw-table ms-table"><thead><tr>'
            . '<th>نام</th><th>تعداد اشتراک</th><th>بدهی (تومان)</th></tr></thead><tbody>';
        foreach ($directory['items'] as $person) {
            $args = http_build_query(array_filter(['person' => $person['id']] + $query));
            $debt = (int) $person['debt'];
            $label = $debt < 0
                ? '<span class="ms-state" data-state="creditor">بستانکار</span> <bdi>' . self::escape(self::money($debt)) . '</bdi>'
                : '<bdi>' . self::escape(self::money($debt)) . '</bdi>';
            $html .= '<tr><td><a href="manual_sales_people.php?' . self::escape($args) . '">'
                . self::escape($person['display_name']) . '</a>'
                . ((int) ($person['needs_naming'] ?? 0) === 1 ? ' <small>نیازمند نام‌گذاری</small>' : '')
                . '<br><small>شناسه <bdi>' . self::escape($person['id']) . '</bdi></small></td>'
                . '<td>' . self::escape(number_format((int) $person['subscriptions'])) . '</td>'
                . '<td>' . $label . '</td></tr>';
        }
        return $html . '</tbody></table></div>';
    }

    public static function ledgerTable(array $transactions, callable $date): string
    {
        if ($transactions['items'] === []) {
            return '<p class="aw-note">گردش حسابی ثبت نشده است.</p>';
        }
        $html = '<div class="aw-table-wrap"><table class="aw-table ms-table"><thead><tr>'
            . '<th>زمان</th><th>نوع رخداد</th><th>مبلغ (تومان)</th><th>بدهی پس از رخداد</th><th>توضیح</th><th>ثبت‌کننده</th></tr></thead><tbody>';
        foreach ($transactions['items'] as $row) {
            $amount = (int) $row['amount'];
            $balance = (int) $row['balance_after'];
            $kind = ManualLedger::KINDS[$row['kind']] ?? $row['kind'];
            $html .= '<tr><td>' . self::escape($date((int) $row['occurred_at'])) . '</td>'
                . '<td>' . self::escape($kind) . '</td>'
                . '<td dir="ltr">' . self::escape(($amount > 0 ? '+' : '') . self::money($amount)) . '</td>'
                . '<td>' . self::escape(self::money($balance)) . ($balance < 0 ? ' <small>بستانکار</small>' : '') . '</td>'
                . '<td>' . self::escape($row['reason']) . '</td>'
                . '<td><bdi>' . self::escape($row['actor_id']) . '</bdi></td></tr>';
        }
        return $html . '</tbody></table></div>';
    }

    public static function threeNumbers(array $report): string
    {
        $debt = (int) $report['debt'];
        $debtLabel = $debt < 0 ? 'بستانکار' : 'بدهی';
        return '<dl class="ms-dossier-totals" aria-label="سه عدد گزارش دفتر کل">'
            . '<div class="aw-card"><dt>فروش تحویل‌شده</dt><dd><bdi>' . self::escape(self::money((int) $report['sales_delivered'])) . '</bdi> <small>تومان</small></dd></div>'
            . '<div class="aw-card"><dt>وصول</dt><dd><bdi>' . self::escape(self::money((int) $report['collections'])) . '</bdi> <small>تومان</small></dd></div>'
            . '<div class="aw-card"><dt>' . self::escape($debtLabel) . '</dt><dd><bdi>' . self::escape(self::money($debt)) . '</bdi> <small>تومان</small></dd></div>'
            . '</dl><p class="aw-note">این سه عدد لزوماً برابر نیستند چون بدهی اولیه و تعدیل دستی هم در حساب می‌آیند. '
            . self::escape($report['identity']) . '</p>';
    }
}
