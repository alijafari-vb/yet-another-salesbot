<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSales;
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
            if (in_array($draft['stage'] ?? '', ['name', 'volume', 'days', 'price', 'payment', 'preview', 'debt_price', 'debt_preview'], true)) {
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
                    [['📥 افزودن به فروش دستی', 'lookup:debt_attach']],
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
                if (!in_array($key, ['orders', 'unpaid', 'paid', 'review', 'sale', 'renew_orders', 'debt', 'subs', 'renew', 'debt_attach'], true)) {
                    break;
                }
                $back = match ($key) {
                    'subs' => $draft['subBack'] ?? 'subs:recent:clear',
                    'renew', 'debt_attach' => 'menu',
                    default => $draft['orderBack'] ?? 'orders:all:0',
                };
                self::store($pdo, $admin, ['stage' => 'lookup', 'lookup' => $key, 'orderBack' => $draft['orderBack'] ?? 'orders:all:0']);
                self::reply($admin, !in_array($key, ['subs', 'renew', 'debt_attach'], true) ? 'کد سفارش، شناسه یا نام اشتراک را بفرستید.'
                    : 'نام، شناسه یا لینک اشتراک را بفرستید.', [[['↩️ بازگشت', $back]]]);
                return;
            case 'orders':
                [$number, $sort] = array_pad(explode('.', $arg, 2), 2, 'recent');
                self::orders($pdo, $admin, $key, min(9999, max(0, (int) $number)), $draft, $sort);
                return;
            case 'subs':
                if ($arg === 'clear') {
                    unset($draft['lookup'], $draft['term']);
                }
                self::subscriptions($pdo, $admin, $key, $page, $draft);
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
            $events = ManualSales::history($pdo, $id, $page);
            $text = "<b>سوابق مالی سفارش</b> <code>$id</code>";
            foreach (array_slice($events, 0, 8) as $event) {
                $text .= "\n\n" . self::eventText($event);
            }
            $nav = self::pagination('history:' . $id, $page, count($events));
            $nav[] = [['↩️ بازگشت به سفارش', 'view:' . $id]];
            self::reply($admin, $text . ($events === [] ? "\nسابقه‌ای ثبت نشده است." : ''), $nav);
            return;
        }
        if ($operation === 'pay' || $operation === 'amount') {
            if (ManualSales::needsSettlementReview($order)) {
                throw new InvalidArgumentException(ManualSales::AMOUNT_REVIEW_REQUIRED);
            }
            if ($order['state'] !== 'delivered' || ($operation === 'pay' && ManualSales::settlementAmount($order['amount']) === 0)) {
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
            } else {
                self::orders($pdo, $admin, 'search', 0, $draft);
            }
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
            if ($stage !== 'browse' && $stage !== 'matches') {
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
            default => 'موقعیت صدور را انتخاب کنید.',
        };
        $rows = [];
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
        $rows[] = [['↩️ مرحلهٔ قبل', 'stepback:' . $id]];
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
        self::store($pdo, $admin, array_replace($draft, ['stage' => 'browse', 'subBack' => 'subs:' . $sort . ':' . $page]));
        $subs = ManualSaleProvisioning::overview($pdo, $term, $sort, $page);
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
        $rows[] = [['🔎 جست‌وجوی اشتراک دستی', 'lookup:subs']];
        $rows[] = [['📥 افزودن به فروش دستی', 'lookup:debt_attach']];
        $rows[] = [['↩️ بازگشت', $term !== '' || $sort !== 'recent' ? 'subs:recent:clear' : 'menu']];
        self::reply($admin, "<b>اشتراک‌های دستی</b>\nروز و حجم از آخرین بررسی · بدهی به تومان" . ($subs === [] ? "\nاشتراکی در این صفحه نیست." : ''), $rows);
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
        if (($live['link'] ?? $sub['link']) !== null) {
            $rows[] = [['🔗 ارسال لینک و QR', 'subshare:' . $sub['id']]];
        }
        $rows[] = [['🗑 حذف اشتراک', 'delsub:' . $sub['id'], 'danger']];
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
        $recordedPayment = ManualSales::recordedPayment($order);
        $settlementReview = ManualSales::needsSettlementReview($order);
        $recoveryReview = ManualSaleProvisioning::needsRecoveryAmountReview($order);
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
        $review = ManualSaleProvisioning::reviewMessage($order);
        if ($review !== null) {
            $text .= "\n\nℹ️ " . $review;
        }
        if ($settlementReview) {
            $text .= "\n\nℹ️ " . ManualSales::AMOUNT_REVIEW_REQUIRED;
        }
        if (!$delivered && $recordedPayment !== null) {
            $text .= "\n\n💵 " . $recordedPayment;
        }
        $rows = [];
        if (in_array($order['state'], ['review', 'provisioning'], true)) {
            if (!$recoveryReview) $rows[] = [['🔍 بررسی نتیجه از پنل', 'verify:' . $id]];
            if ($recoveryReview || $recordedPayment !== null || (int) $order['payment_revision'] > 0) {
                $rows[] = [['📜 سوابق مالی', 'history:' . $id . ':0']];
            }
        }
        if ($delivered) {
            if (!$settlementReview) {
                $changes = [['✏️ تغییر مبلغ', 'amount:' . $id]];
                if (ManualSales::settlementAmount($order['amount']) > 0) {
                    $changes[] = [$paid ? '↪️ ابطال دریافت' : '💵 ثبت دریافت وجه', 'pay:' . $id];
                }
                $rows[] = $changes;
            }
            $rows[] = [['📜 سوابق مالی', 'history:' . $id . ':0'], ['📦 جزئیات اشتراک', 'sub:' . $sub['id'] . ':' . $id]];
        }
        if (in_array($order['state'], ['delivered', 'failed'], true)) {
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
        $title = match ($event['action']) {
            'received' => 'ثبت دریافت ' . self::money($event['amount']),
            'reversed' => 'ابطال دریافت ' . self::money(ltrim((string) $event['amount'], '-')),
            default => 'اصلاح مبلغ از ' . self::money($event['old_amount']) . ' به ' . self::money($event['new_amount']),
        };
        return $title . ' تومان · مدیر <code>' . self::escape($event['actor_id']) . '</code> · ' . date('Y/m/d H:i', (int) $event['occurred_at'])
            . "\n" . self::escape($event['reason']);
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

    private static function provider(): object
    {
        return PanelSetup::rxEnsureManagePanel() ?? throw new InvalidArgumentException('اتصال به سامانهٔ ساخت اشتراک در دسترس نیست.');
    }

    private static function money(int|string $amount): string
    {
        return ManualSales::formatAmount($amount);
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
