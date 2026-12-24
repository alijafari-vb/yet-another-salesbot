<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\StorePolicy;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;

final class BankFundingWorkspace
{
    /** No bank detail is returned until a scoped, exact-amount request has been committed. */
    public static function handle(PDO $db, string $name, array $channels, string $customer, ?array $owner,
        ?int $telegram, array $payload): ?array
    {
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $channel = $channels[$primary] ?? [];
        $destination = BankFunding::destination($primary,$channel);
        $allowed = [BankFunding::WALLET,BankFunding::AGENCY,BankFunding::AGENCY_WEB,
            BankFunding::FUND_OWNER,BankFunding::FUND_WEB];
        if (!$destination || !in_array($payload['route'] ?? null,$allowed,true)) {
            return null;
        }
        $route = $payload['route'];
        $statusRoute = in_array($route,[BankFunding::FUND_OWNER,BankFunding::FUND_WEB],true);
        $input = $statusRoute ? self::statusInput($payload) : self::input($payload,$route);
        for ($attempt=1;;++$attempt) {
            try {
                return Store::tx($db, static function () use ($db,$primary,$channel,$destination,$name,$channels,$customer,$owner,$telegram,$route,$input,$statusRoute): ?array {
                    $scope = self::scope($db,$primary,$channel,$name,$channels,$customer,$owner,$telegram,$route);
                    if (!$scope) return null;
                    [$beneficiary,$balance] = $scope;
                    if ($statusRoute) {
                        $next = $route === BankFunding::FUND_WEB ? BankFunding::AGENCY_WEB : BankFunding::AGENCY;
                        return self::statusModel($db,$channel['sellerId'],$beneficiary,$route,$next,$destination,
                            $balance,time());
                    }
                    return BankFunding::workspace($db,$channel['sellerId'],$route === BankFunding::WALLET ? 'wallet':'agency',
                        $beneficiary,$customer,$destination,$input,$balance,PHP_INT_MAX-$balance,time(),$route);
                });
            } catch (PDOException $error) {
                if ($attempt >= 3 || $db->inTransaction() || !in_array($error->errorInfo[1] ?? null,[1020,1213],true)) {
                    throw $error;
                }
            }
        }
    }

    public static function routes(PDO $db, string $name, array $channels, string $customer, ?array $owner, ?int $telegram): array
    {
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $channel = $channels[$primary] ?? [];
        if (!BankFunding::destination($primary,$channel)) return [];
        return Store::tx($db, static function () use ($db,$primary,$channel,$name,$channels,$customer,$owner,$telegram): array {
            $routes = [];
            if (self::scope($db,$primary,$channel,$name,$channels,$customer,$owner,$telegram,BankFunding::WALLET)) {
                $routes[] = BankFunding::WALLET;
            }
            $web = $telegram === null && $owner !== null;
            $agency = $web ? BankFunding::AGENCY_WEB : BankFunding::AGENCY;
            $status = $web ? BankFunding::FUND_WEB : BankFunding::FUND_OWNER;
            if (self::scope($db,$primary,$channel,$name,$channels,$customer,$owner,$telegram,$agency)) {
                $routes[] = $agency;
                $routes[] = $status;
            }
            return $routes;
        });
    }

    private static function scope(PDO $db, string $primary, array $channel, string $name, array $channels,
        string $customer, ?array $owner, ?int $telegram, string $route): ?array
    {
        if ($route === BankFunding::WALLET) {
            if ($name !== $primary || ($channel['customerWallet'] ?? false) !== true) return null;
            $policy = StorePolicy::effective($db,$channel['sellerId'],false);
            if (!$policy['wallet'] || !$policy['deposit']) return null;
            return [$customer,CustomerWallet::balance($db,$channel['sellerId'],$customer)];
        }
        if (in_array($route,[BankFunding::AGENCY,BankFunding::FUND_OWNER],true) && $telegram === null) return null;
        if (in_array($route,[BankFunding::AGENCY_WEB,BankFunding::FUND_WEB],true) && $telegram !== null) return null;
        $shop = SellerCreditWorkspace::shop($db,$name,$channels,$owner,$telegram);
        if ($shop === null || $shop === $channel['sellerId']) return null;
        $credit = SellerCredit::statement($db,$shop);
        if (!$credit || !$credit['reconciled'] || $credit['suspended']) return null;
        return [(string)$shop,(int)$credit['purchaseCapacityToman']];
    }

    private static function statusInput(array $payload): array
    {
        if (($payload['funding'] ?? null) !== true || ($payload['context'] ?? null) !== []
            || ($payload['phase'] ?? null) !== 'read' || count($payload) !== 4) {
            Response::badRequest('Invalid funding status scope');
        }
        return ['phase'=>'read'];
    }

