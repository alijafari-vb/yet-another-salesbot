<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerLocalPolicy;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class SellerCreditWorkspace
{
    public const ROUTE = 'owner/creditHub';

    /** Must be called under the transaction that uses this authority. */
    public static function shop(PDO $db, string $name, array $channels, ?array $owner, ?int $telegram): ?int
    {
        $channel = $channels[$name];
        if ($telegram !== null) {
            try {
                TransferDestination::ownerScope($db,$name,$channel,$telegram);
                return $channel['sellerId'];
            } catch (DomainException) {
                return null;
            }
        }
        $authority = $owner ? SellerLocalPolicy::webAuthority($db,$name,$channel['sellerId'],$channels,$owner) : null;
        return $authority[0] ?? null;
    }

    public static function read(PDO $db, string $name, array $channels, ?array $owner, ?int $telegram, bool $funding = false): ?array
    {
        return Store::tx($db, static function () use ($db,$name,$channels,$owner,$telegram,$funding): ?array {
            $shop = self::shop($db,$name,$channels,$owner,$telegram);
            if ($shop === null) return null;
            $credit = SellerCredit::statement($db, $shop);

            // Keep the existing layout. Omit controls whose operations are not connected here.
            $states = [];
            foreach (['n18','n22','n37','n41','n59'] as $slot) {
                $states[$slot] = ['hidden' => true];
            }
            $model = ['route' => self::ROUTE, 'layout' => 'v32', 'states' => $states,
                'actions' => ['n12' => null, 'n40' => null]];
            if (!$credit) {
                return $model + ['rows' => [],
                    'message' => 'حساب اعتبار نمایندگی هنوز تنظیم نشده است؛ برای فعال‌سازی با فروشگاه اصلی هماهنگ کنید.',
                    'values' => [
                        't1' => 'اعتبار قابل استفاده', 't2' => '۰', 't3' => 'تومان',
                        't4' => 'بدهی ۰ تومان', 't5' => 'اعتبار تنظیم نشده',
                        't8' => '۰ تومان', 't9' => '۰ تومان',
                        't10' => '۰ تومان اعتبار بدهی', 't11' => '۰ تومان سقف بدهی',
                        't12' => 'تنظیم نشده', 't13' => '۰ تومان پیش‌پرداخت', 't14' => '۰ تومان بدهی',
                    ], 'credit' => ['reconciled' => false, 'suspended' => false, 'ledger' => []]];
            }
            if (!$credit['reconciled']) {
                $model['states']['n6'] = ['hidden' => true];
                return $model + ['message' => 'مانده نیازمند تطبیق مالی مرکز است.'];
            }
            if ($funding && !$credit['suspended']) {
                unset($model['states']['n18']);
                $model['actions']['n19'] = ['kind'=>'open','route'=>$telegram === null ? 'web/agencyFund' : 'owner/agencyFund'];
                $model['actions']['n20'] = ['kind'=>'open',
                    'route'=>$telegram === null ? 'web/fundStatus' : 'owner/fundStatus'];
            }
            $rows = [];
            foreach (SellerCredit::movements($db, $shop) as $entry) {
                $label = match ($entry['kind']) {
                    'deposit' => 'شارژ پیش‌پرداخت', 'capture' => 'برداشت بهای عمده',
                    'settlement' => 'تسویهٔ بدهی', 'refund' => 'برگشت بهای عمده', default => 'گردش اعتبار',
                };
                $signed = $entry['kind'] === 'deposit' || $entry['kind'] === 'refund'
                    ? '+' . self::amount($entry['amountToman']) : '-' . self::amount($entry['amountToman']);
                $ref = $entry['invoiceId'] ?? $entry['reference'];
                $rows[] = ['label' => $label,
                    'detail' => substr((string) $ref, -12) . ' · ' . self::date($entry['recordedAt']),
                    'value' => $signed . ' تومان'];
            }
            return $model + ['rows' => $rows, 'values' => [
                't1' => 'اعتبار قابل استفاده',
                't2' => $credit['suspended'] ? '۰' : self::amount($credit['purchaseCapacityToman']),
                't3' => 'تومان',
                't4' => 'بدهی ' . self::amount($credit['outstandingToman']) . ' تومان',
                't5' => $credit['suspended'] ? 'تعلیق اعتبار' : 'اعتبار فعال',
                't8' => self::amount($credit['prepaidToman']) . ' تومان',
                't9' => self::amount($credit['reservedToman']) . ' تومان',
                't10' => self::amount($credit['availableToman']) . ' تومان اعتبار بدهی',
                't11' => self::amount($credit['limitToman']) . ' تومان سقف بدهی',
                't12' => $credit['reconciled'] ? 'تطبیق‌شده' : 'نیازمند تطبیق',
                't13' => self::amount($credit['prepaidToman']) . ' تومان پیش‌پرداخت',
                't14' => self::amount($credit['outstandingToman']) . ' تومان بدهی',
            ], 'credit' => [
                'reconciled' => $credit['reconciled'], 'suspended' => $credit['suspended'],
                'ledger' => SellerCredit::movements($db, $shop),
            ]];
        });
    }

    private static function amount(int|string $toman): string
    {
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) $toman);
        return strtr($grouped, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }

    private static function date(int $timestamp): string
    {
        return self::amount(date('Ymd', $timestamp));
    }
}
