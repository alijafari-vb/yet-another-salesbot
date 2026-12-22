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
            if (!$credit) {
                return null;
            }

            // Keep the existing layout. Omit controls whose operations are not connected here.
            $states = [];
            foreach (['n18','n22','n37','n41','n59'] as $slot) {
                $states[$slot] = ['hidden' => true];
            }
            $model = ['route' => self::ROUTE, 'layout' => 'v32', 'states' => $states,
                'actions' => ['n12' => null, 'n40' => null]];
            if (!$credit['reconciled']) {
                $model['states']['n6'] = ['hidden' => true];
                return $model + ['message' => 'مانده نیازمند تطبیق مالی مرکز است.'];
            }
            if ($funding && !$credit['suspended']) {
                unset($model['states']['n18']);
                $model['actions']['n19'] = ['kind'=>'open','route'=>'owner/agencyFund'];
            }
            return $model + ['values' => [
                't1' => 'اعتبار قابل استفاده',
                't2' => $credit['suspended'] ? '۰' : self::amount($credit['purchaseCapacityToman']),
                't3' => 'تومان',
                't4' => 'بدهی ' . self::amount($credit['outstandingToman']) . ' تومان',
                't5' => $credit['suspended'] ? 'تعلیق اعتبار' : 'اعتبار فعال',
                't8' => self::amount($credit['prepaidToman']) . ' تومان',
                't9' => self::amount($credit['reservedToman']) . ' تومان',
                't10' => self::amount($credit['availableToman']) . ' تومان اعتبار بدهی',
                't11' => self::amount($credit['limitToman']) . ' تومان سقف بدهی',
            ]];
        });
    }

    private static function amount(int|string $toman): string
    {
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) $toman);
        return strtr($grouped, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }
}
