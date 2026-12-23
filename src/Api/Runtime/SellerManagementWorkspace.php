<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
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
        bool $funding
    ): ?array {
        return Store::tx($db, static function () use (
            $db, $name, $channel, $actor, $sessionStart, $route, $plans, $funding
        ): ?array {
            if (!self::owns($db, $name, $channel, $actor)) return null;

            $seller = $channel['sellerId'];
            $credit = SellerCredit::statement($db, $seller);
            $brand = AgentShop::brand($db, $channel, CheckoutChannels::brand($channel) ?? ['name' => 'فروشگاه']);
            $preview = ['kind' => 'preview', 'route' => 'dealer/home', 'model' => [
                'values' => ['t1' => $brand['name'], 't2' => 'فروشگاه اشتراک'],
                'states' => ['n8' => ['hidden' => true]],
            ]];
            if ($route === self::SETTINGS) {
                $card = SellerTransfer::card($db, $seller);
                $cardReady = $card !== null && SellerTransfer::holder($db, $seller) !== null;
                return ['route' => self::SETTINGS, 'layout' => 'v32', 'actions' => [
                    'n6' => ['kind' => 'open', 'route' => 'owner/creditHub'],
                    'n11' => ['kind' => 'open', 'route' => 'owner/localPolicy'],
                    'n26' => $cardReady ? ['kind' => 'open', 'route' => 'owner/bank']
                        : ['kind' => 'owner-legacy', 'section' => 'transfer'],
                    'n52' => $preview,
                ], 'values' => [
                    't1' => 'اعتبار نمایندگی', 't2' => 'مانده، گردش و هشدار',
                    't3' => 'اختیارهای فروشگاه', 't4' => 'مقدار مؤثر و سقف‌ها',
                    't9' => 'کارت و پشتیبانی',
                    't10' => $card ? 'پایان ' . strtr(substr($card, -4), self::PERSIAN_DIGITS) : 'ثبت نشده',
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
                'n8' => $preview,
                'n27' => ['kind' => 'open', 'route' => SellerReceiptWorkspace::INBOX],
            ];
            if ($credit) $actions['n15'] = ['kind' => 'open', 'route' => 'owner/creditHub'];
            if ($funding && $creditReady && !$credit['suspended']) {
                $actions['n22'] = ['kind' => 'open', 'route' => 'owner/agencyFund'];
            }
            if ($canPurchase) {
                $actions['n23'] = ['kind' => 'owner-legacy', 'section' => 'shop'];
            }
            if ($plans) $actions['n38'] = ['kind' => 'open', 'route' => SellerPlanWorkspace::PRODUCTS];

            return ['route' => self::ROUTE, 'layout' => 'v32', 'states' => $states, 'actions' => $actions, 'values' => [
                't1' => 'مدیریت ' . $brand['name'],
                't2' => $canSell ? 'فروش فعال' : 'توقف فروش',
                't3' => 'اعتبار نمایندگی',
                't4' => self::amount($creditAvailable),
                't5' => 'تومان',
                't6' => 'قابل استفاده · نزد فراز',
                't7' => 'رزرو ' . self::amount($creditReady ? $credit['reservedToman'] : null) . ' تومان',
                't8' => 'واریزهای منتظر', 't9' => 'شارژ و خرید',
                't10' => self::amount(SellerTransfer::pending($db, $seller)),
                't13' => 'پلن‌های فروش', 't14' => 'قیمت و سود',
                't19' => 'فروش این نشست', 't20' => self::amount($sales['gross']),
                't21' => 'حاشیهٔ ناخالص', 't22' => self::amount($sales['margin']),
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

    private static function amount(int|string|null $toman): string
    {
        if ($toman === null) return '—';
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) $toman);
        return strtr($grouped, self::PERSIAN_DIGITS);
    }
}
