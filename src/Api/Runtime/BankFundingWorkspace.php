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
        if (!$destination || !in_array($payload['route'] ?? null,[BankFunding::WALLET,BankFunding::AGENCY],true)) {
            return null;
        }
        $route = $payload['route'];
        $input = self::input($payload,$route);
        for ($attempt=1;;++$attempt) {
            try {
                return Store::tx($db, static function () use ($db,$primary,$channel,$destination,$name,$channels,$customer,$owner,$telegram,$route,$input): ?array {
                    $scope = self::scope($db,$primary,$channel,$name,$channels,$customer,$owner,$telegram,$route);
                    if (!$scope) return null;
                    [$beneficiary,$balance] = $scope;
                    return BankFunding::workspace($db,$channel['sellerId'],$route === BankFunding::WALLET ? 'wallet':'agency',
                        $beneficiary,$customer,$destination,$input,$balance,PHP_INT_MAX-$balance,time());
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
            foreach ([BankFunding::WALLET,BankFunding::AGENCY] as $route) {
                if (self::scope($db,$primary,$channel,$name,$channels,$customer,$owner,$telegram,$route)) $routes[] = $route;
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
        $shop = SellerCreditWorkspace::shop($db,$name,$channels,$owner,$telegram);
        if ($shop === null || $shop === $channel['sellerId']) return null;
        $credit = SellerCredit::statement($db,$shop);
        if (!$credit || !$credit['reconciled'] || $credit['suspended']) return null;
        return [(string)$shop,(int)$credit['purchaseCapacityToman']];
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
