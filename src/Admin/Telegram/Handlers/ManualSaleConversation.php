<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualReceiptControl;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSaleReceipts;
use Faoxima\Admin\Reporting\ManualSaleService;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesAssignments;
use Faoxima\Admin\Reporting\ManualSalesDossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Orders\Pricing\PlanPrices;
use Faoxima\Services\Panels\PanelSetup;
use Faoxima\Telegram\Support\InfoCardRenderer;
use Faoxima\Telegram\Support\SubscriptionQr;
use Faoxima\Telegram\Support\Replies;
use InvalidArgumentException;
use PDO;
use Throwable;

final class ManualSaleConversation
{
    public const CALLBACK_PREFIX = 'adminsale:';
    private const STEP = 'admin_manual_sale';

    public static function ownsCallback(string $callback): bool
    {
        return str_starts_with($callback, self::CALLBACK_PREFIX)
            || preg_match('/\Ams:(?:menu|new(?::[0-9]{1,19})?)\z/', $callback) === 1;
    }

    public static function handle(?PDO $pdo, TelegramAccess $access, string $role, array $update, array $user): bool
    {
        $callback = (string) ($update['callback_query']['data'] ?? '');
        $message = $update['message'] ?? $update['callback_query']['message'] ?? [];
        $ownsCallback = self::ownsCallback($callback);
        $inFlow = ($user['step'] ?? '') === self::STEP && $callback === '' && isset($update['message']);
        if (!$ownsCallback && !$inFlow) {
            return false;
        }
        if ($role !== 'administrator' || ($message['chat']['type'] ?? '') !== 'private'
            || (string) ($message['chat']['id'] ?? '') !== (string) $access->senderId) {
            if ($ownsCallback && !empty($update['callback_query']['id'])) {
                telegram('answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'],
                    'text' => 'این بخش در گفت‌وگوی خصوصی مدیران در دسترس است.', 'show_alert' => true]);
            }
            return true;
        }
        $admin = (string) $access->senderId;
        if ($pdo === null || !ManualSales::available($pdo)) {
            self::reply($admin, 'جدول‌های فروش دستی مدیریت باید از طریق نصب‌کننده آماده شوند.');
            return true;
        }
        if (ManualLedger::active($pdo)) {
            return ManualLedgerConversation::run($pdo, $access, $role, $update, $user);
        }
        $draft = ($user['step'] ?? '') === self::STEP ? json_decode((string) ($user['Processing_value'] ?? ''), true) : null;
        $draft = is_array($draft) && (int) ($draft['expires'] ?? 0) >= time() ? $draft : [];
        if (!$ownsCallback && in_array($draft['stage'] ?? '', ['browse', 'matches', 'remove_order', 'remove_subscription'], true)) {
            return false;
        }
        try {
            if ($ownsCallback) {
                self::callback($pdo, $admin, $callback, $draft);
            } elseif (is_string($message['text'] ?? null)) {
                self::input($pdo, $admin, $message['text'], $draft);
            } else {
                self::reply($admin, 'لطفاً مقدار خواسته‌شده را به‌صورت متن بفرستید.', [self::home()]);
            }
        } catch (InvalidArgumentException $error) {
            $buttons = isset($draft['order']) ? [[['↩️ جزئیات سفارش', 'view:' . $draft['order']]], self::home()]
                : (isset($draft['sub']) ? [[['↩️ جزئیات اشتراک', 'sub:' . $draft['sub']]], self::home()] : [self::home()]);
            if (in_array($draft['stage'] ?? '', ['name', 'volume', 'days', 'price', 'payment', 'preview', 'debt_price', 'debt_preview',
                'receipt_amount', 'person_new_name', 'assign_search', 'assign_new_name'], true)) {
                self::prompt($pdo, $admin, $draft, self::escape($error->getMessage()) . "\n\n");
            } else {
                self::reply($admin, self::escape($error->getMessage()), $buttons);
            }
        } catch (Throwable $error) {
            error_log('[manual management] Telegram ' . $error::class . ' ' . $error->getCode());
            self::reply($admin, 'عملیات کامل نشد. وضعیت سفارش را در فهرست بررسی کنید.', [[['📋 سفارش‌های دستی', 'orders:all:0']], self::home()]);
        }
        return true;
    }

    private static function callback(PDO $pdo, string $admin, string $callback, array $draft): void
    {
        [, $operation, $key, $arg] = array_pad(explode(':', $callback, 4), 4, '');
        $page = ctype_digit($arg) ? min(9999, (int) $arg) : 0;
        switch ($operation) {
            case 'menu':
                self::store($pdo, $admin);
                self::reply($admin, "🧾 <b>فروش دستی مدیریت</b>", [
                    [['🆕 فروش دستی', 'new'], ['🔄 تمدید دستی', 'lookup:renew']],
                    [['📋 سفارش‌های دستی', 'orders:all:0'], ['📦 اشتراک‌های دستی', 'subs:recent:0']],
                    [['📥 افزودن به فروش دستی', 'lookup:debt_attach'], ['👥 پرونده‌های مشتریان', 'people:all:1']],
                    [['↩️ بازگشت به مدیریت', 'adm_hub_main']],
                ]);
                return;
            case 'new':
                $panels = ManualSaleProvisioning::panels($pdo);
                if ($panels === []) {
                    throw new InvalidArgumentException('موقعیت فعال برای صدور اشتراک در دسترس نیست.');
                }
                $only = count($panels) === 1 ? $panels[0] : null;
                $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => $only === null ? 'panel' : 'name',
                    'panel' => $only['code_panel'] ?? null, 'panel_name' => $only['name_panel'] ?? null];
                self::store($pdo, $admin, $draft);
                $only === null ? self::panelPicker($admin, $draft['id'], $panels, 0) : self::prompt($pdo, $admin, $draft);
                return;
            case 'lookup':
                if (!in_array($key, ['orders', 'unpaid', 'paid', 'review', 'sale', 'renew_orders', 'debt', 'subs', 'renew', 'debt_attach', 'people'], true)) {
                    break;
                }
                $back = match ($key) {
                    'subs' => $draft['subBack'] ?? 'subs:recent:clear',
                    'renew', 'debt_attach' => 'menu',
                    'people' => 'people:all:1',
                    default => $draft['orderBack'] ?? 'orders:all:0',
                };
                $preserve = $key === 'subs' ? ['subDebt' => !empty($draft['subDebt'])] : [];
                self::store($pdo, $admin, ['stage' => 'lookup', 'lookup' => $key, 'orderBack' => $draft['orderBack'] ?? 'orders:all:0'] + $preserve);
                self::reply($admin, match (true) {
                    $key === 'people' => 'نام یا شناسهٔ پروندهٔ مشتری را بفرستید.',
                    in_array($key, ['subs', 'renew', 'debt_attach'], true) => 'نام، شناسه یا لینک اشتراک را بفرستید.',
                    default => 'کد سفارش، شناسه یا نام اشتراک را بفرستید.',
                }, [[['↩️ بازگشت', $back]]]);
                return;
            case 'people':
                self::peopleList($pdo, $admin, $draft, $key === 'debt' ? 'debt' : 'all', max(1, $page));
                return;
            case 'person':
                self::showPerson($pdo, $admin, $key, $draft, max(1, $page));
                return;
            case 'personnew':
                self::requireDossier($pdo);
                $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => 'person_new_name',
                    'create_token' => bin2hex(random_bytes(16)), 'back' => 'people:all:1'];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'assign':
                self::startAssignment($pdo, $admin, $key, $arg, $draft);
                return;
            case 'assignsearch':
                if (($draft['id'] ?? '') !== $key || !in_array($draft['stage'] ?? '', ['assign_search', 'assign_matches'], true)) {
                    break;
                }
                $draft['stage'] = 'assign_search';
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'assigpick':
                self::pickAssignmentCandidate($pdo, $admin, $key, $arg, $draft);
                return;
            case 'assignnew':
                if (($draft['id'] ?? '') !== $key || !in_array($draft['stage'] ?? '', ['assign_search', 'assign_matches'], true)) {
                    break;
                }
                $draft['create_token'] = $draft['create_token'] ?? bin2hex(random_bytes(16));
                $draft['stage'] = 'assign_new_name';
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'assignok':
                self::confirmAssignment($pdo, $admin, $key, $draft);
                return;
            case 'rcv':
                self::startReceipt($pdo, $admin, $key, $draft);
                return;
            case 'rcvm':
                if (($draft['stage'] ?? '') !== 'receipt_method' || ($draft['id'] ?? '') !== $arg
                    || !isset(ManualSaleReceipts::METHODS[$key])) {
                    break;
                }
                $draft['method'] = $key;
                $draft['stage'] = 'receipt_reason';
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'rev':
                self::startReversal($pdo, $admin, $key, $arg, $draft);
                return;
            case 'orders':
                [$number, $sort] = array_pad(explode('.', $arg, 2), 2, 'recent');
                self::orders($pdo, $admin, $key, min(9999, max(0, (int) $number)), $draft, $sort);
                return;
            case 'subs':
                if ($arg === 'clear') {
                    unset($draft['lookup'], $draft['term'], $draft['subDebt']);
                }
                self::subscriptions($pdo, $admin, $key, $page, $draft);
                return;
            case 'subfilter':
                [$sort, $filterPage] = array_pad(explode(':', $arg, 2), 2, '0');
                $draft['subDebt'] = $key === 'debt';
                self::store($pdo, $admin, $draft);
                self::subscriptions($pdo, $admin, $sort, ctype_digit($filterPage) ? min(9999, (int) $filterPage) : 0, $draft);
                return;
            case 'matches':
                if (!in_array($draft['stage'] ?? '', ['matches', 'debt_price', 'debt_preview'], true) || $key !== $draft['id']) {
                    break;
                }
                self::renewalMatches($pdo, $admin, $draft, $page);
                return;
            case 'pick':
                if (($draft['stage'] ?? '') !== 'matches' || $key !== $draft['id'] || !isset($draft['matches'][$page])) {
                    break;
                }
                $selected = $draft['matches'][$page];
                if ($draft['lookup'] === 'debt_attach') {
                    $draft['stage'] = 'debt_price';
                    $draft['selection'] = $selected;
                    self::store($pdo, $admin, $draft);
                    self::prompt($pdo, $admin, $draft);
                    return;
                }
                self::startRenewal($pdo, $admin, $selected['key'], $selected['username'], $selected['panel'], $draft);
                return;
            case 'debtadd':
                if (($draft['stage'] ?? '') !== 'debt_preview' || $key !== $draft['id']) {
                    break;
                }
                $order = ManualSaleProvisioning::registerDebt($pdo, self::provider(), $admin, $key, $draft['selection']['key'], $draft['price']);
                self::store($pdo, $admin);
                self::showOrder($pdo, $admin, $order, back: 'menu');
                return;
            case 'sub':
            case 'renew':
                $sub = self::subscription($pdo, $key);
                if ($operation === 'renew') {
                    self::startRenewal($pdo, $admin, $sub['id'], $sub['username'], $sub['panel_name'],
                        ['subBack' => $draft['subBack'] ?? 'subs:recent:0']);
                    return;
                }
                $back = ManualSales::validId($arg) ? 'view:' . $arg : ($draft['subBack'] ?? 'subs:recent:0');
                self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse', 'subBack' => $back]));
                self::showSubscription($pdo, $admin, $sub, $back);
                return;
            case 'view':
            case 'verify':
            case 'history':
            case 'pay':
            case 'amount':
            case 'delorder':
                self::orderAction($pdo, $admin, $operation, $key, $page, $draft);
                return;
            case 'share':
                $order = ManualSales::validId($key) ? ManualSales::find($pdo, $key) : null;
                if ($order === null || $order['state'] !== 'delivered') {
                    break;
                }
                self::callback($pdo, $admin, self::CALLBACK_PREFIX . 'sub:' . $order['subscription_id'] . ':' . $key, $draft);
                return;
            case 'subshare':
                $sub = self::subscription($pdo, $key);
                $live = ManualSaleProvisioning::live($pdo, self::provider(), $sub);
                self::deliverSubscription($admin, $sub, $live ?? (json_decode((string) $sub['snapshot'], true) ?: []));
                return;
            case 'droporder':
                if (($draft['stage'] ?? '') !== 'remove_order' || ($draft['order'] ?? '') !== $key || ($draft['confirm'] ?? '') !== $arg) {
                    break;
                }
                ManualSales::deleteOrder($pdo, $key, $draft['revision']);
                self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse']));
                self::reply($admin, 'سفارش و اثر مالی آن از دفتر دستی حذف شد.', [[['↩️ بازگشت', $draft['orderBack'] ?? 'orders:all:0']]]);
                return;
            case 'finish':
                $saved = ManualSales::validId($key) ? ManualSales::find($pdo, $key, includeDeleted: true) : null;
                if (($saved['state'] ?? '') === 'deleted') {
                    throw new InvalidArgumentException('این سفارش قبلاً حذف شده است.');
                }
                if ($saved !== null && $saved['admin_id'] === $admin) {
                    self::showOrder($pdo, $admin, $saved);
                    return;
                }
                if (($draft['id'] ?? '') === $key && ($draft['stage'] ?? '') === 'preview') {
                    $order = ManualSaleProvisioning::submit($pdo, self::provider(), $admin, $draft);
                    self::store($pdo, $admin);
                    self::showOrder($pdo, $admin, $order, true, 'menu');
                    return;
                }
                break;
            case 'panels':
            case 'loc':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'panel') {
                    break;
                }
                $panels = ManualSaleProvisioning::panels($pdo);
                if ($operation === 'panels') {
                    $draft['panelPage'] = $page;
                    self::store($pdo, $admin, $draft);
                    self::panelPicker($admin, $key, $panels, $page);
                    return;
                }
                $panel = ctype_digit($arg) ? array_column($panels, null, 'id')[(int) $arg] ?? null : null;
                if ($panel === null) {
                    throw new InvalidArgumentException('موقعیت انتخاب‌شده دیگر در دسترس نیست.');
                }
                $draft = array_replace($draft, ['stage' => 'name', 'panel' => $panel['code_panel'], 'panel_name' => $panel['name_panel']]);
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'stepback':
                if (($draft['id'] ?? '') === $key) {
                    self::previousStep($pdo, $admin, $draft);
                    return;
                }
                break;
            case 'delsub':
                $sub = self::subscription($pdo, $key);
                $back = [['↩️ بازگشت', 'sub:' . $key]];
                $choices = [[['📂 حذف از دفتر دستی', 'delsub:' . $key . ':ledger', 'danger']]];
                if (ManualSaleProvisioning::mayRemoveService($pdo, $sub)) {
                    $choices[] = [['🗑 حذف کامل', 'delsub:' . $key . ':full', 'danger']];
                }
                if (!in_array($arg, ['ledger', 'full'], true)) {
                    $hint = count($choices) === 1 ? "\nبرای سرویس‌های فروش عادی، حذف از دفتر دستی در دسترس است." : '';
                    self::reply($admin, 'نوع حذف اشتراک <code>' . self::escape($sub['username']) . '</code> را انتخاب کنید.' . $hint, [...$choices, $back]);
                    return;
                }
                if ($arg === 'full' && !ManualSaleProvisioning::mayRemoveService($pdo, $sub)) {
                    throw new InvalidArgumentException('حذف کامل فقط برای سرویس‌های ساخته‌شده با فروش دستی در دسترس است.');
                }
                $effect = $arg === 'full' ? 'سرویس از پنل حذف می‌شود، لینک قطع می‌شود و سفارش‌ها و مانده از دفتر دستی حذف می‌شوند.'
                    : 'پرونده، سفارش‌ها و مانده از دفتر دستی حذف می‌شوند. سرویس و لینک در پنل باقی می‌مانند.';
                $token = bin2hex(random_bytes(6));
                self::store($pdo, $admin, array_replace($draft, ['stage' => 'remove_subscription', 'sub' => $key, 'deleteMode' => $arg, 'confirm' => $token]));
                self::reply($admin, '⚠️ <code>' . self::escape($sub['username']) . '</code>' . "\n" . $effect,
                    [[['🗑 تأیید حذف', 'dropsub:' . $key . ':' . $token, 'danger']], [['↩️ بازگشت', 'delsub:' . $key]]]);
                return;
            case 'dropsub':
                if (($draft['stage'] ?? '') !== 'remove_subscription' || ($draft['sub'] ?? '') !== $key || ($draft['confirm'] ?? '') !== $arg) {
                    break;
                }
                ManualSaleProvisioning::deleteSubscription($pdo, $key, $draft['deleteMode'] === 'full' ? self::provider() : null);
                self::store($pdo, $admin);
                self::reply($admin, 'اشتراک از دفتر دستی حذف شد.' . ($draft['deleteMode'] === 'full' ? ' حذف سرویس از پنل هم تأیید شد.' : ''),
                    [[['↩️ بازگشت به اشتراک‌ها', 'subs:recent:0']], self::home()]);
                return;
            case 'status':
                if (($draft['id'] ?? '') === $key && in_array($draft['stage'] ?? '', ['payment', 'preview'], true)
                    && in_array($arg, ['paid', 'unpaid'], true)) {
                    $draft['paid'] = $arg === 'paid' || $draft['price'] === 0;
                    $draft['stage'] = 'preview';
                    self::store($pdo, $admin, $draft);
                    self::prompt($pdo, $admin, $draft);
                    return;
                }
                break;
        }
        throw new InvalidArgumentException('این دکمه قدیمی است. صفحه را دوباره از منوی فروش دستی باز کنید.');
    }

    private static function orderAction(PDO $pdo, string $admin, string $operation, string $id, int $page, array $draft): void
    {
        $order = ManualSales::validId($id) ? ManualSales::find($pdo, $id) : null;
        if ($order === null) {
            throw new InvalidArgumentException('سفارش پیدا نشد.');
        }
        $back = $draft['orderBack'] ?? 'orders:all:0';
        if ($operation === 'delorder') {
            $token = bin2hex(random_bytes(6));
            self::store($pdo, $admin, array_replace($draft, ['stage' => 'remove_order', 'order' => $id,
                'confirm' => $token, 'revision' => (int) $order['payment_revision']]));
            self::reply($admin, '⚠️ مبلغ، مانده و دریافت این سفارش از گزارش دستی حذف می‌شود. سرویس روی پنل باقی می‌ماند.',
                [[['🗑 تأیید حذف سفارش', 'droporder:' . $id . ':' . $token, 'danger']], [['↩️ بازگشت', 'view:' . $id]]]);
            return;
        }
        if ($operation === 'verify') {
            $verified = ManualSaleProvisioning::verify($pdo, self::provider(), $id);
            self::showOrder($pdo, $admin, $verified, $order['state'] !== 'delivered', $back);
            return;
        }
        if ($operation === 'history') {
            $managed = ManualSales::usesReceipts($order);
            $events = ManualSales::history($pdo, $id, $page, $managed);
            $generation = $managed ? ManualReceiptControl::generation($pdo) : null;
            $text = "<b>سوابق مالی سفارش</b> <code>$id</code>";
            if ($managed && $generation === null) {
                $text .= "\nثبت و ابطال دریافت موقتاً متوقف است.";
            }
            foreach (array_slice($events, 0, 8) as $event) {
                $text .= "\n\n" . self::eventText($event);
            }
            $rows = [];
            if ($managed && $generation !== null) {
                foreach ($events as $event) {
                    if (!empty($event['reversible'])) {
                        $rows[] = [['↪️ ابطال دریافت #' . (int) $event['revision'],
                            'rev:' . $id . ':' . (int) $event['revision'], 'danger']];
                    }
                }
            }
            foreach (self::pagination('history:' . $id, $page, count($events)) as $row) {
                $rows[] = $row;
            }
            $rows[] = [['↩️ بازگشت به سفارش', 'view:' . $id]];
            self::reply($admin, $text . ($events === [] ? "\nسابقه‌ای ثبت نشده است." : ''), $rows);
            return;
        }
        if ($operation === 'pay' || $operation === 'amount') {
            if ($order['state'] !== 'delivered' || ManualSales::usesReceipts($order) || ($operation === 'pay' && (int) $order['amount'] === 0)) {
                throw new InvalidArgumentException('این سفارش قابل اصلاح نیست.');
            }
            $edit = array_replace($draft, ['stage' => $operation === 'pay' ? 'pay_note' : 'edit_amount', 'order' => $id,
                'revision' => (int) $order['payment_revision'], 'paid' => $order['paid_at'] === null]);
            self::store($pdo, $admin, $edit);
            $text = $operation === 'amount' ? 'مبلغ جدید را به تومان بفرستید. تغییر مبلغِ سفارش پرداخت‌شده، ثبت دریافت قبلی را با سند اصلاحی باطل می‌کند.'
                : ($edit['paid'] ? 'شمارهٔ پیگیری یا توضیح دریافت را بفرستید. برای ثبت بدون توضیح «-» بفرستید.' : 'دلیل ابطال ثبت دریافت را بفرستید.');
            self::reply($admin, $text, [[['↩️ بازگشت', 'view:' . $id]]]);
            return;
        }
        self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse']));
        self::showOrder($pdo, $admin, $order, back: $back);
    }

    private static function input(PDO $pdo, string $admin, string $text, array $draft): void
    {
        $stage = $draft['stage'] ?? '';
        if ($stage === 'lookup') {
            $term = trim($text);
            if ($term === '' || strlen($term) > 4000) {
                throw new InvalidArgumentException('عبارت جست‌وجو معتبر نیست.');
            }
            $draft['term'] = $term;
            $draft['stage'] = 'lookup_results';
            self::store($pdo, $admin, $draft);
            if (in_array($draft['lookup'], ['renew', 'debt_attach'], true)) {
                $draft['id'] = bin2hex(random_bytes(8));
                self::renewalMatches($pdo, $admin, $draft, 0);
            } elseif ($draft['lookup'] === 'subs') {
                self::subscriptions($pdo, $admin, 'recent', 0, $draft);
            } elseif ($draft['lookup'] === 'people') {
                self::peopleList($pdo, $admin, $draft, 'all', 1);
            } else {
                self::orders($pdo, $admin, 'search', 0, $draft);
            }
            return;
        }
        if ($stage === 'receipt_amount') {
            $draft['amount'] = ManualSales::number($text, 1, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ دریافت را به تومان و بیشتر از صفر وارد کنید.');
            $draft['stage'] = 'receipt_method';
            self::store($pdo, $admin, $draft);
            self::prompt($pdo, $admin, $draft);
            return;
        }
        if ($stage === 'receipt_reason') {
            try {
                $recorded = ManualSaleReceipts::receive($pdo, $draft['order'], $admin, $draft['command'],
                    (int) $draft['revision'], (int) $draft['amount'], $draft['method'], $text, $draft['generation']);
            } catch (InvalidArgumentException $error) {
                self::failBack($pdo, $admin, $draft, $error->getMessage());
                return;
            }
            $draft['stage'] = 'browse';
            self::store($pdo, $admin, $draft);
            self::reply($admin, $recorded ? '✅ دریافت ثبت شد.' : 'این درخواست قبلاً ثبت شده است؛ تغییر دوباره‌ای اعمال نشد.',
                [[['↩️ جزئیات سفارش', 'view:' . $draft['order']]], self::home()]);
            $order = ManualSales::validId($draft['order']) ? ManualSales::find($pdo, $draft['order']) : null;
            if ($order !== null) {
                self::showOrder($pdo, $admin, $order, back: $draft['orderBack'] ?? 'orders:all:0');
            }
            return;
        }
        if ($stage === 'reverse_reason') {
            try {
                $recorded = ManualSaleReceipts::reverse($pdo, $draft['order'], $admin, $draft['command'],
                    (int) $draft['revision'], (int) $draft['receipt'], $text, $draft['generation']);
            } catch (InvalidArgumentException $error) {
                self::failBack($pdo, $admin, $draft, $error->getMessage());
                return;
            }
            $draft['stage'] = 'browse';
            self::store($pdo, $admin, $draft);
            self::reply($admin, $recorded ? '✅ ابطال دریافت ثبت شد.' : 'این درخواست قبلاً ثبت شده است؛ تغییر دوباره‌ای اعمال نشد.',
                [[['↩️ جزئیات سفارش', 'view:' . $draft['order']]], self::home()]);
            $order = ManualSales::validId($draft['order']) ? ManualSales::find($pdo, $draft['order']) : null;
            if ($order !== null) {
                self::showOrder($pdo, $admin, $order, back: $draft['orderBack'] ?? 'orders:all:0');
            }
            return;
        }
        if ($stage === 'person_new_name') {
            self::requireDossier($pdo);
            $personId = ManualSalesAssignments::createPerson($pdo, $text, $admin, $draft['create_token']);
            self::store($pdo, $admin, ['stage' => 'browse']);
            self::reply($admin, '✅ پروندهٔ مشتری ایجاد شد.', [
                [['👥 مشاهدهٔ پرونده', 'person:' . $personId . ':1']],
                [['↩️ پرونده‌ها', 'people:all:1']],
                self::home(),
            ]);
            return;
        }
        if ($stage === 'assign_search') {
            $term = trim($text);
            if ($term === '' || strlen($term) > 4000) {
                throw new InvalidArgumentException('عبارت جست‌وجوی پرونده معتبر نیست.');
            }
            self::showAssignmentMatches($pdo, $admin, $draft, $term);
            return;
        }
        if ($stage === 'assign_reason') {
            try {
                $preview = ManualSalesAssignments::preview($pdo, $draft['kind'], $draft['target'], $draft['person'], $text);
            } catch (InvalidArgumentException $error) {
                self::failBack($pdo, $admin, $draft, $error->getMessage());
                return;
            }
            $draft['preview'] = $preview;
            $draft['assign_token'] = bin2hex(random_bytes(16));
            $draft['stage'] = 'assign_preview';
            self::store($pdo, $admin, $draft);
            self::showAssignmentPreview($admin, $draft);
            return;
        }
        if ($stage === 'assign_new_name') {
            self::requireDossier($pdo);
            $personId = ManualSalesAssignments::createPerson($pdo, $text, $admin, $draft['create_token']);
            $draft['person'] = $personId;
            $draft['person_name'] = trim($text);
            unset($draft['create_token']);
            $draft['stage'] = 'assign_reason';
            self::store($pdo, $admin, $draft);
            self::prompt($pdo, $admin, $draft);
            return;
        }
        if ($stage === 'debt_price') {
            $draft['price'] = ManualSales::number($text, 1, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ بدهی را به تومان و بیشتر از صفر وارد کنید.');
            $draft['stage'] = 'debt_preview';
            self::store($pdo, $admin, $draft);
            self::prompt($pdo, $admin, $draft);
            return;
        }
        if ($stage === 'pay_note' || $stage === 'edit_reason') {
            $order = $stage === 'pay_note' ? ManualSales::changePayment($pdo, $draft['order'], $admin, $draft['revision'], $draft['paid'],
                trim($text) === '-' && $draft['paid'] ? '' : $text)
                : ManualSales::changeAmount($pdo, $draft['order'], $admin, $draft['revision'], $draft['new_amount'], $text);
            self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse']));
            self::showOrder($pdo, $admin, $order, back: $draft['orderBack'] ?? 'orders:all:0');
            return;
        }
        if ($stage === 'edit_amount') {
            $draft['new_amount'] = ManualSales::number($text, 0, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ جدید را به‌صورت عدد صحیح بفرستید.');
            $draft['stage'] = 'edit_reason';
            self::store($pdo, $admin, $draft);
            self::reply($admin, 'دلیل اصلاح مبلغ ' . self::money($draft['new_amount']) . ' تومان را بفرستید.', [[['↩️ بازگشت', 'amount:' . $draft['order']]]]);
            return;
        }
        if ($stage === 'name') {
            $draft['username'] = ManualSales::username($text)
                ?? throw new InvalidArgumentException('نام باید ۳ تا ۳۲ نویسهٔ انگلیسی داشته باشد و با حرف یا رقم شروع و تمام شود.');
            $draft['stage'] = 'volume';
        } elseif (in_array($stage, ['volume', 'days', 'price'], true)) {
            [$min, $max, $next] = match ($stage) {
                'volume' => [1, 100000, 'days'], 'days' => [1, 3650, 'price'], 'price' => [0, ManualSales::MAX_PRICE, 'payment'],
            };
            $draft[$stage] = ManualSales::number($text, $min, $max)
                ?? throw new InvalidArgumentException('یک عدد صحیح در بازهٔ مجاز وارد کنید.');
            $draft['stage'] = $next;
        } else {
            if (!in_array($stage, ['browse', 'matches', 'receipt_method', 'assign_matches', 'assign_preview'], true)) {
                self::store($pdo, $admin);
            }
            self::reply($admin, 'از دکمه‌های همین بخش برای ادامه استفاده کنید.', [self::home()]);
            return;
        }
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function store(PDO $pdo, string $admin, ?array $state = null): void
    {
        if ($state === null) {
            $pdo->prepare("UPDATE user SET step='home', Processing_value='0' WHERE id=? AND step=?")->execute([$admin, self::STEP]);
        } else {
            $state['expires'] = time() + 1800;
            $pdo->prepare('UPDATE user SET step=?, Processing_value=? WHERE id=?')
                ->execute([self::STEP, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $admin]);
        }
        SelectCache::clearSelectCacheRow('user', 'id', $admin);
    }

    private static function startRenewal(PDO $pdo, string $admin, string $target, string $name, string $panel, array $source = []): void
    {
        $draft = ['id' => bin2hex(random_bytes(8)), 'target' => $target, 'username' => $name, 'panel_name' => $panel, 'stage' => 'volume'];
        if (isset($source['term'])) {
            $draft['renewalLookup'] = ['term' => $source['term'], 'page' => $source['page'] ?? 0];
        }
        if (isset($source['subBack'])) {
            $draft['subBack'] = $source['subBack'];
        }
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function previousStep(PDO $pdo, string $admin, array $draft): void
    {
        $previous = match ($draft['stage'] ?? '') {
            'preview' => 'payment', 'debt_preview' => 'debt_price', 'payment' => 'price', 'price' => 'days', 'days' => 'volume',
            'volume' => isset($draft['target']) ? null : 'name', default => null,
        };
        if ($previous !== null) {
            $draft['stage'] = $previous;
            self::store($pdo, $admin, $draft);
            self::prompt($pdo, $admin, $draft);
            return;
        }
        if (($draft['stage'] ?? '') === 'name' && count($panels = ManualSaleProvisioning::panels($pdo)) > 1) {
            $draft['stage'] = 'panel';
            self::store($pdo, $admin, $draft);
            self::panelPicker($admin, $draft['id'], $panels, (int) ($draft['panelPage'] ?? 0));
            return;
        }
        if (isset($draft['renewalLookup'])) {
            self::renewalMatches($pdo, $admin, $draft['renewalLookup'], (int) $draft['renewalLookup']['page']);
            return;
        }
        $parent = isset($draft['target']) && ManualSales::validId($draft['target']) ? 'sub:' . $draft['target'] : 'menu';
        self::callback($pdo, $admin, self::CALLBACK_PREFIX . $parent, ['subBack' => $draft['subBack'] ?? 'subs:recent:0']);
    }

    private static function prompt(PDO $pdo, string $admin, array $draft, string $prefix = ''): void
    {
        $id = $draft['id'];
        $renew = !empty($draft['target']);
        $name = self::escape($draft['username'] ?? '');
        $panel = self::escape($draft['panel_name'] ?? '');
        $title = $renew ? '🔄 تمدید اشتراک' : '🆕 فروش دستی';
        $text = match ($draft['stage']) {
            'name' => "موقعیت <b>$panel</b>\nنام اشتراک را به انگلیسی بفرستید.",
            'volume' => "<b>$title</b> <code>$name</code>\nحجم را به گیگابایت بفرستید.",
            'days' => 'مدت اعتبار را به روز بفرستید.',
            'price' => self::pricePrompt($pdo, $draft),
            'payment' => 'آیا وجه این سفارش دریافت شده است؟',
            'debt_price', 'debt_preview' => self::debtPrompt($draft),
            'preview' => "<b>$title</b> <code>$name</code>\nموقعیت $panel\n"
                . $draft['volume'] . ' گیگ · ' . $draft['days'] . ' روز · ' . self::money($draft['price']) . " تومان\n"
                . ($draft['paid'] ? '✅ پرداخت‌شده' : '❌ پرداخت‌نشده')
                . ($renew ? "\nدوره و حجم تازه جایگزین ماندهٔ قبلی می‌شوند. لینک اشتراک حفظ می‌شود." : ''),
            'receipt_amount' => "سفارش <code>" . self::escape($draft['order'] ?? '') . "</code>\nمبلغ دریافت را به تومان بفرستید.",
            'receipt_method' => 'مبلغ دریافت ' . self::money((int) ($draft['amount'] ?? 0)) . " تومان\nروش دریافت را انتخاب کنید.",
            'receipt_reason' => 'دریافت ' . self::money((int) ($draft['amount'] ?? 0)) . ' تومان · روش '
                . self::escape(ManualSaleReceipts::METHODS[$draft['method'] ?? ''] ?? '')
                . "\nشمارهٔ پیگیری یا توضیح دریافت را بفرستید.",
            'reverse_reason' => 'ابطال دریافت #' . (int) ($draft['receipt'] ?? 0) . ' سفارش <code>'
                . self::escape($draft['order'] ?? '') . "</code>\nدلیل ابطال را بفرستید.",
            'person_new_name' => 'نام پروندهٔ مشتری را بفرستید.',
            'assign_search' => 'نام یا شناسهٔ پروندهٔ مشتری را برای انتساب به '
                . self::escape($draft['targetLabel'] ?? 'مورد انتخاب‌شده') . ' بفرستید.',
            'assign_reason' => 'علت انتساب ' . self::escape($draft['person_name'] ?? '') . ' به '
                . self::escape($draft['targetLabel'] ?? '') . ' را تا ۲۵۰ نویسه و بدون لینک بفرستید.',
            'assign_new_name' => 'نام پروندهٔ جدید مشتری را بفرستید.',
            default => 'موقعیت صدور را انتخاب کنید.',
        };
        $rows = [];
        if ($draft['stage'] === 'receipt_method') {
            $rows[] = [['💳 کارت', 'rcvm:card:' . $id], ['🏦 واریز بانکی', 'rcvm:transfer:' . $id]];
            $rows[] = [['💵 نقدی', 'rcvm:cash:' . $id]];
            if (isset($draft['back'])) {
                $rows[] = [['↩️ بازگشت', $draft['back']]];
            }
            self::reply($admin, $prefix . $text, $rows);
            return;
        }
        if ($draft['stage'] === 'debt_price') {
            $rows[] = [['↩️ بازگشت به نتایج', 'matches:' . $id . ':' . $draft['page']]];
            self::reply($admin, $prefix . $text, $rows);
            return;
        }
        if ($draft['stage'] === 'debt_preview') {
            $rows[] = [['✅ ثبت بدهی قبلی', 'debtadd:' . $id]];
        }
        if ($draft['stage'] === 'preview') {
            $rows[] = [['✅ ' . ($renew ? 'تأیید تمدید' : 'تأیید و ساخت'), 'finish:' . $id]];
        }
        if (in_array($draft['stage'], ['payment', 'preview'], true)) {
            $rows[] = $draft['price'] === 0 ? [['🎁 رایگان', 'status:' . $id . ':paid']]
                : [['✅ پرداخت‌شده', 'status:' . $id . ':paid'], ['❌ پرداخت‌نشده', 'status:' . $id . ':unpaid']];
        }
        if (in_array($draft['stage'], ['name', 'volume', 'days', 'price', 'payment', 'preview', 'debt_price', 'debt_preview'], true)) {
            $rows[] = [['↩️ مرحلهٔ قبل', 'stepback:' . $id]];
        } elseif (isset($draft['back'])) {
            $rows[] = [['↩️ بازگشت', $draft['back']]];
        }
        self::reply($admin, $prefix . $text, $rows);
    }

    private static function pricePrompt(PDO $pdo, array $draft): string
    {
        try {
            $prices = ManualSaleProvisioning::suggestedPrices($pdo, $draft);
        } catch (Throwable $error) {
            error_log('[manual management] Suggested prices ' . $error::class . ' ' . $error->getCode());
            $prices = [];
        }
        $lines = ["💡 <b>قیمت پیشنهادی برای {$draft['volume']} گیگ · {$draft['days']} روز</b>"];
        foreach (PlanPrices::GROUPS as $role => $label) {
            $price = $prices[$role] ?? null;
            $lines[] = $label . ' · ' . ($price === null ? 'تعرفه در دسترس نیست' : '<b>' . self::money($price) . '</b> تومان');
        }
        return implode("\n", $lines) . "\n\nمبلغ نهایی دلخواه را به تومان بفرستید. برای سفارش رایگان، صفر وارد کنید.";
    }

    private static function panelPicker(string $admin, string $id, array $panels, int $page): void
    {
        $slice = array_slice($panels, $page * 8, 9);
        $rows = [];
        foreach (array_slice($slice, 0, 8) as $panel) {
            $rows[] = [['📍 ' . mb_substr($panel['name_panel'], 0, 50), 'loc:' . $id . ':' . $panel['id']]];
        }
        self::reply($admin, 'موقعیت ساخت اشتراک را انتخاب کنید.', array_merge($rows, self::pagination('panels:' . $id, $page, count($slice)), [[['↩️ بازگشت', 'menu']]]));
    }

    private static function renewalMatches(PDO $pdo, string $admin, array $draft, int $page): void
    {
        $debt = ($draft['lookup'] ?? '') === 'debt_attach';
        $matches = $debt ? ManualSaleProvisioning::debtCandidates($pdo, $draft['term'], $page)
            : ManualSaleProvisioning::renewalCandidates($pdo, $draft['term'], $page);
        $draft['stage'] = 'matches';
        $draft['page'] = $page;
        $draft['id'] = bin2hex(random_bytes(8));
        $draft['matches'] = array_slice($matches, 0, 8);
        self::store($pdo, $admin, $draft);
        $rows = [];
        foreach ($draft['matches'] as $index => $match) {
            $label = '📦 ' . $match['username'] . ' · ' . $match['panel'];
            $rows[] = [[mb_substr($label, 0, 72), 'pick:' . $draft['id'] . ':' . $index]];
        }
        $message = $debt ? 'اشتراک مورد نظر برای ثبت بدهی قبلی را انتخاب کنید.' : 'اشتراک مورد نظر برای تمدید را انتخاب کنید.';
        self::reply($admin, $rows === [] ? 'اشتراک قابل انتخاب پیدا نشد.' : $message,
            array_merge($rows, self::pagination('matches:' . $draft['id'], $page, count($matches)), [[['↩️ بازگشت به جست‌وجو', 'lookup:' . ($debt ? 'debt_attach' : 'renew')]], self::home()]));
    }

    private static function orders(PDO $pdo, string $admin, string $key, int $page, array $draft, string $sort = 'recent'): void
    {
        $subId = ManualSales::validId($key) ? $key : '';
        $search = $key === 'search' && isset($draft['term']) && in_array($draft['lookup'] ?? '', ['orders', 'unpaid', 'paid', 'sale', 'renew_orders', 'debt', 'review'], true);
        $filter = $search ? (match ($draft['lookup']) {'orders' => 'all', 'renew_orders' => 'renew', default => $draft['lookup']})
            : (isset(ManualSales::FILTERS[$key]) ? $key : 'all');
        $sort = in_array($sort, ManualSales::ORDER_SORTS, true) ? $sort : 'recent';
        $back = 'orders:' . $key . ':' . $page . '.' . $sort;
        self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse', 'orderBack' => $back]));
        $orders = ManualSales::listing($pdo, $filter, $page, $search ? $draft['term'] : '', $subId, $sort);
        $base = 'orders:' . $key . ':';
        $rows = [[self::sortButton('👤 نام', $sort, 'name', 'name_desc', $base . '0.'),
            self::sortButton('💰 مبلغ', $sort, 'amount', 'amount_asc', $base . '0.'),
            self::sortButton('📌 وضعیت', $sort, 'status', 'status_desc', $base . '0.')]];
        foreach (array_slice($orders, 0, 8) as $order) {
            $open = 'view:' . $order['id'];
            $rows[] = [[ManualSales::kindIcon($order) . ' ' . mb_substr($order['username'], 0, 24), $open, 'none'],
                [self::money($order['amount']), $open, 'none'], [ManualSales::statusIcon($order), $open, 'none']];
        }
        array_push($rows, ...self::pagination('orders:' . $key, $page, count($orders), '.' . $sort));
        if ($subId === '') {
            $rows[] = [self::orderFilter('✅ پرداخت‌شده‌ها', 'paid', $filter, $search), self::orderFilter('❌ پرداخت‌نشده‌ها', 'unpaid', $filter, $search)];
            $rows[] = [self::orderFilter('🔄 تمدیدها', 'renew', $filter, $search), self::orderFilter('🆕 فروش‌ها', 'sale', $filter, $search)];
            $rows[] = [['🔎 جست‌وجو', 'lookup:' . (match ($filter) {'all' => 'orders', 'renew' => 'renew_orders', default => $filter})],
                self::orderFilter('🧰 نیازمند بررسی', 'review', $filter, $search)];
            $rows[] = [self::orderFilter('🧾 بدهی قبلی', 'debt', $filter, $search)];
        }
        $rows[] = [['↩️ بازگشت', $subId !== '' ? 'sub:' . $subId : (($filter !== 'all' || $search || $sort !== 'recent') ? 'orders:all:0' : 'menu')]];
        self::reply($admin, '<b>سفارش‌های دستی</b> · ' . ($search ? 'نتایج جست‌وجو' : ManualSales::FILTERS[$filter])
            . "\nمبالغ به تومان" . ($orders === [] ? "\nسفارشی در این صفحه نیست." : ''), $rows);
    }

    private static function orderFilter(string $label, string $filter, string $current, bool $search): array
    {
        $active = $filter === $current && !$search;
        return [$label, 'orders:' . ($active ? 'all' : $filter) . ':0', $active ? 'success' : 'primary'];
    }

    private static function subscriptions(PDO $pdo, string $admin, string $sort, int $page, array $draft): void
    {
        $sort = in_array($sort, ManualSales::SORTS, true) ? $sort : 'recent';
        $term = ($draft['lookup'] ?? '') === 'subs' ? ($draft['term'] ?? '') : '';
        $debtOnly = !empty($draft['subDebt']);
        self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse', 'subBack' => 'subs:' . $sort . ':' . $page]));
        $subs = ManualSaleProvisioning::overview($pdo, $term, $sort, $page, $debtOnly);
        $rows = [[self::sortButton('👤 نام', $sort, 'name', 'name_desc', 'subs:'),
            self::sortButton('⏳ روز/حجم', $sort, 'quota', 'quota_desc', 'subs:'),
            self::sortButton('💰 بدهی', $sort, 'debt', 'debt_asc', 'subs:')]];
        foreach (array_slice($subs, 0, 8) as $sub) {
            $usage = ManualSales::remaining($sub);
            $open = 'sub:' . $sub['id'];
            $rows[] = [[$usage['badge'] . ' ' . mb_substr($sub['username'], 0, 22), $open, 'none'],
                [$usage['days'] . ' / ' . $usage['traffic'], $open, $usage['low_days'] || $usage['low_traffic'] ? 'danger' : 'none'],
                [self::money($sub['debt']), $open, $usage['high_debt'] ? 'danger' : 'none']];
        }
        array_push($rows, ...self::pagination('subs:' . $sort, $page, count($subs)));
        $rows[] = [[$debtOnly ? '📋 همهٔ اشتراک‌ها' : '💳 فقط بدهکارها',
            'subfilter:' . ($debtOnly ? 'all' : 'debt') . ':' . $sort . ':0']];
        $rows[] = [['🔎 جست‌وجوی اشتراک دستی', 'lookup:subs']];
        $rows[] = [['📥 افزودن به فروش دستی', 'lookup:debt_attach']];
        $rows[] = [['↩️ بازگشت', $term !== '' || $sort !== 'recent' || $debtOnly ? 'subs:recent:clear' : 'menu']];
        self::reply($admin, "<b>اشتراک‌های دستی</b>\nروز و حجم از آخرین بررسی · بدهی به تومان"
            . ($debtOnly ? "\nفیلتر: فقط بدهکارها" : '') . ($subs === [] ? "\nاشتراکی در این صفحه نیست." : ''), $rows);
    }

    private static function sortButton(string $label, string $sort, string $first, string $second, string $prefix): array
    {
        $selected = in_array($sort, [$first, $second], true);
        $direction = $sort === $first ? $second : $first;
        $descending = in_array($sort, ['name_desc', 'quota_desc', 'debt', 'amount', 'status_desc'], true);
        return [$label . ($selected ? ($descending ? ' ↓' : ' ↑') : ''),
            $prefix . $direction . ($prefix === 'subs:' ? ':0' : ''), $selected ? 'success' : 'primary'];
    }

    private static function subscription(PDO $pdo, string $id): array
    {
        return (ManualSales::validId($id) ? ManualSales::subscription($pdo, $id) : null)
            ?? throw new InvalidArgumentException('اشتراک دستی پیدا نشد.');
    }

    private static function debtPrompt(array $draft): string
    {
        $selection = $draft['selection'];
        $text = "📥 <b>افزودن به فروش دستی</b>\n\n👤 نام اشتراک <code>" . self::escape($selection['username'])
            . "</code>\n📍 موقعیت " . self::escape($selection['panel']);
        $text .= $draft['stage'] === 'debt_price' ? "\n\nمبلغ بدهی قبلی را به تومان بفرستید."
            : "\n💳 مبلغ بدهی <b>" . self::money($draft['price']) . " تومان</b>\n\nاین ثبت فقط در دفتر دستی انجام می‌شود.";
        return self::rtl($text);
    }

    private static function subscriptionTerms(array $snapshot): array
    {
        $limit = $snapshot['data_limit'] ?? null;
        $used = $snapshot['used_traffic'] ?? null;
        $expiry = $snapshot['expire'] ?? null;
        $duration = $snapshot['pending_duration'] ?? null;
        $total = $limit === null ? 'نامشخص' : ($limit > 0 ? round($limit / RX_PF_GIB, 2) . ' گیگابایت' : 'نامحدود');
        $remaining = $limit > 0 && $used !== null ? round(max(0, $limit - $used) / RX_PF_GIB, 2) . ' گیگابایت'
            : ($limit === 0 ? 'نامحدود' : 'نامشخص');
        $days = $expiry > 0 ? ceil(max(0, $expiry - time()) / 86400) . ' روز'
            : ($duration > 0 ? ceil($duration / 86400) . ' روز از اولین اتصال' : ($expiry === null ? 'نامشخص' : 'نامحدود'));
        return [$total, $remaining, $days];
    }

    private static function subscriptionIdLine(array $sub): string
    {
        return empty($sub['provider_id']) ? '' : "\n🆔 شناسه اشتراک <code>" . self::escape($sub['provider_id']) . '</code>';
    }

    private static function showSubscription(PDO $pdo, string $admin, array $sub, string $back): void
    {
        $live = ManualSaleProvisioning::live($pdo, self::provider(), $sub);
        $snap = $live ?? (json_decode((string) $sub['snapshot'], true) ?: []);
        [$total, $remaining, $days] = self::subscriptionTerms($snap);
        $text = "📦 <b>جزئیات اشتراک</b>\n\n👤 نام اشتراک <code>" . self::escape($sub['username']) . '</code>'
            . self::subscriptionIdLine($sub) . "\n📍 موقعیت " . self::escape($sub['panel_name'])
            . "\n\n📊 حجم کل $total\n📉 حجم باقی‌مانده $remaining\n⏳ اعتبار باقی‌مانده $days"
            . ($live === null ? "\nℹ️ اطلاعات از آخرین بررسی پنل" : '')
            . "\n\n🧾 جمع سفارش‌ها " . self::money($sub['booked']) . ' تومان'
            . "\n💵 مبلغ وصول‌شده " . self::money($sub['collected']) . ' تومان'
            . "\n💳 مانده بدهی <b>" . self::money($sub['debt']) . ' تومان</b>';
        $rows = [[['🔄 تمدید اشتراک', 'renew:' . $sub['id']], ['📋 سفارش‌های این اشتراک', 'orders:' . $sub['id'] . ':0']]];
        if (self::dossierWritable($pdo)) {
            $rows[] = [['👥 انتساب مالک اشتراک', 'assign:owner:' . $sub['id']]];
        }
        if (($live['link'] ?? $sub['link']) !== null) {
            $rows[] = [['🔗 ارسال لینک و QR', 'subshare:' . $sub['id']]];
        }
        if (empty($sub['has_receipt_orders'])) {
            $rows[] = [['🗑 حذف اشتراک', 'delsub:' . $sub['id'], 'danger']];
        }
        $rows[] = [['↩️ بازگشت', $back]];
        self::reply($admin, self::rtl($text), $rows);
    }

    private static function showOrder(PDO $pdo, string $admin, array $order, bool $deliver = false, string $back = 'orders:all:0'): void
    {
        $id = $order['id'];
        $sub = self::subscription($pdo, $order['subscription_id']);
        $delivered = $order['state'] === 'delivered';
        $debt = $order['order_kind'] === 'debt';
        $paid = $order['paid_at'] !== null;
        $managed = ManualSales::usesReceipts($order);
        $kind = ManualSales::kindIcon($order) . ' ' . ManualSales::kindLabel($order);
        $text = "<b>$kind</b>\n\n👤 نام اشتراک <code>" . self::escape($order['username']) . '</code>'
            . self::subscriptionIdLine($sub) . "\n📋 کد سفارش <code>$id</code>\n📍 موقعیت " . self::escape($order['panel_name']);
        if (!$debt) {
            $duration = $order['days'] . ' روز' . (ManualSaleProvisioning::startsOnConnect($order) ? ' از اولین اتصال' : '');
            $text .= "\n\n📊 حجم سفارش {$order['gigabytes']} گیگابایت\n⏳ مدت سفارش $duration";
        }
        $text .= "\n\n💰 مبلغ " . self::money($order['amount']) . ' تومان'
            . "\n" . ManualSales::statusIcon($order) . ' وضعیت <b>' . ManualSales::status($order) . '</b>'
            . "\n\n👤 مدیر ثبت‌کننده <code>" . self::escape($order['admin_id']) . '</code>'
            . "\n🗓 زمان ثبت " . date('Y/m/d H:i', (int) $order['created_at']);
        if ($managed) {
            $received = ManualSales::collected($order);
            $balance = max(0, (int) $order['amount'] - $received);
            $text .= "\n\n💵 دریافت‌شده " . self::money($received) . ' تومان'
                . "\n💳 مانده " . self::money($balance) . ' تومان';
            if (ManualReceiptControl::generation($pdo) === null) {
                $text .= "\nثبت و ابطال دریافت موقتاً متوقف است.";
            }
        }
        $review = ManualSaleProvisioning::reviewMessage($order);
        if ($review !== null) {
            $text .= "\n\nℹ️ " . $review;
        }
        $rows = [];
        if (in_array($order['state'], ['review', 'provisioning'], true)) {
            $rows[] = [['🔍 بررسی نتیجه از پنل', 'verify:' . $id]];
        }
        if ($delivered) {
            if ($managed) {
                if (ManualReceiptControl::generation($pdo) !== null && (int) $order['amount'] - ManualSales::collected($order) > 0) {
                    $rows[] = [['💵 ثبت دریافت', 'rcv:' . $id]];
                }
            } else {
                $changes = [['✏️ تغییر مبلغ', 'amount:' . $id]];
                if ((int) $order['amount'] > 0) {
                    $changes[] = [$paid ? '↪️ ابطال دریافت' : '💵 ثبت دریافت وجه', 'pay:' . $id];
                }
                $rows[] = $changes;
            }
            $rows[] = [['📜 سوابق مالی', 'history:' . $id . ':0'], ['📦 جزئیات اشتراک', 'sub:' . $sub['id'] . ':' . $id]];
            if (self::dossierWritable($pdo)) {
                $rows[] = [['👥 انتساب بدهکار سفارش', 'assign:debtor:' . $id]];
            }
        }
        if (!$managed && in_array($order['state'], ['delivered', 'failed'], true)) {
            $rows[] = [['🗑 حذف سفارش', 'delorder:' . $id, 'danger']];
        }
        $rows[] = [['↩️ بازگشت', $back]];
        self::reply($admin, self::rtl($text), $rows);
        if ($delivered && $deliver && !$debt && $sub['link'] !== null) {
            self::deliverSubscription($admin, $sub, [], $order);
        }
    }

    private static function deliverSubscription(string $admin, array $sub, array $snapshot, ?array $order = null): void
    {
        $link = $snapshot['link'] ?? $sub['link'];
        if ($link === null) {
            throw new InvalidArgumentException('لینک اتصال این اشتراک در دسترس نیست.');
        }
        [$total, $remaining, $days] = self::subscriptionTerms($snapshot);
        if ($order !== null) {
            $total = $order['gigabytes'] . ' گیگابایت';
            $days = $order['days'] . ' روز' . (ManualSaleProvisioning::startsOnConnect($order) ? ' از اولین اتصال' : '');
        }
        $caption = "📦 <b>اطلاعات اشتراک</b>\n\n👤 نام اشتراک <code>" . self::escape($sub['username']) . '</code>'
            . self::subscriptionIdLine($sub) . "\n\n📊 حجم اشتراک $total"
            . ($order === null ? "\n📉 حجم باقی‌مانده $remaining" : '')
            . "\n⏳ اعتبار " . $days . "\n\n🔗 <b>لینک اتصال</b>\n<code>" . self::escape($link) . '</code>';
        $caption = self::rtl($caption);
        if (InfoCardRenderer::isQrDisabled() || !SubscriptionQr::send($admin, $link, $caption)) {
            sendmessage($admin, $caption, null, 'HTML');
        }
    }

    private static function rtl(string $text): string
    {
        return "\u{200F}" . str_replace("\n", "\n\u{200F}", $text);
    }

    private static function eventText(array $event): string
    {
        $action = (string) ($event['action'] ?? '');
        $title = match ($action) {
            'received' => 'ثبت دریافت ' . self::money($event['amount']),
            'reversed' => 'ابطال دریافت ' . self::money(abs((int) $event['amount'])),
            default => 'اصلاح مبلغ از ' . self::money($event['old_amount']) . ' به ' . self::money($event['new_amount']),
        };
        $meta = [];
        if (isset($event['method'])) {
            $meta[] = 'روش ' . (ManualSaleReceipts::METHODS[$event['method']] ?? $event['method']);
        }
        if (in_array($action, ['received', 'reversed'], true) && isset($event['revision'])) {
            $meta[] = 'سند #' . (int) $event['revision'];
        }
        if (($event['reverses_revision'] ?? null) !== null) {
            $meta[] = 'دریافت #' . (int) $event['reverses_revision'];
        }
        return $title . ' تومان' . ($meta === [] ? '' : ' · ' . self::escape(implode(' · ', $meta)))
            . ' · مدیر <code>' . self::escape((string) $event['actor_id']) . '</code> · ' . date('Y/m/d H:i', (int) $event['occurred_at'])
            . "\n" . self::escape((string) $event['reason']);
    }

    private static function pagination(string $route, int $page, int $count, string $suffix = ''): array
    {
        $row = [];
        if ($page > 0) {
            $row[] = ['◀️ قبلی', $route . ':' . ($page - 1) . $suffix];
        }
        if ($count > 8 && $page < 9999) {
            $row[] = ['▶️ بعدی', $route . ':' . ($page + 1) . $suffix];
        }
        return $row === [] ? [] : [$row];
    }

    private static function home(string $text = '🏠 فروش دستی مدیریت'): array
    {
        return [[$text, 'menu']];
    }

    private static function dossierWritable(PDO $pdo): bool
    {
        try {
            return ManualSalesDossier::available($pdo) && ManualSalesDossierSchema::writable($pdo);
        } catch (Throwable) {
            return false;
        }
    }

    private static function requireDossier(PDO $pdo): void
    {
        if (!self::dossierWritable($pdo)) {
            throw new InvalidArgumentException('پرونده‌های مشتریان برای این نصب آماده نیستند. ابتدا جدول‌های پرونده را نصب کنید.');
        }
    }

    private static function peopleList(PDO $pdo, string $admin, array $draft, string $filter, int $page): void
    {
        if (!ManualSalesDossier::available($pdo)) {
            throw new InvalidArgumentException('پرونده‌های مشتریان برای این نصب آماده نیست. ابتدا جدول‌های پرونده را نصب کنید.');
        }
        $term = ($draft['lookup'] ?? '') === 'people' ? (string) ($draft['term'] ?? '') : '';
        $filter = $filter === 'debt' ? 'debt' : 'all';
        $result = ManualSalesDossier::people($pdo, $term, max(1, min(9999, $page)), $filter === 'debt' ? 'outstanding' : '');
        self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse']));
        $rows = [];
        foreach ($result['items'] as $entry) {
            $label = '👤 ' . mb_substr((string) $entry['display_name'], 0, 28)
                . ' · ' . self::money((int) $entry['outstanding']) . ' تومان';
            $rows[] = [[mb_substr($label, 0, 72), 'person:' . $entry['id'] . ':' . $result['page']]];
        }
        $nav = [];
        if ($result['page'] > 1) {
            $nav[] = ['◀️ قبلی', 'people:' . $filter . ':' . ($result['page'] - 1)];
        }
        if ($result['more'] && $result['page'] < 9999) {
            $nav[] = ['▶️ بعدی', 'people:' . $filter . ':' . ($result['page'] + 1)];
        }
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [[$filter === 'debt' ? '📋 همهٔ پرونده‌ها' : '💳 فقط بدهکارها',
            'people:' . ($filter === 'debt' ? 'all' : 'debt') . ':1']];
        $rows[] = [['🔎 جست‌وجوی پرونده', 'lookup:people']];
        if (self::dossierWritable($pdo)) {
            $rows[] = [['➕ ایجاد پروندهٔ مشتری', 'personnew']];
        }
        $rows[] = [['↩️ بازگشت', 'menu']];
        self::reply($admin, "<b>پرونده‌های مشتریان</b>\nمانده حساب به تومان"
            . ($filter === 'debt' ? "\nفیلتر: فقط بدهکارها" : '')
            . ($result['items'] === [] ? "\nپرونده‌ای در این صفحه نیست." : ''), $rows);
    }

    private static function showPerson(PDO $pdo, string $admin, string $id, array $draft, int $backPage): void
    {
        if (!ManualSalesDossier::available($pdo)) {
            throw new InvalidArgumentException('پرونده‌های مشتریان برای این نصب آماده نیستند.');
        }
        $profile = ManualSalesDossier::person($pdo, $id);
        if ($profile === null) {
            throw new InvalidArgumentException('پروندهٔ مشتری پیدا نشد.');
        }
        $back = 'people:all:' . max(1, min(9999, $backPage));
        self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse', 'peopleBack' => $back]));
        $text = "👥 <b>پروندهٔ مشتری</b>\n\nنام: " . self::escape((string) $profile['person']['display_name'])
            . "\nشناسه: <code>" . self::escape((string) $profile['person']['id']) . "</code>"
            . "\n\n🧾 سفارش‌های تحویل‌شده: " . self::money((int) $profile['totals']['orders'])
            . "\n💰 مبلغ کل: " . self::money((int) $profile['totals']['booked']) . ' تومان'
            . "\n💵 دریافت‌شده: " . self::money((int) $profile['totals']['collected']) . ' تومان'
            . "\n💳 مانده: <b>" . self::money((int) $profile['totals']['outstanding']) . ' تومان</b>';
        if (self::dossierWritable($pdo)) {
            foreach (ManualSalesAssignments::history($pdo, $id) as $event) {
                $label = ['created' => 'ایجاد پرونده', 'owner' => 'انتساب مالک', 'debtor' => 'انتساب بدهکار'][$event['operation']] ?? 'رویداد پرونده';
                $text .= "\n\n• $label · مدیر <code>" . self::escape((string) $event['actor_id']) . '</code>'
                    . ' · ' . date('Y/m/d H:i', (int) $event['occurred_at']);
                if (($event['reason'] ?? '') !== '') {
                    $text .= "\n  " . self::escape((string) $event['reason']);
                }
            }
        }
        $rows = [];
        foreach ($profile['orders']['items'] as $order) {
            $label = ManualSales::kindLabel($order) . ' · ' . $order['username'] . ' · '
                . self::money((int) $order['amount']) . ' · ' . ManualSales::status($order);
            $rows[] = [[mb_substr('🧾 ' . $label, 0, 72), 'view:' . $order['id']]];
        }
        foreach ($profile['subscriptions']['items'] as $sub) {
            $rows[] = [[mb_substr('📦 ' . $sub['username'] . ' · ' . $sub['panel_name'], 0, 72), 'sub:' . $sub['id']]];
        }
        if ($profile['orders']['more']) {
            $text .= "\n\nسفارش‌های بیشتری در پنل وب ثبت شده است.";
        }
        if ($profile['subscriptions']['more']) {
            $text .= "\nاشتراک‌های بیشتری در پنل وب ثبت شده است.";
        }
        $rows[] = [['↩️ بازگشت به پرونده‌ها', $back]];
        $rows[] = self::home();
        self::reply($admin, $text, $rows);
    }

    private static function startAssignment(PDO $pdo, string $admin, string $kind, string $id, array $draft): void
    {
        self::requireDossier($pdo);
        if (!in_array($kind, ['owner', 'debtor'], true)) {
            throw new InvalidArgumentException('نوع انتساب معتبر نیست.');
        }
        $target = ManualSalesAssignments::target($pdo, $kind, $id);
        $back = $kind === 'debtor' ? 'view:' . $id : 'sub:' . $id;
        if ($kind === 'debtor' && $target['person_id'] !== null) {
            self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse']));
            self::reply($admin, 'این سفارش بدهکار ثبت‌شده دارد.', [
                [['👥 مشاهدهٔ پرونده', 'person:' . $target['person_id'] . ':1']],
                [['↩️ بازگشت', $back]],
            ]);
            return;
        }
        $label = ($kind === 'debtor' ? 'سفارش ' : 'اشتراک ') . $id . ' · ' . $target['username'] . ' · ' . $target['panel_name'];
        $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => 'assign_search', 'kind' => $kind,
            'target' => $id, 'targetLabel' => $label, 'back' => $back];
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function pickAssignmentCandidate(PDO $pdo, string $admin, string $index, string $draftId, array $draft): void
    {
        if (($draft['stage'] ?? '') !== 'assign_matches' || ($draft['id'] ?? '') !== $draftId
            || !ctype_digit($index) || !isset($draft['candidates'][(int) $index])) {
            throw new InvalidArgumentException('این دکمه قدیمی است. جست‌وجوی پرونده را دوباره آغاز کنید.');
        }
        $candidate = $draft['candidates'][(int) $index];
        $draft['person'] = $candidate['id'];
        $draft['person_name'] = $candidate['display_name'];
        $draft['stage'] = 'assign_reason';
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function showAssignmentMatches(PDO $pdo, string $admin, array $draft, string $term): void
    {
        $result = ManualSalesDossier::people($pdo, $term, 1);
        $candidates = [];
        foreach (array_slice($result['items'], 0, 8) as $row) {
            $candidates[] = ['id' => $row['id'], 'display_name' => $row['display_name']];
        }
        $draft['candidates'] = $candidates;
        $draft['stage'] = 'assign_matches';
        self::store($pdo, $admin, $draft);
        $rows = [];
        foreach ($candidates as $index => $candidate) {
            $label = '👤 ' . $candidate['display_name'] . ' · ' . $candidate['id'];
            $rows[] = [[mb_substr($label, 0, 72), 'assigpick:' . $index . ':' . $draft['id']]];
        }
        $rows[] = [['➕ ایجاد پروندهٔ جدید', 'assignnew:' . $draft['id']]];
        $rows[] = [['🔎 جست‌وجوی دیگر', 'assignsearch:' . $draft['id']]];
        $rows[] = [['↩️ بازگشت', $draft['back']]];
        $text = 'انتساب به ' . self::escape((string) $draft['targetLabel'])
            . ($candidates === [] ? "\nپرونده‌ای با این عبارت پیدا نشد." : "\nپروندهٔ مورد نظر را انتخاب کنید.");
        self::reply($admin, $text, $rows);
    }

    private static function showAssignmentPreview(string $admin, array $draft): void
    {
        $preview = $draft['preview'];
        $target = $preview['target'];
        $kind = $target['kind'] ?? $draft['kind'];
        $text = "⚠️ <b>پیش‌نمایش انتساب</b>\n\nنوع: " . ($kind === 'debtor' ? 'بدهکار سفارش' : 'مالک اشتراک')
            . "\nنام اشتراک: <code>" . self::escape((string) $target['username']) . "</code>"
            . "\nموقعیت: " . self::escape((string) $target['panel_name'])
            . "\nشناسهٔ اشتراک: <code>" . self::escape((string) $target['subscription_id']) . "</code>";
        if (($target['order_id'] ?? null) !== null) {
            $text .= "\nشناسهٔ سفارش: <code>" . self::escape((string) $target['order_id']) . "</code>"
                . "\nمبلغ سفارش: " . self::money((int) $target['amount']) . ' تومان';
        }
        $text .= "\n" . ($kind === 'debtor' ? 'بدهکار فعلی: ' : 'مالک فعلی: ')
            . self::escape((string) ($target['previous_name'] ?? 'بدون انتساب'))
            . "\nپروندهٔ انتخاب‌شده: " . self::escape((string) $preview['customer']['display_name'])
            . " · <code>" . self::escape((string) $preview['customer']['id']) . "</code>"
            . "\nعلت: " . self::escape((string) $preview['reason'])
            . "\n\nپس از تأیید، این انتساب در پرونده و گزارش‌ها ثبت می‌شود.";
        self::reply($admin, $text, [
            [['✅ تأیید انتساب', 'assignok:' . $draft['id'], 'success']],
            [['↩️ بازگشت', $draft['back']]],
        ]);
    }

    private static function confirmAssignment(PDO $pdo, string $admin, string $draftId, array $draft): void
    {
        self::requireDossier($pdo);
        if (($draft['stage'] ?? '') !== 'assign_preview' || ($draft['id'] ?? '') !== $draftId
            || !isset($draft['preview']['target'], $draft['assign_token'])) {
            throw new InvalidArgumentException('این دکمه قدیمی است. پیش‌نمایش انتساب را دوباره بگیرید.');
        }
        try {
            ManualSalesAssignments::confirm($pdo, $draft['preview'], $admin, $draft['assign_token']);
        } catch (InvalidArgumentException $error) {
            self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse']));
            throw $error;
        }
        $kind = $draft['preview']['target']['kind'];
        $person = $draft['preview']['customer']['id'];
        $target = $draft['preview']['target'];
        $targetId = $kind === 'debtor' ? (string) $target['order_id'] : (string) $target['subscription_id'];
        self::store($pdo, $admin);
        self::reply($admin, $kind === 'debtor' ? '✅ بدهکار سفارش ثبت شد.' : '✅ مالک فعلی اشتراک ثبت شد.', [
            [['👥 مشاهدهٔ پرونده', 'person:' . $person . ':1']],
            [['↩️ ' . ($kind === 'debtor' ? 'جزئیات سفارش' : 'جزئیات اشتراک'), ($kind === 'debtor' ? 'view:' : 'sub:') . $targetId]],
            self::home(),
        ]);
    }

    private static function startReceipt(PDO $pdo, string $admin, string $id, array $draft): void
    {
        $order = ManualSales::validId($id) ? ManualSales::find($pdo, $id) : null;
        if ($order === null || $order['state'] !== 'delivered' || !ManualSales::usesReceipts($order)) {
            throw new InvalidArgumentException('این سفارش دریافت جزئی فعال ندارد.');
        }
        $generation = ManualReceiptControl::generation($pdo);
        if ($generation === null) {
            throw new InvalidArgumentException('ثبت و ابطال دریافت موقتاً متوقف است. مانده و سوابق همچنان قابل مشاهده‌اند.');
        }
        $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => 'receipt_amount', 'order' => $id,
            'revision' => (int) $order['payment_revision'], 'generation' => $generation,
            'command' => bin2hex(random_bytes(16)), 'back' => 'view:' . $id,
            'orderBack' => $draft['orderBack'] ?? 'orders:all:0'];
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function startReversal(PDO $pdo, string $admin, string $id, string $receipt, array $draft): void
    {
        $order = ManualSales::validId($id) ? ManualSales::find($pdo, $id) : null;
        if ($order === null || $order['state'] !== 'delivered' || !ManualSales::usesReceipts($order)) {
            throw new InvalidArgumentException('این سفارش دریافت جزئی فعال ندارد.');
        }
        if (!ctype_digit($receipt) || (int) $receipt < 1) {
            throw new InvalidArgumentException('شناسهٔ دریافت معتبر نیست.');
        }
        $generation = ManualReceiptControl::generation($pdo);
        if ($generation === null) {
            throw new InvalidArgumentException('ثبت و ابطال دریافت موقتاً متوقف است. مانده و سوابق همچنان قابل مشاهده‌اند.');
        }
        $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => 'reverse_reason', 'order' => $id,
            'receipt' => (int) $receipt, 'revision' => (int) $order['payment_revision'],
            'generation' => $generation, 'command' => bin2hex(random_bytes(16)),
            'back' => 'history:' . $id . ':0', 'orderBack' => $draft['orderBack'] ?? 'orders:all:0'];
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function failBack(PDO $pdo, string $admin, array $draft, string $message): void
    {
        $back = $draft['back'] ?? 'menu';
        $saved = array_replace($draft, ['stage' => 'browse']);
        unset($saved['preview'], $saved['candidates']);
        self::store($pdo, $admin, $saved);
        self::reply($admin, self::escape($message), [[['↩️ بازگشت', $back]], self::home()]);
    }

    private static function provider(): object
    {
        return PanelSetup::rxEnsureManagePanel() ?? throw new InvalidArgumentException('اتصال به سامانهٔ ساخت اشتراک در دسترس نیست.');
    }

    private static function money(int|string $amount): string
    {
        return number_format((int) $amount);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function reply(string $admin, string $text, array $rows = []): void
    {
        $rows = $rows === [] ? [self::home()] : $rows;
        $keyboard = array_map(static fn (array $row): array => array_map(static fn (array $button): array => [
            'text' => $button[0], 'style' => $button[2] ?? 'primary', '_rxkeep' => true,
            'callback_data' => $button[1] === 'adm_hub_main' ? $button[1] : self::CALLBACK_PREFIX . $button[1],
        ], $row), $rows);
        Replies::nm_adminInstantReply($admin, $text, ['inline_keyboard' => $keyboard], 'HTML');
    }
}

/** Ledger-based manual sales conversation used after migration. */
final class ManualLedgerConversation
{
    private const STEP = 'admin_manual_sale';
    private const INPUT_STAGES = [
        'sale_person_search', 'sale_username', 'sale_volume', 'sale_days', 'sale_price',
        'renew_search', 'renew_volume', 'renew_days', 'renew_price', 'people_search',
        'person_new_name', 'pay_amount', 'pay_reason', 'adj_amount', 'adj_reason',
    ];

    public static function run(PDO $pdo, TelegramAccess $access, string $role, array $update, array $user): bool
    {
        $admin = (string) $access->senderId;
        $callback = (string) ($update['callback_query']['data'] ?? '');
        if ($callback === 'ms:menu') {
            $callback = ManualSaleConversation::CALLBACK_PREFIX . 'menu';
        }
        $draft = ($user['step'] ?? '') === self::STEP ? json_decode((string) ($user['Processing_value'] ?? ''), true) : null;
        $draft = is_array($draft) && (int) ($draft['expires'] ?? 0) >= time() ? $draft : [];
        try {
            if ($callback !== '') {
                self::callback($pdo, $admin, $callback, $draft);
            } elseif (isset($update['message']) && is_string($update['message']['text'] ?? null)) {
                self::input($pdo, $admin, $update['message']['text'], $draft);
            } else {
                self::reply($admin, 'لطفاً مقدار خواسته‌شده را به‌صورت متن بفرستید.', [self::home()]);
            }
        } catch (InvalidArgumentException $error) {
            if (in_array($draft['stage'] ?? '', self::INPUT_STAGES, true)) {
                self::prompt($pdo, $admin, $draft, self::e($error->getMessage()) . "\n\n");
            } else {
                self::reply($admin, self::e($error->getMessage()), [self::home()]);
            }
        } catch (Throwable $error) {
            error_log('[manual ledger telegram] ' . $error::class . ' ' . $error->getCode());
            self::reply($admin, 'عملیات کامل نشد. دوباره از منوی فروش دستی تلاش کنید.', [self::home()]);
        }
        return true;
    }

    private static function callback(PDO $pdo, string $admin, string $callback, array $draft): void
    {
        [, $operation, $key, $arg] = array_pad(explode(':', $callback, 4), 4, '');
        $page = ctype_digit($arg) ? max(1, min(9999, (int) $arg)) : 1;
        switch ($operation) {
            case 'menu':
                self::store($pdo, $admin);
                self::reply($admin, "🧾 <b>فروش دستی مدیریت</b>", [
                    [['🆕 فروش دستی', 'new'], ['🔄 تمدید دستی', 'renew']],
                    [['👥 مشتریان دستی', 'people:all:1'], ['📊 گزارش', 'report']],
                    [['↩️ بازگشت به مدیریت', 'adm_hub_main']],
                ]);
                return;
            case 'report':
                self::store($pdo, $admin);
                $report = ManualLedger::report($pdo);
                $text = "📊 <b>گزارش دفتر کل دستی</b>\n\n"
                    . 'فروش تحویل‌شده: <b>' . self::money($report['sales_delivered']) . "</b> تومان\n"
                    . 'وصول: <b>' . self::money($report['collections']) . "</b> تومان\n"
                    . 'بدهی: <b>' . self::money($report['debt']) . '</b> تومان' . ($report['creditor'] ? ' (بستانکار)' : '') . "\n\n"
                    . "این سه عدد لزوماً برابر نیستند چون بدهی اولیه و تعدیل دستی هم وجود دارند.";
                self::reply($admin, $text, [[['↩️ بازگشت', 'menu']]]);
                return;
            case 'new':
                $panels = ManualSaleProvisioning::panels($pdo);
                if ($panels === []) {
                    throw new InvalidArgumentException('موقعیت فعال برای صدور اشتراک در دسترس نیست.');
                }
                $draft = ['id' => bin2hex(random_bytes(8)), 'command_key' => bin2hex(random_bytes(16)),
                    'stage' => 'sale_person_search'];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'renew':
                $draft = ['id' => bin2hex(random_bytes(8)), 'command_key' => bin2hex(random_bytes(16)),
                    'stage' => 'renew_search'];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'lookup':
                if (!in_array($key, ['sale', 'renew', 'people'], true)) {
                    break;
                }
                $draft = ['id' => bin2hex(random_bytes(8)), 'command_key' => bin2hex(random_bytes(16)),
                    'stage' => match ($key) {'sale' => 'sale_person_search', 'renew' => 'renew_search', default => 'people_search'}];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'people':
                self::peopleList($pdo, $admin, $draft, $key === 'debt' ? 'debt' : 'all', $page, '');
                return;
            case 'person':
                self::showPerson($pdo, $admin, $key, $draft, $page);
                return;
            case 'personnew':
                $draft = ['id' => bin2hex(random_bytes(8)), 'stage' => 'person_new_name',
                    'create_token' => bin2hex(random_bytes(16)), 'source' => $key === 'people' ? 'people' : 'sale',
                    'command_key' => $draft['command_key'] ?? bin2hex(random_bytes(16))];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'pnewok':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'person_new_name' || empty($draft['pending_name'])) {
                    throw new InvalidArgumentException('این دکمه قدیمی است. دوباره شخص جدید بسازید.');
                }
                self::createPersonAndRoute($pdo, $admin, $draft);
                return;
            case 'spick':
                if (($draft['id'] ?? '') !== $key || !in_array($draft['stage'] ?? '', ['sale_person_matches', 'sale_person_search'], true)) {
                    throw new InvalidArgumentException('این دکمه قدیمی است. مشتری را دوباره جست‌وجو کنید.');
                }
                $person = ManualPeople::person($pdo, $arg);
                if ($person === null) {
                    throw new InvalidArgumentException('پروندهٔ مشتری پیدا نشد.');
                }
                $draft['person'] = $person['id'];
                $draft['person_name'] = $person['display_name'];
                $panels = ManualSaleProvisioning::panels($pdo);
                if ($panels === []) {
                    throw new InvalidArgumentException('موقعیت فعال برای صدور اشتراک در دسترس نیست.');
                }
                if (count($panels) === 1) {
                    $draft['panel'] = $panels[0]['code_panel'];
                    $draft['panel_name'] = $panels[0]['name_panel'];
                    $draft['stage'] = 'sale_username';
                } else {
                    $draft['stage'] = 'sale_panel';
                }
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'spanel':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'sale_panel') {
                    throw new InvalidArgumentException('این دکمه قدیمی است. موقعیت را دوباره انتخاب کنید.');
                }
                $selected = null;
                foreach (ManualSaleProvisioning::panels($pdo) as $panel) {
                    if ($panel['code_panel'] === $arg) {
                        $selected = $panel;
                        break;
                    }
                }
                if ($selected === null) {
                    throw new InvalidArgumentException('موقعیت انتخاب‌شده در دسترس نیست.');
                }
                $draft['panel'] = $selected['code_panel'];
                $draft['panel_name'] = $selected['name_panel'];
                $draft['stage'] = 'sale_username';
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'rsel':
                $subscription = ManualSales::validId($key) ? ManualSales::subscription($pdo, $key) : null;
                if ($subscription === null) {
                    throw new InvalidArgumentException('اشتراک پیدا نشد.');
                }
                $owner = ManualPeople::ownerForSubscription($pdo, $subscription['id'], $admin);
                $draft = ['id' => bin2hex(random_bytes(8)), 'command_key' => bin2hex(random_bytes(16)),
                    'stage' => 'renew_volume', 'subscription' => $subscription['id'],
                    'username' => $subscription['username'], 'panel_name' => $subscription['panel_name'], 'person' => $owner];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'rpick':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'renew_matches'
                    || !isset($draft['matches'][$arg])) {
                    throw new InvalidArgumentException('این دکمه قدیمی است. اشتراک را دوباره جست‌وجو کنید.');
                }
                $selected = $draft['matches'][$arg];
                $draft['subscription'] = $selected['id'];
                $draft['username'] = $selected['username'];
                $draft['panel_name'] = $selected['panel_name'];
                $draft['person'] = $selected['person_id'] ?? ManualPeople::ownerForSubscription($pdo, (string) $selected['id'], $admin);
                $draft['stage'] = 'renew_volume';
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'sfinish':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'sale_review') {
                    self::reply($admin, 'این درخواست قبلاً ثبت شده است؛ سفارش تکراری ساخته نشد.', [self::home()]);
                    return;
                }
                $order = ManualSaleService::sale($pdo, self::provider(), $admin, [
                    'person_id' => $draft['person'], 'panel' => $draft['panel'], 'username' => $draft['username'],
                    'volume' => $draft['volume'], 'days' => $draft['days'], 'price' => $draft['price'],
                    'command_key' => $draft['command_key'],
                ]);
                self::store($pdo, $admin);
                $debt = ManualLedger::balance($pdo, (string) $draft['person']);
                $text = ($order['state'] === 'delivered' ? '✅ سفارش ثبت و تحویل شد.' : '⏳ سفارش ثبت و منتظر تأیید تحویل است.')
                    . "\n\n👤 " . self::e((string) $draft['person_name']) . "\n📦 <code>" . self::e((string) $draft['username']) . "</code>"
                    . "\n💰 " . self::money((int) $draft['price']) . " تومان"
                    . self::accountSummary($pdo, (string) $draft['person']);
                self::reply($admin, $text, [
                    [['👥 پروندهٔ مشتری', 'person:' . $draft['person'] . ':1']],
                    [['🆕 فروش دستی دیگر', 'new'], ['🔄 تمدید دستی', 'renew']],
                    self::home(),
                ]);
                return;
            case 'rfinish':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'renew_review') {
                    self::reply($admin, 'این درخواست قبلاً ثبت شده است؛ تمدید تکراری ساخته نشد.', [self::home()]);
                    return;
                }
                $order = ManualSaleService::renew($pdo, self::provider(), $admin, [
                    'subscription_id' => $draft['subscription'], 'volume' => $draft['volume'],
                    'days' => $draft['days'], 'price' => $draft['price'], 'command_key' => $draft['command_key'],
                ]);
                self::store($pdo, $admin);
                $debt = ManualLedger::balance($pdo, (string) $draft['person']);
                $text = ($order['state'] === 'delivered' ? '✅ تمدید ثبت و تحویل شد.' : '⏳ تمدید ثبت شد و منتظر تأیید تحویل است.')
                    . "\n\n📦 <code>" . self::e((string) $draft['username']) . '</code>'
                    . "\n💰 " . self::money((int) $draft['price']) . " تومان"
                    . self::accountSummary($pdo, (string) $draft['person']);
                self::reply($admin, $text, [
                    [['👥 پروندهٔ مشتری', 'person:' . $draft['person'] . ':1']],
                    [['🔄 تمدید دستی دیگر', 'renew'], ['🆕 فروش دستی', 'new']],
                    self::home(),
                ]);
                return;
            case 'pay':
                if (ManualPeople::find($pdo, $key) === null) {
                    throw new InvalidArgumentException('پرونده پیدا نشد.');
                }
                $draft = ['id' => bin2hex(random_bytes(8)), 'command_key' => bin2hex(random_bytes(16)),
                    'flow' => 'pay', 'stage' => 'pay_amount', 'person' => $key];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'payorder':
                if (($draft['id'] ?? '') !== $arg || ($draft['stage'] ?? '') !== 'pay_order' || ($draft['flow'] ?? '') !== 'pay') {
                    throw new InvalidArgumentException('این دکمه قدیمی است. پرداخت را دوباره شروع کنید.');
                }
                if ($key === 'none') {
                    $draft['order_id'] = null;
                } else {
                    $order = ManualSales::validId($key) ? ManualSales::find($pdo, $key) : null;
                    if ($order === null || $order['state'] !== 'delivered' || $order['person_id'] !== $draft['person']) {
                        throw new InvalidArgumentException('سفارش انتخاب‌شده برای این پرونده معتبر نیست.');
                    }
                    $draft['order_id'] = $key;
                }
                $draft['stage'] = 'pay_reason';
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'payok':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'pay_confirm') {
                    self::reply($admin, 'این درخواست قبلاً ثبت شده است؛ پرداخت تکراری ثبت نشد.', [self::home()]);
                    return;
                }
                $result = ManualSaleService::recordPayment($pdo, $admin, (string) $draft['person'], (int) $draft['amount'],
                    (string) $draft['command_key'], $draft['order_id'] ?? null, (string) ($draft['reason'] ?? ''), 'transfer');
                self::store($pdo, $admin);
                $notice = !$result['created'] ? 'این درخواست قبلاً ثبت شده است.'
                    : '✅ پرداخت ثبت شد.' . ((int) $result['credit'] > 0
                        ? ' مبلغ ' . self::money((int) $result['credit']) . ' تومان به اعتبار (بستانکار) اضافه شد.' : '');
                self::showPerson($pdo, $admin, (string) $draft['person'], [], 1, $notice);
                return;
            case 'inc':
            case 'dec':
                if (ManualPeople::find($pdo, $key) === null) {
                    throw new InvalidArgumentException('پرونده پیدا نشد.');
                }
                $draft = ['id' => bin2hex(random_bytes(8)), 'command_key' => bin2hex(random_bytes(16)),
                    'flow' => 'adjust', 'stage' => 'adj_amount', 'person' => $key,
                    'kind' => $operation === 'inc' ? 'manual_increase' : 'manual_decrease'];
                self::store($pdo, $admin, $draft);
                self::prompt($pdo, $admin, $draft);
                return;
            case 'adjok':
            case 'adjokc':
                if (($draft['id'] ?? '') !== $key || ($draft['stage'] ?? '') !== 'adj_confirm') {
                    self::reply($admin, 'این درخواست قبلاً ثبت شده است؛ تعدیل تکراری ثبت نشد.', [self::home()]);
                    return;
                }
                $allowCreditor = $operation === 'adjokc' || !empty($draft['allow_creditor']);
                $result = ManualSaleService::adjust($pdo, $admin, (string) $draft['person'], (string) $draft['kind'],
                    (int) $draft['amount'], (string) $draft['reason'], (string) $draft['command_key'], $allowCreditor);
                self::store($pdo, $admin);
                $notice = !$result['created'] ? 'این درخواست قبلاً ثبت شده است.'
                    : '✅ تعدیل دستی ثبت شد.' . (!empty($result['creditor']) ? ' حساب شخص اکنون بستانکار است.' : '');
                self::showPerson($pdo, $admin, (string) $draft['person'], [], 1, $notice);
                return;
            case 'cancel':
                self::store($pdo, $admin);
                self::reply($admin, 'عملیات لغو شد.', [self::home()]);
                return;
            case 'stepback':
                if (($draft['id'] ?? '') !== $key) {
                    throw new InvalidArgumentException('این دکمه قدیمی است.');
                }
                self::stepBack($pdo, $admin, $draft);
                return;
        }
        throw new InvalidArgumentException('این دکمه قدیمی است. صفحه را دوباره از منوی فروش دستی باز کنید.');
    }

    private static function input(PDO $pdo, string $admin, string $text, array $draft): void
    {
        $stage = $draft['stage'] ?? '';
        if ($stage === 'sale_person_search') {
            $term = trim($text);
            if ($term === '' || mb_strlen($term) > 120) {
                throw new InvalidArgumentException('نام یا شناسهٔ مشتری را تا ۱۲۰ نویسه بفرستید.');
            }
            $directory = ManualPeople::directory($pdo, $term, 'all', 'debt', 1, 8);
            $draft['term'] = $term;
            $draft['stage'] = 'sale_person_matches';
            self::store($pdo, $admin, $draft);
            $rows = [];
            foreach ($directory['items'] as $person) {
                $label = '👤 ' . mb_substr((string) $person['display_name'], 0, 24) . ' · '
                    . self::money((int) $person['debt']) . ' تومان' . ((int) $person['debt'] < 0 ? ' (بستانکار)' : '');
                $rows[] = [[mb_substr($label, 0, 72), 'spick:' . $draft['id'] . ':' . $person['id']]];
            }
            $text = $rows === [] ? 'مشتری‌ای با این عبارت پیدا نشد.' : 'مشتری مورد نظر را انتخاب کنید یا شخص جدید بسازید.';
            $rows[] = [['➕ افزودن شخص جدید', 'personnew:sale']];
            $rows[] = [['↩️ بازگشت', 'stepback:' . $draft['id']], ['❌ لغو', 'cancel']];
            self::reply($admin, $text, $rows);
            return;
        }
        if ($stage === 'renew_search') {
            $term = trim($text);
            if ($term === '' || mb_strlen($term) > 120) {
                throw new InvalidArgumentException('نام اشتراک یا نام شخص را تا ۱۲۰ نویسه بفرستید.');
            }
            $result = ManualSaleService::searchSubscriptions($pdo, $term, 1, 8);
            $draft['term'] = $term;
            $draft['matches'] = array_map(static fn (array $row): array => [
                'id' => $row['id'], 'username' => $row['username'], 'panel_name' => $row['panel_name'],
                'person_id' => $row['person_id'],
            ], $result['items']);
            $draft['stage'] = 'renew_matches';
            self::store($pdo, $admin, $draft);
            $rows = [];
            foreach ($draft['matches'] as $index => $match) {
                $rows[] = [[mb_substr('📦 ' . $match['username'] . ' · ' . $match['panel_name'], 0, 72), 'rpick:' . $draft['id'] . ':' . $index]];
            }
            $rows[] = [['↩️ بازگشت', 'stepback:' . $draft['id']], ['❌ لغو', 'cancel']];
            self::reply($admin, $rows === [] ? 'اشتراکی با این عبارت پیدا نشد.' : 'اشتراک مورد نظر را انتخاب کنید.', $rows);
            return;
        }
        if ($stage === 'people_search') {
            $term = trim($text);
            if ($term === '' || mb_strlen($term) > 120) {
                throw new InvalidArgumentException('نام یا شناسهٔ مشتری را تا ۱۲۰ نویسه بفرستید.');
            }
            self::peopleList($pdo, $admin, $draft, (string) ($draft['filter'] ?? 'all'), 1, $term);
            return;
        }
        if ($stage === 'person_new_name') {
            $name = ManualPeople::validateName($text);
            $similar = ManualPeople::similar($pdo, $name);
            $draft['pending_name'] = $name;
            if ($similar !== []) {
                self::store($pdo, $admin, $draft);
                $lines = 'نام مشابه وجود دارد. پرونده‌ها ادغام نمی‌شوند:';
                foreach ($similar as $person) {
                    $lines .= "\n• " . self::e((string) $person['display_name']) . ' <code>' . self::e((string) $person['id']) . '</code>';
                }
                self::reply($admin, $lines, [
                    [['➕ ساخت پروندهٔ مستقل جدید', 'pnewok:' . $draft['id']]],
                    [['↩️ بازگشت', 'stepback:' . $draft['id']], ['❌ لغو', 'cancel']],
                ]);
                return;
            }
            self::createPersonAndRoute($pdo, $admin, $draft);
            return;
        }
        if ($stage === 'sale_username') {
            $username = ManualSales::username($text);
            if ($username === null) {
                throw new InvalidArgumentException('نام اشتراک باید ۳ تا ۳۲ نویسهٔ انگلیسی باشد.');
            }
            $existing = ManualSaleService::existingSubscription($pdo, (string) ($draft['panel'] ?? ''), $username);
            if ($existing !== null) {
                self::store($pdo, $admin, $draft);
                self::reply($admin, 'این نام اشتراک قبلاً ثبت شده است.', [
                    [['🔄 تمدید همین اشتراک', 'rsel:' . $existing['id']]],
                    [['↩️ بازگشت', 'stepback:' . $draft['id']], ['❌ لغو', 'cancel']],
                ]);
                return;
            }
            $draft['username'] = $username;
            $draft['stage'] = 'sale_volume';
        } elseif ($stage === 'sale_volume' || $stage === 'renew_volume') {
            $draft['volume'] = ManualSales::number($text, 1, 100000)
                ?? throw new InvalidArgumentException('حجم را بین ۱ تا ۱۰۰۰۰۰ گیگابایت وارد کنید.');
            $draft['stage'] = $stage === 'sale_volume' ? 'sale_days' : 'renew_days';
        } elseif ($stage === 'sale_days' || $stage === 'renew_days') {
            $draft['days'] = ManualSales::number($text, 1, 3650)
                ?? throw new InvalidArgumentException('مدت را بین ۱ تا ۳۶۵۰ روز وارد کنید.');
            $draft['stage'] = $stage === 'sale_days' ? 'sale_price' : 'renew_price';
        } elseif ($stage === 'sale_price' || $stage === 'renew_price') {
            $draft['price'] = ManualSales::number($text, 0, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ را به تومان صحیح وارد کنید.');
            $draft['stage'] = $stage === 'sale_price' ? 'sale_review' : 'renew_review';
        } elseif ($stage === 'pay_amount') {
            $draft['amount'] = ManualSales::number($text, 1, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ پرداخت را به تومان صحیح وارد کنید.');
            $draft['stage'] = 'pay_order';
        } elseif ($stage === 'pay_reason') {
            $reason = trim($text) === '-' ? '' : ManualLedger::validateReason($text, false);
            $draft['reason'] = $reason;
            $draft['stage'] = 'pay_confirm';
        } elseif ($stage === 'adj_amount') {
            $draft['amount'] = ManualSales::number($text, 1, ManualSales::MAX_PRICE)
                ?? throw new InvalidArgumentException('مبلغ تعدیل را به تومان صحیح وارد کنید.');
            $draft['stage'] = 'adj_reason';
        } elseif ($stage === 'adj_reason') {
            $draft['reason'] = ManualLedger::validateReason($text, true);
            $draft['stage'] = 'adj_confirm';
        } elseif (in_array($stage, ['sale_review', 'renew_review', 'pay_order', 'pay_confirm', 'adj_confirm', 'sale_panel'], true)) {
            self::prompt($pdo, $admin, $draft);
            return;
        } else {
            self::store($pdo, $admin);
            self::reply($admin, 'از دکمه‌های همین بخش استفاده کنید.', [self::home()]);
            return;
        }
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function createPersonAndRoute(PDO $pdo, string $admin, array $draft): void
    {
        $name = (string) ($draft['pending_name'] ?? '');
        $person = ManualPeople::create($pdo, $name, $admin, 'bot:person:' . $draft['create_token']);
        if (($draft['source'] ?? 'sale') === 'people') {
            self::store($pdo, $admin);
            self::reply($admin, "✅ پروندهٔ مشتری ساخته شد.\n" . self::e($person['display_name']),
                [[['👥 مشاهدهٔ پرونده', 'person:' . $person['id'] . ':1']], [['👥 مشتریان دستی', 'people:all:1']], self::home()]);
            return;
        }
        $draft['person'] = $person['id'];
        $draft['person_name'] = $person['display_name'];
        unset($draft['pending_name'], $draft['create_token']);
        $panels = ManualSaleProvisioning::panels($pdo);
        if ($panels === []) {
            throw new InvalidArgumentException('موقعیت فعال برای صدور اشتراک در دسترس نیست.');
        }
        if (count($panels) === 1) {
            $draft['panel'] = $panels[0]['code_panel'];
            $draft['panel_name'] = $panels[0]['name_panel'];
            $draft['stage'] = 'sale_username';
        } else {
            $draft['stage'] = 'sale_panel';
        }
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function stepBack(PDO $pdo, string $admin, array $draft): void
    {
        $stage = $draft['stage'] ?? '';
        $previous = match ($stage) {
            'sale_person_matches', 'sale_panel', 'sale_username', 'sale_volume' => 'sale_person_search',
            'renew_matches' => 'renew_search',
            'sale_days' => 'sale_volume',
            'sale_price' => 'sale_days',
            'sale_review' => 'sale_price',
            'renew_volume' => 'renew_search',
            'renew_days' => 'renew_volume',
            'renew_price' => 'renew_days',
            'renew_review' => 'renew_price',
            'people_search' => 'people:all:1',
            'person_new_name' => ($draft['source'] ?? '') === 'people' ? 'people:all:1' : 'new',
            'pay_amount', 'adj_amount' => 'person:' . ($draft['person'] ?? '') . ':1',
            'pay_order' => 'pay_amount',
            'pay_reason' => 'pay_order',
            'pay_confirm' => 'pay_reason',
            'adj_reason' => 'adj_amount',
            'adj_confirm' => 'adj_reason',
            default => 'menu',
        };
        if (in_array($previous, ['new', 'menu'], true) || str_contains($previous, ':')) {
            self::callback($pdo, $admin, ManualSaleConversation::CALLBACK_PREFIX . $previous, $draft);
            return;
        }
        $draft['stage'] = $previous;
        if (in_array($previous, ['sale_person_search', 'renew_search'], true)) {
            $draft['command_key'] = $draft['command_key'] ?? bin2hex(random_bytes(16));
        }
        self::store($pdo, $admin, $draft);
        self::prompt($pdo, $admin, $draft);
    }

    private static function prompt(PDO $pdo, string $admin, array $draft, string $prefix = ''): void
    {
        $id = (string) ($draft['id'] ?? '');
        $rows = [];
        $nav = [['↩️ بازگشت', 'stepback:' . $id], ['❌ لغو', 'cancel']];
        $text = match ($draft['stage'] ?? '') {
            'sale_person_search' => 'نام یا شناسهٔ مشتری را بفرستید. اعداد فارسی و عربی هم پذیرفته می‌شوند.',
            'renew_search' => 'نام اشتراک یا نام مشتری را برای تمدید بفرستید.',
            'people_search' => 'نام یا شناسهٔ مشتری را برای جست‌وجو بفرستید.',
            'sale_panel' => "موقعیت صدور اشتراک را انتخاب کنید.\nمشتری: " . self::e((string) ($draft['person_name'] ?? '')),
            'sale_username' => 'نام اشتراک را به انگلیسی (۳ تا ۳۲ نویسه) بفرستید.\nمشتری: ' . self::e((string) ($draft['person_name'] ?? ''))
                . '\nموقعیت: ' . self::e((string) ($draft['panel_name'] ?? '')),
            'sale_volume', 'renew_volume' => 'حجم را به گیگابایت بفرستید.',
            'sale_days', 'renew_days' => 'مدت اعتبار را به روز بفرستید.',
            'sale_price', 'renew_price' => 'مبلغ نهایی را به تومان بفرستید. برای سفارش رایگان صفر وارد کنید.',
            'sale_review' => "<b>بازبینی فروش دستی</b>\n\n👤 " . self::e((string) ($draft['person_name'] ?? ''))
                . "\n📍 " . self::e((string) ($draft['panel_name'] ?? ''))
                . "\n📦 <code>" . self::e((string) ($draft['username'] ?? '')) . '</code>'
                . "\n📊 " . (int) ($draft['volume'] ?? 0) . ' گیگابایت · ' . (int) ($draft['days'] ?? 0) . ' روز'
                . "\n💰 " . self::money((int) ($draft['price'] ?? 0)) . ' تومان'
                . self::accountSummary($pdo, (string) ($draft['person'] ?? '')),
            'renew_review' => "<b>بازبینی تمدید دستی</b>\n\n📦 <code>" . self::e((string) ($draft['username'] ?? '')) . '</code>'
                . "\n📊 " . (int) ($draft['volume'] ?? 0) . ' گیگابایت · ' . (int) ($draft['days'] ?? 0) . ' روز'
                . "\n💰 " . self::money((int) ($draft['price'] ?? 0)) . ' تومان'
                . self::accountSummary($pdo, (string) ($draft['person'] ?? '')),
            'person_new_name' => 'نام شخص جدید را بفرستید.',
            'pay_amount' => 'مبلغ پرداخت را به تومان بفرستید.\nشخص: ' . self::e((string) ($draft['person'] ?? '')),
            'pay_order' => 'پرداخت به کدام سفارش تعلق دارد؟ بدون ارجاع یعنی تخصیص FIFO به قدیمی‌ترین سفارش باز.',
            'pay_reason' => 'توضیح یا شمارهٔ پیگیری پرداخت را بفرستید. برای بدون توضیح «-» بفرستید.',
            'pay_confirm' => "<b>تأیید پرداخت</b>\n\nمبلغ: " . self::money((int) ($draft['amount'] ?? 0)) . " تومان\n"
                . 'سفارش: ' . (($draft['order_id'] ?? null) !== null ? '<code>' . self::e((string) $draft['order_id']) . '</code>' : 'تخصیص FIFO')
                . "\nتوضیح: " . self::e((string) (($draft['reason'] ?? '') !== '' ? $draft['reason'] : '—')),
            'adj_amount' => (($draft['kind'] ?? '') === 'manual_increase' ? 'مبلغ افزایش دستی بدهی' : 'مبلغ کاهش دستی بدهی') . ' را به تومان بفرستید.',
            'adj_reason' => 'دلیل تعدیل دستی را تا ۲۵۰ نویسه و بدون لینک بفرستید.',
            'adj_confirm' => self::adjustConfirmText($pdo, $draft),
            default => 'مقدار خواسته‌شده را بفرستید.',
        };
        if (($draft['stage'] ?? '') === 'sale_panel') {
            foreach (array_slice(ManualSaleProvisioning::panels($pdo), 0, 8) as $panel) {
                $rows[] = [[mb_substr('📍 ' . $panel['name_panel'], 0, 60), 'spanel:' . $id . ':' . $panel['code_panel']]];
            }
        } elseif (($draft['stage'] ?? '') === 'sale_review') {
            $rows[] = [['✅ تأیید و ایجاد اشتراک', 'sfinish:' . $id, 'success']];
        } elseif (($draft['stage'] ?? '') === 'renew_review') {
            $rows[] = [['✅ تأیید و تمدید', 'rfinish:' . $id, 'success']];
        } elseif (($draft['stage'] ?? '') === 'pay_order') {
            $rows[] = [['بدون ارجاع (FIFO)', 'payorder:none:' . $id]];
            foreach (array_slice(ManualPeople::openOrders($pdo, (string) $draft['person']), 0, 8) as $order) {
                $rows[] = [[mb_substr('📦 ' . $order['username'] . ' · مانده ' . self::money((int) $order['remaining']), 0, 64),
                    'payorder:' . $order['id'] . ':' . $id]];
            }
        } elseif (($draft['stage'] ?? '') === 'pay_confirm') {
            $rows[] = [['✅ تأیید ثبت پرداخت', 'payok:' . $id, 'success']];
        } elseif (($draft['stage'] ?? '') === 'adj_confirm') {
            $balance = ManualLedger::balance($pdo, (string) $draft['person']);
            $creditor = ($draft['kind'] ?? '') === 'manual_decrease' && $balance - (int) ($draft['amount'] ?? 0) < 0;
            $rows[] = $creditor
                ? [['✅ تأیید با برچسب بستانکار', 'adjokc:' . $id, 'success']]
                : [['✅ تأیید ثبت تعدیل', 'adjok:' . $id, 'success']];
        }
        $rows[] = $nav;
        self::reply($admin, $prefix . $text, $rows);
    }

    private static function accountSummary(PDO $pdo, string $personId): string
    {
        if ($personId === '' || ManualPeople::find($pdo, $personId) === null) {
            return '';
        }
        $balance = ManualLedger::balance($pdo, $personId);
        $credit = ManualLedger::personCredit($balance);
        if ($credit > 0) {
            return "\n💳 اعتبار فعلی: " . self::money($credit) . ' تومان (بستانکار؛ پیش از دریافت وجه جدید بررسی کنید)';
        }
        return "\n💳 بدهی فعلی: " . self::money($balance) . ' تومان';
    }

    private static function adjustConfirmText(PDO $pdo, array $draft): string
    {
        $balance = ManualLedger::balance($pdo, (string) $draft['person']);
        $amount = (int) ($draft['amount'] ?? 0);
        $increase = ($draft['kind'] ?? '') === 'manual_increase';
        $text = ($increase ? '<b>تأیید افزایش دستی بدهی</b>' : '<b>تأیید کاهش دستی بدهی</b>')
            . "\n\nمبلغ: " . self::money($amount) . " تومان\nدلیل: " . self::e((string) ($draft['reason'] ?? ''))
            . "\nبدهی فعلی: " . self::money($balance) . ' تومان';
        if (!$increase && $balance - $amount < 0) {
            $text .= "\n\n⚠️ این کاهش بیشتر از بدهی است و حساب را بستانکار می‌کند. برای ادامه تأیید صریح لازم است.";
        }
        return $text;
    }

    private static function peopleList(PDO $pdo, string $admin, array $draft, string $filter, int $page, string $term): void
    {
        $result = ManualPeople::directory($pdo, $term, $filter === 'debt' ? 'debtors' : 'all', 'name', $page, 8);
        $draft['stage'] = 'people_search';
        $draft['term'] = $term;
        $draft['filter'] = $filter;
        self::store($pdo, $admin, $draft);
        $rows = [];
        foreach ($result['items'] as $person) {
            $label = '👤 ' . mb_substr((string) $person['display_name'], 0, 24) . ' · '
                . self::money((int) $person['debt']) . ' تومان' . ((int) $person['debt'] < 0 ? ' (بستانکار)' : '');
            $rows[] = [[mb_substr($label, 0, 72), 'person:' . $person['id'] . ':' . $result['page']]];
        }
        $nav = [];
        if ($result['page'] > 1) {
            $nav[] = ['◀️ قبلی', 'people:' . $filter . ':' . ($result['page'] - 1)];
        }
        if ($result['more']) {
            $nav[] = ['▶️ بعدی', 'people:' . $filter . ':' . ($result['page'] + 1)];
        }
        if ($nav !== []) {
            $rows[] = $nav;
        }
        $rows[] = [[$filter === 'debt' ? '📋 همهٔ مشتریان' : '💳 فقط بدهکاران', 'people:' . ($filter === 'debt' ? 'all' : 'debt') . ':1']];
        $rows[] = [['🔎 جست‌وجوی مشتری', 'lookup:people'], ['➕ مشتری جدید', 'personnew:people']];
        $rows[] = [['↩️ بازگشت', 'menu']];
        self::reply($admin, "<b>مشتریان دستی</b>\nنام / تعداد اشتراک / بدهی"
            . ($filter === 'debt' ? "\nفیلتر: فقط بدهکاران" : '')
            . ($result['items'] === [] ? "\nمشتری‌ای در این صفحه نیست." : ''), $rows);
    }

    private static function showPerson(PDO $pdo, string $admin, string $personId, array $draft, int $backPage, string $prefix = ''): void
    {
        $profile = ManualPeople::person($pdo, $personId);
        if ($profile === null) {
            throw new InvalidArgumentException('پروندهٔ مشتری پیدا نشد.');
        }
        $transactions = ManualLedger::transactions($pdo, $personId, '', 1, 5);
        $orders = ManualPeople::orders($pdo, $personId, 1, 3);
        $subscriptions = ManualPeople::subscriptions($pdo, $personId);
        $debt = (int) $profile['debt'];
        $text = "👥 <b>پروندهٔ مشتری</b>\n\nنام: " . self::e((string) $profile['display_name'])
            . "\nشناسه: <code>" . self::e((string) $profile['id']) . '</code>'
            . "\nتعداد اشتراک فعلی: " . (int) $profile['subscriptions_count']
            . "\n💳 " . ($debt < 0 ? 'بستانکار' : 'بدهی') . ': <b>' . self::money($debt) . ' تومان</b>';
        if ($profile['needs_naming']) {
            $text .= "\n⚠️ این پرونده نیازمند نام‌گذاری است.";
        }
        $credit = ManualLedger::personCredit($debt);
        if ($credit > 0) {
            $text .= "\n⚠️ اعتبار شخص: " . self::money($credit) . ' تومان (بستانکار؛ پیش از دریافت وجه جدید بررسی کنید)';
        }
        foreach (array_slice($subscriptions, 0, 3) as $subscription) {
            $text .= "\n\n📦 <code>" . self::e((string) $subscription['username']) . '</code> · ' . self::e((string) $subscription['panel_name']);
        }
        foreach ($orders['items'] as $order) {
            $text .= "\n🧾 " . self::e((string) $order['username']) . ' · ' . self::money((int) $order['amount'])
                . ' تومان · ' . self::e((string) $order['status_label'])
                . ' · تخصیص ' . self::money((int) ($order['allocated'] ?? 0))
                . ' · مانده ' . self::money((int) ($order['remaining'] ?? 0));
        }
        foreach ($transactions['items'] as $row) {
            $text .= "\n• " . self::e(ManualLedger::KINDS[$row['kind']] ?? '') . ' '
                . self::money((int) $row['amount']) . ' → مانده ' . self::money((int) $row['balance_after'])
                . (($row['reason'] ?? '') !== '' ? ' · ' . self::e((string) $row['reason']) : '');
        }
        $rows = [
            [['💵 ثبت پرداخت', 'pay:' . $personId], ['➕ افزایش بدهی', 'inc:' . $personId], ['➖ کاهش بدهی', 'dec:' . $personId]],
            [['↩️ مشتریان دستی', 'people:all:' . max(1, $backPage)], ['🏠 منوی فروش دستی', 'menu']],
        ];
        self::reply($admin, $prefix !== '' ? self::e($prefix) . "\n\n" . $text : $text, $rows);
    }

    private static function store(PDO $pdo, string $admin, ?array $state = null): void
    {
        if ($state === null) {
            $pdo->prepare("UPDATE user SET step='home', Processing_value='0' WHERE id=? AND step=?")->execute([$admin, self::STEP]);
        } else {
            $state['expires'] = time() + 1800;
            $pdo->prepare('UPDATE user SET step=?, Processing_value=? WHERE id=?')
                ->execute([self::STEP, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $admin]);
        }
        SelectCache::clearSelectCacheRow('user', 'id', $admin);
    }

    private static function provider(): object
    {
        return PanelSetup::rxEnsureManagePanel() ?? throw new InvalidArgumentException('اتصال به سامانهٔ ساخت اشتراک در دسترس نیست.');
    }

    private static function home(string $text = '🏠 فروش دستی مدیریت'): array
    {
        return [[$text, 'menu']];
    }

    private static function money(int|string $amount): string
    {
        return number_format((int) $amount);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function reply(string $admin, string $text, array $rows = []): void
    {
        $rows = $rows === [] ? [self::home()] : $rows;
        $keyboard = array_map(static fn (array $row): array => array_map(static fn (array $button): array => [
            'text' => $button[0], 'style' => $button[2] ?? 'primary', '_rxkeep' => true,
            'callback_data' => $button[1] === 'adm_hub_main' ? $button[1] : ManualSaleConversation::CALLBACK_PREFIX . $button[1],
        ], $row), $rows);
        Replies::nm_adminInstantReply($admin, $text, ['inline_keyboard' => $keyboard], 'HTML');
    }
}
