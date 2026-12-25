<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use InvalidArgumentException;

final class CheckoutChannels
{
    public const PURCHASE_KEY = 'getconfigafterpay|';

    public static function parse(string $config): array
    {
        $channels = json_decode($config, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($channels) || $channels === []) {
            throw new InvalidArgumentException('Checkout channels must be registered');
        }
        $sellerIds = [];
        $botIds = [];
        $registeredKeys = [];
        $forappAccounts = [];
        foreach ($channels as $name => $channel) {
            if (!is_array($channel)) {
                throw new InvalidArgumentException('Invalid checkout channel registration');
            }
            $sellerId = $channel['sellerId'] ?? null;
            $token = $channel['botToken'] ?? null;
            $offers = $channel['offers'] ?? null;
            $webOnly = ($channel['webOnly'] ?? false) === true;
            if ((array_key_exists('webOnly', $channel) && !is_bool($channel['webOnly']))
                || ($webOnly && array_intersect(['botToken', 'identityApp', 'webhookSecret'], array_keys($channel)))) {
                throw new InvalidArgumentException('A web-only storefront cannot register Telegram credentials');
            }
            if (!is_string($name) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $name)
                || !is_int($sellerId) || $sellerId <= 0 || isset($sellerIds[$sellerId])
                || (!$webOnly && (!is_string($token)
                || !preg_match('/\A([1-9][0-9]*):[A-Za-z0-9_-]+\z/', $token, $bot)
                || isset($botIds[$bot[1]]))) || !is_array($offers) || $offers === []) {
                throw new InvalidArgumentException('Invalid checkout channel registration');
            }
            if (array_key_exists('cardOwner', $channel)
                && ($webOnly || isset($channel['registrationOwner']) || !is_int($channel['cardOwner'])
                    || $channel['cardOwner'] < 1 || $channel['cardOwner'] > 9007199254740991
                    || !isset($channel['webhookSecret']) || $name === 'primary'
                    || $name === getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true))) {
                throw new InvalidArgumentException('Invalid transfer owner');
            }
            if (array_key_exists('managedOwner', $channel)
                && (!$webOnly || $name === 'primary' || !is_int($channel['managedOwner'])
                    || $channel['managedOwner'] < 1 || $channel['managedOwner'] > 9007199254740991)) {
                throw new InvalidArgumentException('Invalid managed bot owner');
            }
            // Orders, tickets and account mappings share the seller namespace.
            if (array_key_exists('registrationOwner', $channel)
                && ($webOnly || !isset($channel['webhookSecret'], $channel['brand'])
                    || !is_int($channel['registrationOwner']) || $channel['registrationOwner'] < 1
                    || $channel['registrationOwner'] > 9007199254740991
                    || strlen($bot[1]) > 16 || (int) $bot[1] > 9007199254740991
                    || $name === 'primary' || $name === getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true))) {
                throw new InvalidArgumentException('Invalid seller bot owner');
            }
            if (array_key_exists('customerWallet', $channel) && !is_bool($channel['customerWallet'])) {
                throw new InvalidArgumentException('Invalid customer wallet setting');
            }
            $sellerIds[$sellerId] = true;
            if (!$webOnly) {
                $botIds[$bot[1]] = true;
            }
            if (array_key_exists('identityApp', $channel)
                && (!is_string($channel['identityApp']) || !preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}(?:\/[A-Za-z][A-Za-z0-9_]{2,31})?\z/', $channel['identityApp']))) {
                throw new InvalidArgumentException('Invalid storefront identity app');
            }
            if (array_key_exists('paymentInstructions', $channel)
                && (!is_string($channel['paymentInstructions']) || trim($channel['paymentInstructions']) === ''
                    || strlen($channel['paymentInstructions']) > 1200 || !isset($channel['forappKey']))) {
                throw new InvalidArgumentException('Invalid storefront payment instructions');
            }
            foreach (['paymentSigningKey', 'reportKey', 'supportKey', 'platformSupportKey', 'webhookSecret', 'forappKey'] as $keyName) {
                if (array_key_exists($keyName, $channel)) {
                    $key = $channel[$keyName];
                    self::registerKey($registeredKeys, $key);
                }
            }
            if (array_key_exists('collaboratorReportKeys', $channel)) {
                if (!is_array($channel['collaboratorReportKeys'])) {
                    throw new InvalidArgumentException('Invalid report collaborators');
                }
                foreach ($channel['collaboratorReportKeys'] as $collaborator => $key) {
                    if (!is_string($collaborator) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $collaborator)) {
                        throw new InvalidArgumentException('Invalid report collaborator');
                    }
                    self::registerKey($registeredKeys, $key);
                }
            }
            if (array_key_exists('forappAccount', $channel) || array_key_exists('forappKey', $channel)) {
                $account = $channel['forappAccount'] ?? null;
                if (!is_string($account) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $account)
                    || !isset($channel['forappKey']) || isset($forappAccounts[$account])) {
                    throw new InvalidArgumentException('Invalid or shared Forapp collection account');
                }
                $forappAccounts[$account] = true;
            }
            foreach ($offers as $offer) {
                $target = $offer['target'] ?? null;
                $price = $offer['finalPrice'] ?? null;
                if (!is_string($target) || $target === '' || strlen(self::PURCHASE_KEY . $target) > 500
                    || !is_int($price) || $price <= 0
                    || (array_key_exists('wholesalePrice', $offer) && (!is_int($offer['wholesalePrice']) || $offer['wholesalePrice'] <= 0))) {
                    throw new InvalidArgumentException('Invalid checkout offer registration');
                }
                foreach (['loyaltyPoints', 'renewalLoyaltyPoints'] as $pointsKey) {
                    if (array_key_exists($pointsKey, $offer) && (!is_int($offer[$pointsKey]) || $offer[$pointsKey] < 0)) {
                        throw new InvalidArgumentException('Invalid checkout loyalty points');
                    }
                }
                if (array_key_exists('renewalPrice', $offer) || array_key_exists('renewalWholesalePrice', $offer)
                    || array_key_exists('renewalLoyaltyPoints', $offer)) {
                    $renewal = $offer['renewalPrice'] ?? null;
                    $wholesale = $offer['renewalWholesalePrice'] ?? null;
                    if (!is_int($renewal) || $renewal <= 0
                        || (($wholesale !== null || isset($offer['wholesalePrice'])) && (!is_int($wholesale) || $wholesale <= 0))) {
                        throw new InvalidArgumentException('Invalid checkout renewal pricing');
                    }
                }
            }
        }
        foreach ($channels as $name => $channel) {
            if (!array_key_exists('publicationSource', $channel)) continue;
            $source = $channel['publicationSource'];
            if (!is_string($source) || !isset($channels[$source]) || isset($channels[$source]['publicationSource'])
                || empty($channel['webOnly']) || !isset($channel['platformSupportKey'], $channel['supportKey'])) {
                throw new InvalidArgumentException('Invalid storefront publication destination');
            }
        }
        foreach ($channels as $name => $channel) {
            $channels[$name] = self::policy($name, $channel);
        }
        return $channels;
    }

    /** Apply after validating the original registration, including obsolete credentials. */
    private static function policy(string $name, array $channel): array
    {
        unset($channel['directSupport']);
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $owned = isset($channel['registrationOwner']) || isset($channel['managedOwner'])
            || isset($channel['publicationSource']) || isset($channel['cardOwner']);
        // Standalone direct stores have no reseller owner or parent channel.
        if (!$owned && ($name === $primary || (($channel['independentStore'] ?? false) === true
            && !getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)))) {
            return $channel;
        }
        foreach (array_keys($channel) as $key) {
            if (str_starts_with(strtolower((string) $key), 'forapp')) unset($channel[$key]);
        }
        unset($channel['customerWallet'], $channel['paymentSigningKey'], $channel['paymentInstructions']);
        $channel['manualCardOnly'] = true;
        return $channel;
    }

    private static function registerKey(array &$registeredKeys, mixed $key): void
    {
        if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key) || isset($registeredKeys[$key])) {
            throw new InvalidArgumentException('Invalid or shared checkout credential');
        }
        $registeredKeys[$key] = true;
    }

    public static function acceptsReportKey(array $channel, ?string $proof): bool
    {
        if ($proof === null) {
            return false;
        }
        if (isset($channel['reportKey']) && hash_equals($channel['reportKey'], $proof)) {
            return true;
        }
        foreach ($channel['collaboratorReportKeys'] ?? [] as $key) {
            if (hash_equals($key, $proof)) {
                return true;
            }
        }
        return false;
    }

    public static function directSupport(array $config): bool
    {
        return ($config['agentSetup'] ?? false) === true && isset($config['registrationOwner'], $config['identityApp'])
            && !empty($config['manualCardOnly']) && !isset($config['publicationSource']);
    }

    public static function brand(array $channel): ?array
    {
        if (!array_key_exists('brand', $channel)) {
            return null;
        }
        $brand = $channel['brand'];
        $name = $brand['name'] ?? null;
        $mark = $brand['mark'] ?? null;
        $accent = $brand['accent'] ?? null;
        if (!is_string($name) || !preg_match('/\A[^\x00-\x1f\x7f<>]{1,40}\z/u', trim($name))
            || !is_string($mark) || !preg_match('/\A[^\x00-\x1f\x7f<>]{1,2}\z/u', trim($mark))
            || !is_string($accent) || !preg_match('/\A#[0-9a-f]{6}\z/i', $accent)) {
            throw new InvalidArgumentException('Invalid checkout channel brand');
        }
        $result = ['name' => trim($name), 'mark' => trim($mark), 'accent' => strtolower($accent)];
        if (isset($channel['publicSlug'], $brand['appearance'])) $result['appearance'] = $brand['appearance'];
        if (!empty($channel['manualCardOnly'])) $result['paymentMethod'] = 'manual_card';
        return $result;
    }

    public static function catalog(array $channel): array
    {
        $offers = [];
        foreach ($channel['offers'] as $name => $offer) {
            $label = $offer['label'] ?? null;
            if ($label === null) {
                continue;
            }
            if (!is_string($label) || !preg_match('/\A[^\x00-\x1f\x7f<>]{1,60}\z/u', trim($label))) {
                throw new InvalidArgumentException('Invalid storefront offer label');
            }
            $offers[] = ['offer' => (string) $name, 'label' => trim($label), 'finalPrice' => $offer['finalPrice']];
        }
        return $offers;
    }
}
