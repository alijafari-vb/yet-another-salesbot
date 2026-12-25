<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;

final class CheckoutOffers
{
    /** Resolve the server-side offer for a customer authenticated by the calling channel. */
    public static function quote(PDO $pdo, array $channel, string $customer, string $reference, string $offerName,
        ?string $source, int $now, ?string $subscriptionName = null, ?string $rateVersion = null): array
    {
        $seller = $channel['sellerId'];
        $offer = $channel['offers'][$offerName] ?? null;
        $currentVersion = isset($channel['planVersion']) && is_string($channel['planVersion']) && $channel['planVersion'] !== ''
            ? $channel['planVersion'] : null;
        if ($rateVersion !== null && $currentVersion !== null && !hash_equals($currentVersion, $rateVersion)) {
            return ['status' => 'stale_version', 'rateVersion' => $currentVersion];
        }
        if ($offer === null) {
            return ['status' => 'not_found'];
        }
        if ($source !== null) {
            $renewal = self::renewal($pdo, $seller, $customer, $source, $channel);
            if ($renewal === null || $renewal['summary']['offer'] !== $offerName) {
                return ['status' => 'not_found'];
            }
            $terms = $renewal['plan'];
            $operation = CheckoutRenewals::KEY . $source;
            $price = $offer['renewalPrice'];
            $wholesale = $offer['renewalWholesalePrice'] ?? null;
        } else {
            $routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true);
            $terms = $routes ? CheckoutDeliveryRouter::plan($routes, $seller, $offer['target']) : null;
            if ($terms === null) {
                return ['status' => 'unavailable'];
            }
            if ($terms['driver'] === 'rebecca' && isset($offer['renewalPrice'])) {
                $terms['renewalEnabled'] = true;
            }
            if (isset($offer['managedPlan'])) $terms['sellerOffer'] = $offerName;
            $operation = CheckoutChannels::PURCHASE_KEY . $offer['target'];
            $price = $offer['finalPrice'];
            $wholesale = $offer['wholesalePrice'] ?? null;
        }
        $pointsKey = $source === null ? 'loyaltyPoints' : 'renewalLoyaltyPoints';
        if ($subscriptionName !== null && $source === null) $terms['subscriptionName'] = $subscriptionName;
        if ($currentVersion !== null) {
            $terms['rateVersion'] = $currentVersion;
            $terms['version'] = $currentVersion;
        }
        if ($wholesale !== null) $terms['costToman'] = (int) $wholesale;
        if ($source !== null && isset($offer['renewalWholesalePrice'])) $terms['renewCostToman'] = (int) $offer['renewalWholesalePrice'];
        $draft = CheckoutDrafts::open($pdo, $seller, $customer, $reference, $operation, $price, $now, $terms,
            $channel['forappAccount'] ?? null, $wholesale, $offer[$pointsKey] ?? null);
        if ($draft) {
            $saved = json_decode($draft['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
            if (isset($terms['sellerOffer']) && ($saved['sellerOffer'] ?? null) !== $terms['sellerOffer']) return ['status' => 'conflict'];
            if ($subscriptionName !== null && $source === null && ($saved['subscriptionName'] ?? null) !== $subscriptionName) {
                return ['status' => 'conflict'];
            }
        }
        return $draft === null ? ['status' => 'conflict'] : ['status' => 'ok', 'draft' => $draft];
    }

    public static function renewal(PDO $pdo, int $seller, string $customer, string $invoice, array $channel): ?array
    {
        $source = CheckoutRenewals::source($pdo, $seller, $customer, $invoice);
        if ($source === null) {
            return null;
        }
        $plan = json_decode($source['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
        $target = substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY));
        foreach ($channel['offers'] as $name => $offer) {
            if (isset($plan['sellerOffer']) && (string) $name !== $plan['sellerOffer']) continue;
            if (!isset($plan['sellerOffer']) && isset($offer['managedPlan']) && empty($offer['legacyPlan'])) continue;
            if ($offer['target'] === $target && isset($offer['renewalPrice'])) {
                return ['plan' => $plan, 'summary' => [
                    'offer' => (string) $name, 'finalPrice' => $offer['renewalPrice'], 'durationDays' => $plan['durationDays'],
                ]];
            }
        }
        return null;
    }
}
