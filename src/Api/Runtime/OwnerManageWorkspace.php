<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

/**
 * Read model of the seller bot owner's management home in design 3.2.
 * Only the registered owner of an active seller bot on the Mini App surface is authorized.
 * Tiles whose source is not connected yet stay hidden; a control is bound only when its
 * destination route exists. Nothing here announces owner/manage in the brand response.
 */
final class OwnerManageWorkspace
{
    public const ROUTE = 'owner/manage';

    public static function read(PDO $db, string $name, array $channels, ?array $owner, ?int $telegram): ?array
    {
        if ($telegram === null || !isset($channels[$name])) {
            return null;
        }
        return Store::tx($db, static function () use ($db, $name, $channels, $owner, $telegram): ?array {
            $shop = SellerCreditWorkspace::shop($db, $name, $channels, $owner, $telegram);
            if ($shop === null) {
                return null;
            }
            $channel = $channels[$name];
            $brand = CheckoutChannels::brand($channel);
            $credit = SellerCredit::statement($db, $shop);
            $primaryName = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
            $primary = CheckoutChannels::brand($channels[$primaryName] ?? [])['name'] ?? null;
            $values = [
                't1' => $brand['name'] ?? '',
                't2' => 'بات فعال',
                't8' => 'واریزهای منتظر',
                't9' => 'شارژ و خرید',
                't10' => self::number(SellerTransfer::pending($db, $shop)),
                't11' => 'مشتریان',
                't12' => 'اشتراک، کیف پول و پیگیری',
            ];
            // Owner orders, stock, partial delivery, session totals, reports, growth and
            // broadcasting are not connected to this screen yet.
            $states = [
                'n54' => ['hidden' => true],
                'n66' => ['hidden' => true],
                'n87' => ['hidden' => true],
            ];
            $actions = [
                'n8' => null, 'n15' => null, 'n22' => null, 'n23' => null, 'n27' => null, 'n33' => null,
                'n38' => null, 'n43' => null, 'n48' => null, 'n67' => null, 'n72' => null,
                'n77' => null, 'n82' => null, 'n88' => null, 'n92' => null,
            ];
            if ($credit === null) {
                $states['n12'] = ['hidden' => true];
            } else {
                $values['t3'] = 'اعتبار نمایندگی';
                $values['t4'] = $credit['suspended'] ? '۰' : self::number($credit['purchaseCapacityToman']);
                $values['t5'] = 'تومان';
                $values['t6'] = 'قابل استفاده' . ($primary !== null ? ' · نزد ' . $primary : '');
                $values['t7'] = 'رزرو ' . self::number($credit['reservedToman']) . ' تومان';
                $actions['n15'] = ['kind' => 'open', 'route' => 'owner/creditHub'];
            }
            return ['route' => self::ROUTE, 'layout' => 'v32', 'values' => $values,
                'actions' => $actions, 'states' => $states];
        });
    }

    private static function number(int|string $value): string
    {
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) $value);
        return strtr($grouped, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}
