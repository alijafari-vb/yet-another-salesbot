<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\OwnerReport;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Orders\Checkout\StorePolicy;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\AgentShop;
use PDO;

/** Owner dashboard in the published 3.2 slot layout. */
final class SellerManagementWorkspace
{
    public const ROUTE = 'owner/manage';
    public const SETTINGS = 'owner/settings';
    public const OWNER_VIEW = 'owner/ownerView';
    public const ORDERS = 'owner/orders';
    public const TABS = [self::ROUTE, self::ORDERS, 'owner/people', 'owner/products', self::SETTINGS];
    public const EXTRA = [self::OWNER_VIEW];

    public static function available(PDO $db, string $name, array $channel, int $actor): bool
    {
        return Store::tx($db, static fn () => self::owns($db, $name, $channel, $actor));
    }

    private static function owns(PDO $db, string $name, array $channel, int $actor): bool
    {
        try {
            TransferDestination::ownerScope($db, $name, $channel, $actor);
            return true;
        } catch (DomainException) {
            return false;
        }
    }

    public static function read(
        PDO $db,
        string $name,
        array $channel,
        int $actor,
        int $sessionStart,
        string $route,
        bool $plans,
        bool $funding,
        string $orderStatus = 'all'
    ): ?array {
        return Store::tx($db, static function () use (
            $db, $name, $channel, $actor, $sessionStart, $route, $plans, $funding, $orderStatus
        ): ?array {
            if (!self::owns($db, $name, $channel, $actor)) return null;

            $seller = $channel['sellerId'];
            $credit = SellerCredit::statement($db, $seller);
            $brand = AgentShop::brand($db, $channel, CheckoutChannels::brand($channel) ?? ['name' => 'فروشگاه']);
            if ($route === self::OWNER_VIEW) {
                $customer = (string) $actor;
                $page = CheckoutSubscriptions::page($db, $seller, $customer, null, null, 25,
                    isset($channel['registrationOwner']) ? (int) $channel['registrationOwner'] : null);
                $active = 0;
                $used = 0;
                $limit = 0;
                foreach ($page['items'] as $item) {
                    if (($item['status'] ?? '') === 'active') $active++;
                    $used += (int) ($item['used_bytes'] ?? 0);
                    $limit += (int) ($item['limit_bytes'] ?? 0);
                }
                $catalog = CheckoutChannels::catalog($channel);
                return ['route' => self::OWNER_VIEW, 'layout' => 'v32',
                    'message' => 'نمای واقعی مشتری همین فروشگاه: برند، کاتالوگ و اشتراک شخصی مالک. خرید مستقیم روی حساب مالک غیرفعال است؛ خرید و تمدید را از کاتالوگ پلن‌ها یا حساب مشتری انجام دهید.',
                    'actions' => [
                        'n13' => ['kind' => 'open', 'route' => self::ROUTE],
                        'n15' => ['kind' => 'open', 'route' => 'owner/products'],
                        'n16' => ['kind' => 'open', 'route' => self::ROUTE],
                    ],
                    'values' => [
                        't1' => 'دید خریدار · ' . $brand['name'] . ' · ' . self::amount(count($catalog)) . ' پلن فعال',
                        't2' => self::amount($used) . ' از ' . ($limit > 0 ? self::amount($limit) : 'نامحدود'),
                    ],
                    'ownerView' => ['subscriptions' => count($page['items']), 'active' => $active,
                        'next' => $page['next'], 'restoreRoute' => self::ROUTE,
                        'brand' => $brand, 'catalog' => $catalog]];
            }
            if ($route === self::ORDERS) {
                $list = OwnerReport::orderList($db, $seller, $orderStatus);
                $rows = [];
                $repeat = [];
                foreach ($list['items'] as $item) {
                    $code = substr($item['invoice'], -8);
                    $customer = $item['customer'];
                    $shortCustomer = str_starts_with($customer, 'web:')
                        ? 'مشتری ' . substr($customer, -4) : 'مشتری ' . substr($customer, -4);
                    $status = self::statusLabel($item['status']);
                    $state = $item['problem'] ? 'نیازمند بررسی' : 'تکمیل‌شده';
                    $rows[] = ['label' => $code . ' · ' . $status,
                        'detail' => self::amount($item['amountToman']) . ' تومان · '
                            . ($item['paid'] ? 'پرداخت‌شده' : 'بدون پرداخت') . ' · ' . $shortCustomer,
                        'value' => $state];
                    $repeat[] = ['values' => [
                        't1' => 'سفارش ' . $code,
                        't2' => '#' . $code,
                        't3' => ' · ' . self::amount($item['amountToman']) . ' تومان · ' . $shortCustomer,
                        't4' => $state,
                    ], 'actions' => ['n12' => ['kind' => 'open', 'route' => SellerReceiptWorkspace::INBOX]],
                        'states' => ['n18' => ['tone' => $item['problem'] ? 'gold' : 'green']]];
                }
                return ['route' => self::ORDERS, 'layout' => 'v32', 'rows' => $rows,
                    'repeat' => ['n12' => $repeat],
                    'states' => ['n20' => ['hidden' => true], 'n25' => ['hidden' => true]],
                    'message' => $rows === [] ? 'در این فروشگاه سفارشی با این فیلتر ثبت نشده است.' : '',
                    'values' => [],
                    'actions' => [
                        'n7' => ['kind' => 'query', 'id' => 'all', 'selected' => $orderStatus === 'all'],
                        'n8' => ['kind' => 'query', 'id' => 'problem', 'selected' => $orderStatus === 'problem'],
                        'n9' => ['kind' => 'query', 'id' => 'all', 'selected' => false],
                        'n10' => ['kind' => 'query', 'id' => 'delivered', 'selected' => $orderStatus === 'delivered'],
                        'n12' => ['kind' => 'open', 'route' => SellerReceiptWorkspace::INBOX],
                        'n20' => ['kind' => 'open', 'route' => 'owner/report'],
                        'n25' => ['kind' => 'open', 'route' => SellerReceiptWorkspace::INBOX],
                    ],
                    'orders' => ['status' => $orderStatus,
                        'total' => $list['total'], 'problemCount' => $list['problemCount'],
                        'matchedCount' => $list['matchedCount'], 'counts' => $list['counts'],
                        'truncated' => $list['truncated']]];
            }
            if ($route === self::SETTINGS) {
                $card = SellerTransfer::card($db, $seller);
                $holder = SellerTransfer::holder($db, $seller);
                $cardReady = $card !== null && $holder !== null;
                $support = $brand['directSupport'] ?? '';
                return ['route' => self::SETTINGS, 'layout' => 'v32', 'actions' => [
                    'n6' => ['kind' => 'open', 'route' => 'owner/creditHub'],
                    'n11' => ['kind' => 'open', 'route' => 'owner/localPolicy'],
                    'n26' => $cardReady ? ['kind' => 'open', 'route' => 'owner/bank']
                        : ['kind' => 'owner-setup'],
                    'n52' => ['kind' => 'open', 'route' => self::OWNER_VIEW],
                ], 'values' => [
                    't1' => 'اعتبار نمایندگی', 't2' => 'مانده، گردش و هشدار',
                    't3' => 'اختیارهای فروشگاه', 't4' => 'مقدار مؤثر و سقف‌ها',
                    't9' => 'کارت و پشتیبانی',
                    't10' => $card ? 'کارت ' . $card . ($holder ? ' · ' . $holder : '') : 'ثبت نشده',
                    't13' => 'پشتیبانی تلگرام',
                    't14' => $support !== '' ? '@' . $support : 'ثبت نشده',
                    't17' => 'دید مشتری',
                ]];
            }
            $creditReady = $credit && $credit['reconciled'];
            $creditAvailable = $creditReady ? ($credit['suspended'] ? 0 : $credit['purchaseCapacityToman']) : null;
            $canPurchase = self::canPurchase($channel['offers'], $creditAvailable);
            $canSell = $canPurchase && StorePolicy::effective($db, $seller, true)['card']
                && SellerTransfer::card($db, $seller) !== null && SellerTransfer::holder($db, $seller) !== null;
            $sales = self::sales($db, $seller, $sessionStart);
            $states = $canSell ? [] : ['n7' => ['tone' => 'gold']];
            $actions = [
                'n8' => ['kind' => 'open', 'route' => self::OWNER_VIEW],
                'n15' => ['kind' => 'open', 'route' => 'owner/creditHub'],
                'n27' => ['kind' => 'open', 'route' => SellerReceiptWorkspace::INBOX],
            ];
            if ($funding && $creditReady && !$credit['suspended']) {
                $actions['n22'] = ['kind' => 'open', 'route' => 'owner/agencyFund'];
            } elseif ($plans) {
                $actions['n22'] = ['kind' => 'disabled'];
            }
            if ($plans) $actions['n38'] = ['kind' => 'open', 'route' => SellerPlanWorkspace::PRODUCTS];
            $message = '';
            if (!$credit) $message = 'حساب اعتبار نمایندگی هنوز ثبت نشده است؛ شارژ و فروش عمده در دسترس نیست.';
            elseif (!$credit['reconciled']) $message = 'مانده اعتبار نمایندگی نیازمند تطبیق مالی مرکز است.';
            elseif ($credit['suspended']) $message = 'اعتبار نمایندگی تعلیق شده است؛ برای پیگیری با فروشگاه اصلی تماس بگیرید.';
            elseif ($canPurchase && !$canSell) $message = 'برای فروش، کارت دریافت وجه و نام صاحب کارت را در تنظیمات کامل کنید.';
            elseif ($plans && $channel['offers'] === []) $message = 'هنوز نرخ یا پلن قابل عرضه‌ای برای این فروشگاه ثبت نشده است.';

            return ['route' => self::ROUTE, 'layout' => 'v32', 'states' => $states, 'actions' => $actions,
                'message' => $message, 'values' => [
                't1' => 'مدیریت ' . $brand['name'],
                't2' => $canSell ? 'فروش فعال' : 'توقف فروش',
                't3' => 'اعتبار نمایندگی',
                't4' => $creditAvailable === null ? 'نامعلوم' : self::amount($creditAvailable),
                't5' => 'تومان',
                't6' => $creditAvailable === null ? 'حساب اعتبار تنظیم نشده' : 'قابل استفاده · نزد فراز',
                't7' => 'رزرو ' . ($creditReady ? self::amount($credit['reservedToman']) . ' تومان' : 'نامعلوم'),
                't8' => 'واریزهای منتظر', 't9' => 'شارژ و خرید',
                't10' => self::amount(SellerTransfer::pending($db, $seller)),
                't13' => 'پلن‌های فروش', 't14' => 'قیمت و سود',
                't19' => 'فروش این نشست', 't20' => self::amount($sales['gross'] ?? 0),
                't21' => 'حاشیهٔ ناخالص', 't22' => $sales['margin'] === null ? 'نامعلوم' : self::amount($sales['margin']),
            ]];
        });
    }

