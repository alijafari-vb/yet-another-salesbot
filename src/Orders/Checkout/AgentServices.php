<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Wallet\Balance\Balances;
use Faoxima\Wallet\Balance\ResellerCredit;
use Faoxima\Wallet\Ledger\Ledger;
use PDO;

/** Primary-account orders. No member shop, seller credit account or customer receipt is needed. */
final class AgentServices
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_agent_item (
            item_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
            agent_id BIGINT UNSIGNED NOT NULL, group_id BINARY(16) NOT NULL,
            position_no INT UNSIGNED NOT NULL, offer_key VARBINARY(128) NOT NULL,
            tier VARBINARY(8) NOT NULL, draft_id BIGINT UNSIGNED NOT NULL UNIQUE,
            generation BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY agent_group (tenant_id,agent_id,group_id,position_no),
            KEY agent_history (tenant_id,agent_id,draft_id),
            FOREIGN KEY (draft_id) REFERENCES checkout_draft(id)
        ) ENGINE=InnoDB';
    }

    /** Do panel reads outside the wallet transaction, then recheck the session and role. */
    public static function dispatch(PDO $db, array $data, callable $authorized): array
    {
        $result = $authorized($data);
        if (!isset($result['refresh'])) return $result;
        [$seller, $customer, $source] = $result['refresh'];
        $router = new CheckoutDeliveryRouter($db, getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '{}');
        if (!$router->refresh($seller, $customer, $source)) throw new DomainException();
        return $authorized(['operation' => 'list', 'reference' => $data['reference'] ?? '']);
    }

    /** Caller locks the login grant, if any, before locking the main wallet. */
    public static function run(PDO $db, string $id, array $data, ?array $scope = null): array
    {
        if (!$db->inTransaction() || !preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) throw new DomainException();
        $name = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $op = $data['operation'] ?? '';
        // Keep the base catalog snapshot for financial operations; only list needs dynamic seller state.
        $raw = $op === 'list' ? CheckoutChannelStore::config($db) : CheckoutChannelStore::baseConfig();
        $channels = $raw ? CheckoutChannels::parse($raw) : [];
        $config = $channels[$name] ?? null;
        if (!$config || !isset($config['botToken']) || !empty($config['manualCardOnly'])) throw new DomainException();
        $seller = $config['sellerId'];
        if ($scope && $scope !== [$seller, $name, explode(':', $config['botToken'])[0]]) throw new DomainException();
        $read = $db->prepare('SELECT agent,expire,User_Status,Balance,maxbuyagent FROM user WHERE id=? FOR UPDATE');
        $read->execute([$id]);
        $user = $read->fetch(PDO::FETCH_ASSOC);
        if (!$user || !isset(ResellerCredit::LEVELS[$user['agent']]) || strtolower($user['User_Status']) === 'block'
            || ($user['expire'] !== null && (int) $user['expire'] <= time())) throw new DomainException();
        if (($data['operation'] ?? null) === 'activate') {
            return ['shop' => \Faoxima\Telegram\Runtime\AgentShop::setup($db, $id, $channels, $data)];
        }
        $tier = $user['agent'];
        $customer = 'agent:' . $id;
        $catalog = [];
        unset($config['forappAccount']);
        $routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '{}';
        foreach ($config['offers'] as $key => $offer) {
            $plan = CheckoutDeliveryRouter::plan($routes, $seller, $offer['target']);
            $prices = $offer['agentPrices'][$tier] ?? $offer;
            if (!$plan || $plan['driver'] !== 'rebecca' || !isset($prices['wholesalePrice'])) {
                unset($config['offers'][$key]);
                continue;
            }
            $price = $prices['wholesalePrice'];
            $renew = $prices['renewalWholesalePrice'] ?? null;
            if (!is_int($price) || $price < 1 || ($renew !== null && (!is_int($renew) || $renew < 1))) {
                throw new DomainException();
            }
            $config['offers'][$key] = ['target' => $offer['target'], 'finalPrice' => $price]
                + ($renew === null ? [] : ['renewalPrice' => $renew]);
            $catalog[$key] = ['offer' => (string) $key, 'label' => $offer['label'] ?? (string) $key,
                'price' => $price, 'renewal' => $renew, 'days' => $plan['durationDays'], 'bytes' => $plan['dataLimitBytes']];
        }

        $ref = $data['reference'] ?? '';
        $key = $data['offer'] ?? '';
        $source = $data['source'] ?? '';
        $quantity = $data['quantity'] ?? '';
        foreach ([$op, $ref, $key, $source, $quantity] as $input) if (!is_string($input)) throw new DomainException();
        if (array_diff(array_keys($data), ['operation','reference','offer','source','quantity'])) throw new DomainException();
        $valid = static fn ($value) => preg_match('/\A[a-f0-9]{32}\z/', $value);
        $where = [$seller, $id];
        $now = time();
        $result = [];
        if ($op === 'refresh' && $valid($source)) {
            $check = $db->prepare('SELECT 1 FROM checkout_agent_item WHERE tenant_id=? AND agent_id=? AND item_id=UNHEX(?)');
            $check->execute([...$where, $source]);
            if (!$check->fetchColumn()) throw new DomainException();
            return ['refresh' => [$seller, $customer, $source]];
        }
        if ($op === 'preview') {
            if (!isset($catalog[$key]) || strlen($key) > 128 || !preg_match('/\A(?:[1-9]|1[0-9]|20)\z/', $quantity)
                || ($source !== '' && (!$valid($source) || $quantity !== '1'))) throw new DomainException();
            if ((int)$quantity>1 && !StorePolicy::effective($db,$seller,false)['bulk']) throw new DomainException();
            $renew = $source !== '';
            $unit = $catalog[$key][$renew ? 'renewal' : 'price'];
            if (!$unit || $unit > intdiv(PHP_INT_MAX, (int) $quantity)) throw new DomainException();
            $version = $renew ? self::generation($db, $source) : 0;
            $ref = bin2hex(random_bytes(16));
            $insert = $db->prepare('INSERT INTO checkout_agent_item
                (item_id,tenant_id,agent_id,group_id,position_no,offer_key,tier,draft_id,generation)
                VALUES (UNHEX(?),?,?,UNHEX(?),?,?,?,?,?)');
            for ($i = 1; $i <= (int) $quantity; ++$i) {
                $item = bin2hex(random_bytes(16));
                $quote = CheckoutOffers::quote($db, $config, $customer, $item, $key, $renew ? $source : null, $now);
                if ($quote['status'] !== 'ok') throw new DomainException();
                $insert->execute([$item, ...$where, $ref, $i, $key, $tier, $quote['draft']['id'], $version]);
            }
            $terms = json_decode($quote['draft']['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
            $result['preview'] = ['reference' => $ref, 'quantity' => (int) $quantity, 'unit' => $unit,
                'total' => $unit * (int) $quantity, 'label' => $catalog[$key]['label'], 'renewal' => $renew,
                'days' => $terms['durationDays'], 'bytes' => $terms['dataLimitBytes'], 'source' => $source];
        } elseif ($op === 'confirm' && $valid($ref)) {
            self::confirm($db, $seller, $id, $ref, $tier, $catalog);
            $result['confirmed'] = $ref;
        } elseif ($op !== 'list' || ($ref !== '' && !$valid($ref))) {
            throw new DomainException();
        }
        $amount = $db->prepare("SELECT COALESCE(SUM(d.final_price),0) FROM checkout_agent_item a
            JOIN checkout_draft d ON d.id=a.draft_id JOIN checkout_seller_delivery j ON j.invoice_id=a.item_id
            WHERE a.tenant_id=? AND a.agent_id=? AND j.state<>'delivered'");
        $amount->execute($where);
        $balance = (int) Balances::read($db, $id);
        $limit = ResellerCredit::limit($user, ResellerCredit::defaults(ResellerCredit::settings($db)));
        $available = $limit === 'unlimited' ? null : max(0, $balance + (ctype_digit($limit) ? (int) $limit : 0));
        $cursor = '';
        if ($op === 'list' && $ref !== '') {
            $cursor = ' AND a.draft_id < (SELECT draft_id FROM checkout_agent_item WHERE tenant_id=? AND agent_id=? AND item_id=UNHEX(?))';
            array_push($where, $seller, $id, $ref);
        }
        $items = $db->prepare("SELECT LOWER(HEX(a.item_id)) AS id,LOWER(HEX(a.group_id)) AS batch,a.offer_key AS offer,
            d.final_price AS price,d.operation_key,j.state,r.subscription_url AS link,s.observation
            FROM checkout_agent_item a JOIN checkout_draft d ON d.id=a.draft_id
            JOIN checkout_seller_delivery j ON j.invoice_id=a.item_id
            LEFT JOIN checkout_seller_delivery_result r ON r.invoice_id=a.item_id AND j.state='delivered'
            LEFT JOIN checkout_subscription_snapshot s ON s.tenant_id=a.tenant_id AND s.service_id=a.item_id
                AND s.source='rebecca' AND s.customer_id=d.customer_id
            WHERE a.tenant_id=? AND a.agent_id=? $cursor ORDER BY a.draft_id DESC LIMIT 21");
        $items->execute($where);
        $rows = $items->fetchAll(PDO::FETCH_ASSOC);
        $next = count($rows) > 20 ? $rows[19]['id'] : null;
        $list = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            $info = json_decode($row['observation'] ?? '{}', true, 5, JSON_THROW_ON_ERROR);
            $row['renewal'] = str_starts_with($row['operation_key'], CheckoutRenewals::KEY);
            $row['expiry'] = $info['expire'] ?? null;
            $row['limit'] = $info['data_limit'] ?? null;
            $row['serviceStatus'] = $info['status'] ?? null;
            $row['used'] = $info['used_traffic'] ?? null;
            unset($row['operation_key'], $row['observation']);
            $list[] = $row;
        }
        $bot = ltrim((string) ($GLOBALS['usernamebot'] ?? ''), '@');
        if (preg_match('/\A[a-zA-Z0-9_]{5,32}\z/', $bot)) $result['recharge'] = "https://t.me/$bot?startapp=agent_recharge";
        if ($op === 'list') {
            $shop = \Faoxima\Telegram\Runtime\SellerBotConnection::state($db, $id, $channels);
            if ($shop === null) $shop = \Faoxima\Telegram\Runtime\AgentShop::setup($db, $id, $channels, $data);
            if ($shop) $result['shop'] = $shop;
        }
        return $result + ['level' => $tier, 'balance' => $balance, 'available' => $available, 'reserved' => (int) $amount->fetchColumn(),
            'offers' => array_values($catalog), 'items' => $list, 'next' => $next];
    }

    private static function generation(PDO $db, string $source): int
    {
        $read = $db->prepare('SELECT COUNT(*) FROM checkout_seller_renewal WHERE source_invoice_id=UNHEX(?)');
        $read->execute([$source]);
        return (int) $read->fetchColumn();
    }

    private static function confirm(PDO $db, int $seller, string $id, string $ref, string $tier, array $catalog): void
    {
        $read = $db->prepare('SELECT LOWER(HEX(a.item_id)) AS item,a.*,d.customer_id,d.operation_key,d.final_price,i.id AS issued
            FROM checkout_agent_item a JOIN checkout_draft d ON d.id=a.draft_id AND d.tenant_id=a.tenant_id
            LEFT JOIN checkout_seller_invoice i ON i.id=a.item_id AND i.draft_id=a.draft_id
            WHERE a.tenant_id=? AND a.agent_id=? AND a.group_id=UNHEX(?) ORDER BY a.position_no FOR UPDATE');
        $read->execute([$seller, $id, $ref]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) throw new DomainException();
        if ($rows[0]['issued'] !== null) return;
        if (count($rows)>1 && !StorePolicy::effective($db,$seller,false)['bulk']) throw new DomainException();
        $now = time();
        foreach ($rows as $row) {
            $item = $row['item'];
            $renew = str_starts_with($row['operation_key'], CheckoutRenewals::KEY);
            $price = $catalog[$row['offer_key']][$renew ? 'renewal' : 'price'] ?? null;
            $draft = CheckoutDrafts::lockActive($db, $seller, 'agent:' . $id, (int) $row['draft_id'], $now);
            if (!$draft || $row['tier'] !== $tier || $price !== (int) $row['final_price']
                || $draft['request_reference'] !== $item || $draft['wholesale_toman'] !== null) throw new DomainException();
            $db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')
                ->execute([$item, $row['draft_id'], $now]);
            $db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state) VALUES (UNHEX(?),'ready_for_delivery')")
                ->execute([$item]);
            if ($renew) {
                $source = substr($row['operation_key'], strlen(CheckoutRenewals::KEY));
                if (self::generation($db, $source) !== (int) $row['generation']) throw new DomainException();
                CheckoutRenewals::attach($db, $seller, $row['customer_id'], $item, $source, $now);
            }
            // The debit earmarks these funds immediately. Delivery changes the pending total only.
            if (!Balances::charge($db, $id, $price, useResellerPurchaseCredit: true)['ok']
                || !Ledger::record($db, $id, 'debit', $price, $renew ? 'renewal' : 'purchase',
                    'خرید عمده نماینده', $item, 'checkout_seller_invoice', $item)) throw new DomainException();
            $db->prepare('INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at)
                VALUES (?,?,UNHEX(?),?,?)')->execute([$seller, 'agent-wallet:' . $item, $item, $price, $now]);
        }
    }
}
