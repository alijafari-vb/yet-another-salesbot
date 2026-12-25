<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Wallet\Balance\ResellerCredit;
use PDO;

/** Only the retail presentation is editable. Routes and wholesale terms come from the server. */
final class SellerPlans
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_plan_catalog (
            tenant_id BIGINT UNSIGNED NOT NULL, owner_id BIGINT UNSIGNED NOT NULL,
            revision BIGINT UNSIGNED NOT NULL, plans LONGTEXT NOT NULL,
            changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (tenant_id,revision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function channel(PDO $db, array $channel): array
    {
        if (!CheckoutChannels::directSupport($channel)) return $channel;
        $state = self::snapshot($db, $channel, false);
        $channel['offers'] = $state['offers'];
        $channel['planVersion'] = $state['version'] ?? '';
        return $channel;
    }

    public static function autoLabel(int $gb, int $days): string
    {
        return strtr("{$gb} گیگابایت · {$days} روزه", ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹']);
    }

    private static function cleanName($value): string
    {
        if (!is_string($value)) throw new DomainException();
        $name = trim($value);
        if ($name === '') return '';
        if (mb_strlen($name) > 60 || preg_match('/[\x00-\x1f\x7f<>]/u', $name)) throw new DomainException();
        return $name;
    }

    private static function snapshot(PDO $db, array $channel, bool $lock): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $empty = ['offers' => [], 'version' => '', 'items' => [], 'rates' => [], 'revision' => 0, 'plans' => []];
        $user = $db->prepare('SELECT agent,expire,User_Status FROM user WHERE id=?' . $suffix);
        $user->execute([$channel['registrationOwner']]);
        $row = $user->fetch(PDO::FETCH_ASSOC);
        if (!$row || !isset(ResellerCredit::LEVELS[$row['agent']]) || strtolower($row['User_Status']) === 'block'
            || ($row['expire'] !== null && (int) $row['expire'] <= time())) {
            if ($lock) throw new DomainException();
            return $empty;
        }
        $read = $db->prepare('SELECT * FROM seller_plan_catalog WHERE tenant_id=? ORDER BY revision DESC LIMIT 1' . $suffix);
        $read->execute([$channel['sellerId']]);
        $stored = $read->fetch(PDO::FETCH_ASSOC);
        if ($stored && (string) $stored['owner_id'] !== (string) $channel['registrationOwner']) {
            if ($lock) throw new DomainException();
            return $empty;
        }
        $revision = (int) ($stored['revision'] ?? 0);
        $plans = $stored ? json_decode($stored['plans'], true, 6, JSON_THROW_ON_ERROR) : [];
        $routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '{}';
        $templates = $rates = $offers = $items = [];
        foreach ($channel['offers'] as $name => $offer) {
            try {
                $route = CheckoutDeliveryRouter::plan($routes, $channel['sellerId'], $offer['target']);
            } catch (\InvalidArgumentException|\JsonException) {
                // A route outage must not close access to past receipts or orders.
                if ($lock && !$stored) throw new DomainException();
                break;
            }
            $prices = $offer['agentPrices'][$row['agent']] ?? $offer;
            $cost = $prices['wholesalePrice'] ?? null;
            $renew = isset($offer['renewalPrice']) ? ($prices['renewalWholesalePrice'] ?? 0) : null;
            if (!$route || $route['driver'] !== 'rebecca' || !is_int($cost) || $cost < 1
                || ($renew !== null && (!is_int($renew) || $renew < 1))
                || $route['dataLimitBytes'] < 1 || $route['dataLimitBytes'] % 1073741824) continue;
            $gb = intdiv($route['dataLimitBytes'], 1073741824);
            $days = $route['durationDays'];
            ksort($route);
            $binding = hash('sha256', json_encode([$offer['target'], $route], JSON_THROW_ON_ERROR));
            $templates[$name] = compact('gb','days','cost','renew','binding');
            $key = "$gb/$days";
            $rates[$key] = array_key_exists($key, $rates) ? null : ['template' => (string) $name] + $templates[$name];
            if (!$stored) {
                $plans[] = ['id' => (string) $name, 'template' => (string) $name, 'binding' => $binding,
                    'price' => $offer['finalPrice'], 'enabled' => true, 'original' => true, 'legacy' => true];
            }
        }
        $rates = array_values(array_filter($rates));
        foreach ($plans as $plan) {
            if (!empty($plan['archived'])) continue;
            $id = $plan['id'];
            $rate = $templates[$plan['template']] ?? null;
            if (($rate['binding'] ?? null) !== $plan['binding']) $rate = null;
            $price = $plan['price'];
            $active = false;
            $loss = false;
            $label = self::autoLabel((int) ($rate['gb'] ?? 0), (int) ($rate['days'] ?? 0));
            $renewPrice = $price;
            if ($rate) {
                $offer = $channel['offers'][$plan['template']];
                $offer['wholesalePrice'] = $rate['cost'];
                $offer['finalPrice'] = $price;
                $customName = isset($plan['name']) && is_string($plan['name']) ? trim($plan['name']) : '';
                if ($customName !== '') {
                    $label = $customName;
                } elseif (empty($plan['original'])) {
                    $label = self::autoLabel((int) $rate['gb'], (int) $rate['days']);
                } else {
                    $label = trim((string) ($offer['label'] ?? $label));
                }
                if (array_key_exists('renewPrice', $plan)) {
                    $renewPrice = (int) $plan['renewPrice'];
                } elseif (!empty($plan['original'])) {
                    $renewPrice = (int) ($offer['renewalPrice'] ?? $price);
                }
                $offer['label'] = $label;
                if ($rate['renew'] !== null) $offer['renewalPrice'] = $renewPrice;
                if ($rate['renew'] !== null) $offer['renewalWholesalePrice'] = $rate['renew'];
                $saleLoss = $price < $rate['cost'];
                $renewLoss = $rate['renew'] !== null && $renewPrice < $rate['renew'];
                $loss = $saleLoss || $renewLoss;
                $active = $plan['enabled'] && !$loss;
                if ($active) {
                    $offer['managedPlan'] = true;
                    $offer['legacyPlan'] = !empty($plan['legacy']);
                    $offers[$id] = $offer;
                }
            }
            $item = compact('id','price','active') + [
                'enabled' => $plan['enabled'],
                'renewPrice' => $rate ? ($offer['renewalPrice'] ?? null) : null,
                'name' => isset($plan['name']) ? (string) $plan['name'] : '',
                'label' => $label,
                'loss' => $loss,
                'needsReview' => $loss && !empty($plan['enabled']),
            ] + ($rate ?? []);
            if ($rate) {
                $item['profit'] = $price - $rate['cost'];
                $item['renewProfit'] = $rate['renew'] !== null ? $renewPrice - $rate['renew'] : null;
            }
            $items[] = $item;
        }
        $version = substr(hash('sha256', json_encode([$channel['sellerId'], $revision, $templates, $plans], JSON_THROW_ON_ERROR)), 0, 16);
        return compact('plans','revision','version','rates','items','offers');
    }

    public static function handle(PDO $db, string $name, array $channel, string $actor, array $data, bool $workspace = false): array
    {
        if (!CheckoutChannels::directSupport($channel) || $actor !== (string) $channel['registrationOwner']) throw new DomainException();
        return Store::tx($db, static function () use ($db, $name, $channel, $actor, $data, $workspace): array {
            if ($workspace) TransferDestination::ownerScope($db,$name,$channel,(int)$actor);
            $state = self::snapshot($db, $channel, true);
            if (!$workspace && SellerBotRegistry::status($db, $name, $channel, true) !== 'active') throw new DomainException();
            if ($data !== ['planAction' => 'list']) {
                $plans = self::change($state, $data);
                $db->prepare('INSERT INTO seller_plan_catalog (tenant_id,owner_id,revision,plans) VALUES (?,?,?,?)')
                    ->execute([$channel['sellerId'], $channel['registrationOwner'], $state['revision'] + 1, json_encode($plans, JSON_THROW_ON_ERROR)]);
                $state = self::snapshot($db, $channel, true);
            }
            $public = array_intersect_key($state, array_flip(['version','rateVersion','items','rates']));
            $public['rateVersion'] = $state['version'];
            foreach (['items','rates'] as $group) {
                foreach ($public[$group] as $i => $entry) unset($public[$group][$i]['template'], $public[$group][$i]['binding']);
            }
            return $public;
        });
    }

    private static function change(array $state, array $data): array
    {
        $op = $data['planAction'] ?? null;
        $fields = ['planAction','version','id'];
        if ($op === 'save') $fields = array_merge($fields, ['gb','days','price','name','renewPrice']);
        if (array_diff(array_keys($data), $fields) || ($data['version'] ?? null) !== $state['version']
            || !is_string($id = $data['id'] ?? null)) throw new DomainException();
        $plans = $state['plans'];
        $index = array_search($id, array_column($plans, 'id'), true);
        $adding = $op === 'save' && $id === '';
        if (!$adding && ($index === false || !empty($plans[$index]['archived']))) throw new DomainException();
        if ($adding || $op === 'clone') {
            if (count($state['items']) >= 50 || count($plans) >= 1000) throw new DomainException();
            $id = 'p' . bin2hex(random_bytes(7));
        }
        if ($op === 'save') {
            foreach (['gb','days','price'] as $field) {
                if (!is_int($data[$field] ?? null) || $data[$field] < 1 || $data[$field] > 99999999999) throw new DomainException();
            }
            $name = array_key_exists('name', $data) ? self::cleanName($data['name']) : null;
            $renewPrice = array_key_exists('renewPrice', $data) ? $data['renewPrice'] : null;
            if ($renewPrice !== null && (!is_int($renewPrice) || $renewPrice < 1 || $renewPrice > 99999999999)) throw new DomainException();
            foreach ($state['rates'] as $rate) {
                if ($rate['gb'] !== $data['gb'] || $rate['days'] !== $data['days']) continue;
                if ($data['price'] < max($rate['cost'], $rate['renew'] ?? 0)) throw new DomainException();
                if ($renewPrice !== null && $renewPrice < ($rate['renew'] ?? $rate['cost'])) throw new DomainException();
                $entry = ['id' => $id, 'template' => $rate['template'], 'binding' => $rate['binding'],
                    'price' => $data['price'], 'legacy' => !$adding && !empty($plans[$index]['legacy']),
                    'enabled' => $adding || $plans[$index]['enabled']];
                if ($name !== null) {
                    if ($name !== '') $entry['name'] = $name;
                } elseif (!$adding && !empty($plans[$index]['name'])) {
                    $entry['name'] = $plans[$index]['name'];
                }
                if ($renewPrice !== null) $entry['renewPrice'] = $renewPrice;
                $plans[$adding ? count($plans) : $index] = $entry;
                return $plans;
            }
            throw new DomainException();
        }
        if ($op === 'clone') {
            $plans[] = ['id' => $id, 'enabled' => false] + $plans[$index];
        } elseif ($op === 'archive') {
            $plans[$index]['archived'] = true;
        } elseif ($op === 'toggle') {
            $plans[$index]['enabled'] = !$plans[$index]['enabled'];
        } elseif ($op === 'up' || $op === 'down') {
            $next = $index;
            do {
                $next += $op === 'up' ? -1 : 1;
            } while (!empty($plans[$next]['archived']));
            if (!isset($plans[$next])) throw new DomainException();
            [$plans[$index], $plans[$next]] = [$plans[$next], $plans[$index]];
        } else throw new DomainException();
        return $plans;
    }
    /** Human-readable reasons why no wholesale rate is currently offerable. */
    public static function diagnose(PDO $db, array $channel): array
    {
        $reasons = [];
        try {
            $user = $db->prepare('SELECT agent,expire,User_Status FROM user WHERE id=?');
            $user->execute([$channel['registrationOwner'] ?? 0]);
            $row = $user->fetch(PDO::FETCH_ASSOC);
            if (!$row || !isset(ResellerCredit::LEVELS[$row['agent']])
                || strtolower((string) $row['User_Status']) === 'block'
                || ($row['expire'] !== null && (int) $row['expire'] <= time())) {
                $reasons[] = 'سطح نمایندگی مالک (agent) معتبر نیست یا حساب منقضی/مسدود است.';
            }
        } catch (\Throwable) {
            $reasons[] = 'اطلاعات حساب مالک در دسترس نیست.';
        }
        $routesRaw = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '{}';
        $validRoutes = 0;
        $pricedOffers = 0;
        try {
            foreach ($channel['offers'] as $offer) {
                $plan = CheckoutDeliveryRouter::plan($routesRaw, $channel['sellerId'], $offer['target']);
                if ($plan !== null && ($plan['driver'] ?? null) === 'rebecca'
                    && ($plan['dataLimitBytes'] ?? 0) >= 1 && ($plan['dataLimitBytes'] ?? 0) % 1073741824 === 0
                    && ($plan['durationDays'] ?? 0) >= 1) {
                    $validRoutes++;
                }
                $prices = $offer['agentPrices'][$row['agent'] ?? ''] ?? $offer;
                if (isset($prices['wholesalePrice']) && is_int($prices['wholesalePrice']) && $prices['wholesalePrice'] >= 1) {
                    $pricedOffers++;
                }
            }
        } catch (\Throwable) {
            // Report the missing configuration below.
        }
        if ($validRoutes === 0) $reasons[] = 'مسیر تحویل Rebecca برای پلن‌های این فروشگاه تعریف نشده است.';
        if ($pricedOffers === 0) $reasons[] = 'نرخ عمده (wholesalePrice) برای پیشنهادهای فروشگاه ثبت نشده است.';
        if ($reasons === []) $reasons[] = 'هیچ نرخ سازگاری با سطح نمایندگی و مسیر تحویل پیدا نشد.';
        return $reasons;
    }

}