    private static function canPurchase(array $offers, int|string|null $capacity): bool
    {
        foreach ($offers as $offer) {
            $cost = $offer['wholesalePrice'] ?? 0;
            if ($cost > 0 && $capacity !== null && $capacity >= $cost) return true;
        }
        return false;
    }

    /** Gross payments and recognized wholesale cost for the signed Mini App session. */
    private static function sales(PDO $db, int $seller, int $sessionStart): array
    {
        $read = $db->prepare("SELECT COALESCE(SUM(p.amount_toman), 0) AS gross,
            CASE WHEN COUNT(p.invoice_id) = COUNT(h.invoice_id)
                THEN COALESCE(SUM(CAST(p.amount_toman AS DECIMAL(32,0)) - h.amount_toman), 0)
                ELSE NULL END AS margin
            FROM checkout_seller_payment p
            JOIN checkout_seller_invoice i ON i.id=p.invoice_id
            JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=p.tenant_id
            LEFT JOIN checkout_seller_credit_hold h ON h.invoice_id=p.invoice_id AND h.tenant_id=p.tenant_id AND h.state='captured'
            WHERE p.tenant_id=? AND p.received_at>=?");
        $read->execute([$seller, $sessionStart]);
        return $read->fetch(PDO::FETCH_ASSOC);
    }

    private const PERSIAN_DIGITS = ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹'];

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'delivered' => 'تحویل‌شده',
            'expired' => 'منقضی',
            'ready_for_delivery' => 'آمادهٔ تحویل',
            default => $status === '' ? 'نامعلوم' : $status,
        };
    }

    private static function amount(int|string|null $toman): string
    {
        if ($toman === null) return 'نامعلوم';
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) $toman);
        return strtr($grouped, self::PERSIAN_DIGITS);
    }
}