    private static function statusModel(PDO $db, int $tenant, string $beneficiary, string $route, string $nextRoute,
        array $destination, int $maximum, int $now): array
    {
        $history = BankFunding::agencyHistory($db,$tenant,$beneficiary);
        $rows = [];
        $latest = null;
        $active = false;
        $labels = ['paid'=>'وصول تأییدشده','expired'=>'مهلت گذشته','pending'=>'در انتظار تأیید وصول بانکی',
            'late_review'=>'وصول پس از مهلت در صف بررسی مرکز','partial_review'=>'دریافت جزئی در صف بررسی'];
        foreach ($history as $index => $entry) {
            $status = BankFunding::status($entry['state'],$entry['held'],$entry['expiresAt'],$entry['receivedToman'],$now);
            $label = $labels[$status] ?? $status;
            $detail = date('Y-m-d H:i',$entry['expiresAt']) . ' · مقصد ' . $destination['holder'];
            if ($status === 'partial_review') {
                $received = max(0,(int)$entry['receivedToman']);
                $remaining = max(0,(int)$entry['amountToman'] - $received);
                if ((int)$entry['amountToman'] > 0 && $received >= (int)$entry['amountToman']) {
                    $label = 'وصول کامل در صف بررسی';
                } else {
                    $label = 'دریافت جزئی در صف بررسی';
                    $detail .= ' · دریافت‌شده ' . self::amount($received) . ' تومان · مانده '
                        . self::amount($remaining) . ' تومان';
                }
            }
            if ($index === 0) $latest = ['status'=>$status,'label'=>$label] + $entry;
            if (in_array($status,['pending','late_review','partial_review'],true)) $active = true;
            $rows[] = ['label' => ($status === 'paid' ? 'شارژ' : 'درخواست') . ' ' . substr($entry['id'],-8)
                    . ' · ' . $label,
                'detail' => $detail,
                'value' => self::amount($entry['amountToman']) . ' تومان'];
        }
        $message = $latest === null ? 'درخواستی ثبت نشده است.'
            : 'آخرین درخواست: ' . ($latest['label'] ?? $latest['status']);
        $actions = [];
        if ($maximum > 0 && !$active) $actions['n11'] = ['kind'=>'open','route'=>$nextRoute];
        return ['route'=>$route,'layout'=>'v32','rows'=>$rows,'message'=>$message,
            'actions'=>$actions,
            'values'=>[
                't1'=>'پیگیری شارژ نمایندگی',
                't2'=>$latest === null ? '—' : self::amount($latest['amountToman']) . ' تومان',
                't3'=>$latest === null ? '—' : ($latest['label'] ?? ($labels[$latest['status']] ?? $latest['status'])),
                't4'=>'مقصد مرکزی ' . $destination['holder'],
                't5'=>'از اعتبار مشترک همین فروشگاه',
            ], 'fundingStatus'=>['current'=>$latest,'history'=>$history,'next'=>$nextRoute]];
    }

    private static function amount(int $value): string
    {
        return strtr(number_format($value,0,'','٬'), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }

    private static function input(array $payload, string $route): array
    {
        if (($payload['funding'] ?? null) !== true || ($payload['context'] ?? null) !== []) {
            Response::badRequest('Invalid funding scope');
        }
        $phase = $payload['phase'] ?? null;
        if ($phase === 'read' && count($payload) === 4) return ['phase'=>'read'];
        $reference = $payload['reference'] ?? null;
        if (!is_string($reference) || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $reference)) {
            Response::badRequest('Invalid funding reference');
        }
        $input = ['phase'=>$phase,'reference'=>str_replace('-','',$reference)];
        if ($phase === 'commit' && count($payload) === 6 && is_string($payload['token'] ?? null)
            && preg_match('/\A[a-f0-9]{32}\z/', $payload['token'])) {
            return $input + ['token'=>$payload['token']];
        }
        $wallet = $route === BankFunding::WALLET;
        $values = $payload['values'] ?? [];
        $key = $wallet ? 'sum':'wAmount';
        if ($phase === 'review' && count($payload) === 8 && ($payload['intent'] ?? null) === ($wallet ? 'toCharge3':'wcCreate')
            && ($payload['slot'] ?? null) === ($wallet ? 'n22':'n57')
            && is_array($values) && !array_diff(array_keys($values),[$key,'method'])
            && ($values['method'] ?? ($wallet ? 'manual':null)) === 'manual'
            && is_int($values[$key] ?? null) && $values[$key] > 0) {
            return $input + ['amount'=>$values[$key]];
        }
        Response::badRequest('Invalid funding action');
    }
}
