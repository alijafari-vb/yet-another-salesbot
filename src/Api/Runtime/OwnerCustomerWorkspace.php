<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\OwnerCustomers;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use PDOException;

/** Owner customer directory, file, subscriptions, wallet, message, block and bulk actions on the v32 layout. */
final class OwnerCustomerWorkspace
{
    public const PEOPLE = 'owner/people';
    public const CUSTOMER = 'owner/customer';
    public const CASE_SUBS = 'owner/caseSubs';
    public const CASE_MONEY = 'owner/caseMoney';
    public const BROADCAST = 'owner/broadcast';
    public const ROUTES = [self::PEOPLE, self::CUSTOMER, self::CASE_SUBS, self::CASE_MONEY, self::BROADCAST];
    private const ROW_SLOTS = ['n14','n21','n28','n35','n42','n49','n56','n63','n70','n77','n84','n91','n98','n105','n112','n119','n126'];
    private const SUBS_ROWS = ['n21', 'n28', 'n35'];
    private const FILTERS = ['all', 'active', 'blocked'];
    private const MAX_BROADCAST = 20;

    public static function available(PDO $db, int $shop): bool
    {
        try {
            return OwnerCustomers::exists($db, $shop);
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? '') !== '42S02') throw $error;
            return false;
        }
    }

    public static function handle(PDO $db, string $name, array $channel, int $actor, array $request, ?callable $send = null): array
    {
        $route = $request['route'] ?? null;
        if (!in_array($route, self::ROUTES, true)) throw new InvalidArgumentException();
        $phase = $request['phase'] ?? null;
        $reference = $request['reference'] ?? null;
        $requestId = is_string($reference) ? str_replace('-', '', $reference) : '';
        $result = Store::tx($db, static function () use ($db, $name, $channel, $actor, $route, $request, $phase): array {
            $scope = TransferDestination::ownerScope($db, $name, $channel, $actor);
            $shop = (int) $channel['sellerId'];
            $phase = $request['phase'] ?? null;
            if ($phase === 'read') return ['model' => self::read($db, $shop, $route, $request)];
            if (!in_array($phase, ['review', 'commit'], true)) throw new InvalidArgumentException();
            $reference = $request['reference'] ?? null;
            if (!is_string($reference) || !preg_match('/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/', $reference)) {
                throw new InvalidArgumentException();
            }
            $requestId = str_replace('-', '', $reference);
            if ($phase === 'review') return ['model' => self::review($db, $shop, $route, $actor, $scope, $requestId, $request)];
            return self::commit($db, $shop, $route, $actor, $scope, $requestId, $request);
        });
        $attempted = $sent = $failed = $skipped = 0;
        if (($result['deliveries'] ?? []) !== []) {
            if ($send === null) {
                $token = (string) ($channel['botToken'] ?? '');
                if ($token === '') throw new DomainException('Bot channel unavailable');
                $send = \Faoxima\Orders\Checkout\OwnerCustomers::transport($token);
            }
            $shop = (int) $channel['sellerId'];
            foreach ($result['deliveries'] as $delivery) {
                // Claim each recipient atomically with a short lease so concurrent replays never double-send.
                if (!\Faoxima\Orders\Checkout\OwnerCustomers::begin($db, $shop, $requestId, $delivery['customer'], $delivery['kind'])) {
                    continue;
                }
                $attempted++;
                $outcome = \Faoxima\Orders\Checkout\OwnerCustomers::deliver($send, $delivery['customer'], $delivery['body'], $delivery['kind']);
                \Faoxima\Orders\Checkout\OwnerCustomers::finish($db, $shop, $requestId, $delivery['customer'], $delivery['kind'],
                    $outcome['state'], $outcome['detail']);
            }
            foreach (\Faoxima\Orders\Checkout\OwnerCustomers::actions($db, $shop, $requestId) as $row) {
                if ($row['state'] === 'done') $sent++;
                elseif ($row['state'] === 'failed') $failed++;
                elseif ($row['state'] === 'skipped'
                    && !in_array($row['detail'], ['pending'], true) && !str_starts_with($row['detail'], 'sending:')) $skipped++;
            }
            $kind = $result['deliveries'][0]['kind'];
            $result['model']['message'] = $attempted === 0 ? 'این درخواست قبلاً ثبت شده است.' : match ($kind) {
                'message' => $skipped === 1 ? 'مشتری کانال تلگرام ندارد؛ پیام ارسال نشد.' : ($sent === 1 ? 'پیام ارسال شد.' : 'ارسال پیام ناموفق بود.'),
                'resend' => $skipped === 1 ? 'مشتری کانال تلگرام ندارد؛ لینک ارسال نشد.' : ($sent === 1 ? 'لینک اشتراک دوباره ارسال شد.' : 'ارسال دوباره انجام نشد.'),
                default => self::digits(sprintf('%d پیام ارسال شد، %d ناموفق و %d بدون کانال تلگرام.', $sent, $failed, $skipped)),
            };
            unset($result['deliveries']);
            if (!\Faoxima\Orders\Checkout\OwnerCustomers::pendingExists($db, $shop, $requestId)) {
                $db->prepare('DELETE FROM checkout_customer_review WHERE tenant_id=? AND request_id=UNHEX(?)')
                    ->execute([$shop, $requestId]);
            }
        }
        if ($phase === 'commit') {
            $message = (string) ($result['model']['message'] ?? '');
            $context = is_array($request['context'] ?? null) ? $request['context'] : [];
            $fresh = Store::tx($db, static fn (): array => self::read($db, (int) $channel['sellerId'], $route,
                ['route' => $route, 'phase' => 'read', 'context' => $context]));
            $result['model'] = ['message' => $message] + $fresh;
        }
        return $result['model'];
    }

    private static function read(PDO $db, int $shop, string $route, array $request): array
    {
        $context = $request['context'] ?? [];
        if (!is_array($context)) throw new InvalidArgumentException();
        if ($route === self::PEOPLE) {
            if (array_diff(array_keys($context), ['filter', 'q'])) throw new InvalidArgumentException();
            $filter = $context['filter'] ?? 'all';
            $query = $context['q'] ?? '';
            if (count($request) === 7 && ($request['intent'] ?? null) === 'peopleFilter'
                && in_array($request['slot'] ?? null, ['n9', 'n10', 'n11'], true)) {
                $filter = $request['id'] ?? null;
                $values = $request['values'] ?? null;
                if (!in_array($filter, self::FILTERS, true) || !is_array($values)
                    || array_diff(array_keys($values), ['gfinder']) || !is_string($values['gfinder'] ?? '')) {
                    throw new InvalidArgumentException();
                }
                $query = $values['gfinder'];
            } elseif (count($request) !== 3) {
                throw new InvalidArgumentException();
            }
            if (!in_array($filter, self::FILTERS, true) || !is_string($query)) throw new InvalidArgumentException();
            return self::people($db, $shop, $filter, $query);
        }
        if ($route === self::BROADCAST) {
            if ($context !== [] || count($request) !== 3) throw new InvalidArgumentException();
            return self::broadcast();
        }
        if (array_diff(array_keys($context), ['id']) || !is_string($context['id'] ?? null)) throw new InvalidArgumentException();
        $customer = $context['id'];
        if (strlen($customer) > 128 || $customer === '') throw new InvalidArgumentException();
        if ($route === self::CASE_SUBS) {
            if (count($request) !== 3) throw new InvalidArgumentException();
            return self::caseSubs($db, $shop, $customer, '');
        }
        if ($route === self::CASE_MONEY) {
            if (count($request) !== 3) throw new InvalidArgumentException();
            return self::caseMoney($db, $shop, $customer);
        }
        if (count($request) !== 3) throw new InvalidArgumentException();
        return self::customer($db, $shop, $customer);
    }

    private static function people(PDO $db, int $shop, string $filter, string $query): array
    {
        $rows = OwnerCustomers::search($db, $shop, $query, $filter);
        $values = [];
        $actions = [];
        $states = [];
        foreach (self::ROW_SLOTS as $index => $slot) {
            $base = $index * 4;
            if (!isset($rows[$index])) {
                $states[$slot] = ['hidden' => true];
                continue;
            }
            $row = $rows[$index];
            $values['t' . ($base + 1)] = self::label($row['customer']);
            $values['t' . ($base + 2)] = self::shortIdFor($row['customer']);
            $values['t' . ($base + 3)] = ' · ' . self::digits((string) $row['subscriptions']) . ' اشتراک';
            $values['t' . ($base + 4)] = self::amount($row['balance']);
            $actions[$slot] = ['kind' => 'open', 'route' => self::CUSTOMER, 'id' => $row['customer']];
        }
        foreach ([9 => 'all', 10 => 'active', 11 => 'blocked'] as $slot => $key) {
            $actions['n' . $slot] = ['kind' => 'query', 'id' => $key, 'selected' => $filter === $key];
        }
        $actions['n133'] = ['kind' => 'open', 'route' => self::BROADCAST];
        return ['route' => self::PEOPLE, 'layout' => 'v32', 'values' => $values, 'actions' => $actions,
            'states' => $states, 'inputs' => ['gfinder' => ['value' => $query, 'maxLength' => 80, 'filter' => self::ROW_SLOTS]],
            'message' => $rows === [] ? 'مشتری‌ای پیدا نشد.' : ''];
    }

    private static function customer(PDO $db, int $shop, string $customer): array
    {
        $detail = OwnerCustomers::detail($db, $shop, $customer);
        $ledger = OwnerCustomers::ledger($db, $shop, $customer);
        $subs = OwnerCustomers::subscriptions($db, $shop, $customer);
        $used = array_sum(array_map(static fn (array $s): int => (int) ($s['used_bytes'] ?? 0), $subs));
        $limit = array_sum(array_map(static fn (array $s): int => (int) ($s['limit_bytes'] ?? 0), $subs));
        return ['route' => self::CUSTOMER, 'layout' => 'v32', 'values' => [
            't1' => self::label($customer), 't2' => $detail['blocked'] ? 'مسدود' : 'فعال', 't3' => $customer,
            't4' => $detail['note'] === '' ? '—' : 'یادداشت ثبت‌شده',
            't5' => self::amount($detail['balance']) . ' تومان',
            't6' => self::digits((string) $detail['subscriptions']) . ' اشتراک',
            't7' => 'مصرف اشتراک‌ها',
            't8' => $detail['subscriptions'] === 0 ? 'اشتراکی ثبت نشده'
                : self::bytes($used) . ' از ' . ($limit > 0 ? self::bytes($limit) : 'نامحدود'),
            't9' => 'گردش کیف پول', 't10' => self::digits((string) count($ledger)) . ' ردیف اخیر · ' . self::amount($detail['balance']) . ' تومان',
            't11' => 'سفارش‌ها و واریزها (' . self::digits((string) $detail['orders']) . ')',
            't12' => 'پیام اختصاصی', 't13' => $detail['blocked'] ? 'رفع مسدودی' : 'مسدود کردن',
        ], 'inputs' => ['memo3' => ['value' => $detail['note'], 'maxLength' => 500]],
            'actions' => [
                'n30' => ['kind' => 'review', 'id' => $detail['note_revision']],
                'n33' => ['kind' => 'open', 'route' => self::CASE_SUBS, 'id' => $customer],
                'n38' => ['kind' => 'open', 'route' => self::CASE_MONEY, 'id' => $customer],
                'n43' => ['kind' => 'dialog', 'dialog' => 'owner/clientOrders3', 'model' => self::ordersDialog($db, $shop, $customer)],
                'n47' => ['kind' => 'dialog', 'dialog' => 'owner/direct3', 'model' => [
                    'inputs' => ['msg3' => ['value' => '', 'maxLength' => 1000, 'required' => true]],
                    'actions' => ['n8' => ['kind' => 'review', 'id' => $customer]],
                    'values' => ['t1' => self::label($customer), 't2' => 'ارسال پیام'],
                ]],
                'n51' => ['kind' => 'dialog', 'dialog' => 'owner/block3', 'model' => [
                    'inputs' => ['blockWhy' => ['value' => $detail['reason'], 'maxLength' => 300, 'required' => !$detail['blocked']]],
                    'actions' => ['n12' => ['kind' => 'review', 'id' => $detail['blocked'] ? 'unblock' : 'block']],
                    'values' => ['t1' => self::label($customer),
                        't2' => $detail['blocked'] ? 'با ثبت این فرم مسدودی برداشته می‌شود.' : 'با ثبت این فرم دسترسی مشتری مسدود می‌شود.'],
                ]],
            ]];
    }

    private static function caseSubs(PDO $db, int $shop, string $customer, string $query): array
    {
        $detail = OwnerCustomers::detail($db, $shop, $customer);
        $subs = OwnerCustomers::subscriptions($db, $shop, $customer);
        $rows = [];
        foreach ($subs as $sub) {
            $id = $sub['service'];
            $label = self::label($customer) . ' · ' . substr($id, -6);
            if ($query !== '' && stripos($label . ' ' . $id, $query) === false) continue;
            $rows[] = [
                'values' => [
                    't3' => $label, 't4' => substr($id, -8),
                    't5' => ' · ' . ($sub['used_bytes'] === null ? 'مصرف نامعلوم'
                        : self::bytes($sub['used_bytes']) . ' از ' . ($sub['limit_bytes'] > 0 ? self::bytes($sub['limit_bytes']) : 'نامحدود')),
                    't6' => $sub['status'] === '' ? 'نامعلوم' : self::statusLabel($sub['status']),
                ],
                'states' => ['n20' => ['tone' => $sub['status'] === 'active' ? 'green' : 'gold']],
                'actions' => ['n14' => ['kind' => 'review', 'id' => $id]],
            ];
        }
        $states = [];
        foreach (self::SUBS_ROWS as $slot) $states[$slot] = ['hidden' => true];
        return ['route' => self::CASE_SUBS, 'layout' => 'v32', 'variant' => 'record', 'values' => [
            't1' => self::label($customer), 't2' => $detail['blocked'] ? 'مسدود' : 'فعال',
        ], 'inputs' => ['caseQ' => ['value' => $query, 'maxLength' => 80, 'filter' => ['n14']]],
            'repeat' => ['n14' => $rows], 'states' => $states,
            'actions' => ['n42' => ['kind' => 'open', 'route' => self::CUSTOMER, 'id' => $customer]],
            'message' => $rows === [] ? 'اشتراکی ثبت نشده است.' : ''];
    }

    private static function caseMoney(PDO $db, int $shop, string $customer): array
    {
        $detail = OwnerCustomers::detail($db, $shop, $customer);
        $ledger = OwnerCustomers::ledger($db, $shop, $customer);
        $rows = [];
        foreach ($ledger as $entry) {
            $rows[] = [
                'values' => ['t4' => match ($entry['kind']) { 'topup' => 'شارژ کیف پول', 'purchase' => 'خرید از کیف پول', 'refund' => 'بازگشت وجه', default => $entry['kind'] },
                    't5' => self::digits(substr($entry['reference'], -10)), 't6' => ' · ' . self::date($entry['posted_at']),
                    't7' => ($entry['delta'] > 0 ? '+' : '') . self::amount($entry['delta']) . ' تومان'],
                'actions' => ['n20' => ['kind' => 'dialog', 'dialog' => 'owner/ledger3', 'id' => $entry['reference'],
                    'model' => ['values' => ['t1' => self::digits($entry['reference']), 't2' => self::amount($entry['delta']) . ' تومان',
                        't3' => self::date($entry['posted_at']), 't4' => $entry['invoice'] ? substr($entry['invoice'], -8) : '—']]]],
            ];
        }
        return ['route' => self::CASE_MONEY, 'layout' => 'v32', 'variant' => 'record', 'values' => [
            't1' => 'کیف پول ' . self::label($customer), 't2' => self::amount($detail['balance']) . ' تومان', 't3' => '—',
        ], 'repeat' => ['n20' => $rows], 'actions' => ['n16' => null,
            'n17' => ['kind' => 'open', 'route' => self::CUSTOMER, 'id' => $customer]],
            'message' => $rows === [] ? 'گردشی ثبت نشده است.' : ''];
    }

    private static function ordersDialog(PDO $db, int $shop, string $customer): array
    {
        $orders = OwnerCustomers::orders($db, $shop, $customer);
        $row = $orders[0] ?? null;
        return ['values' => [
            't1' => 'سفارش‌ها و واریزها', 't2' => $row ? substr($row['invoice'], -8) : '—',
            't3' => $row ? $row['invoice'] : '—', 't4' => $row ? ($row['paid'] ? 'پرداخت‌شده' : 'در انتظار پرداخت') : 'سفارشی نیست',
            't5' => $row ? ($row['delivery'] === 'delivered' ? 'تحویل‌شده' : 'در جریان') : '—',
        ], 'actions' => ['n7' => null]];
    }

    private static function broadcast(): array
    {
        return ['route' => self::BROADCAST, 'layout' => 'v32', 'inputs' => [
            'audience' => ['value' => 'active', 'options' => [
                ['id' => 'active', 'label' => 'مشتریان فعال'], ['id' => 'all', 'label' => 'همهٔ مشتریان'],
            ]],
            'msg' => ['value' => '', 'maxLength' => 1000, 'required' => true],
        ], 'actions' => ['n11' => null, 'n12' => ['kind' => 'review']],
            'message' => 'پیام همگانی فقط برای مشتریان دارای شناسهٔ تلگرام همین فروشگاه ارسال می‌شود.'];
    }

    private static function review(PDO $db, int $shop, string $route, int $actor, string $scope, string $requestId, array $request): array
    {
        $intent = $request['intent'] ?? null;
        $values = $request['values'] ?? null;
        if (!is_string($intent) || !is_array($values)) throw new InvalidArgumentException();
        $context = $request['context'] ?? [];
        if (!is_array($context)) throw new InvalidArgumentException();
        $customer = is_string($context['id'] ?? null) ? $context['id'] : '';
        $slot = $request['slot'] ?? null;
        $change = [];
        if ($route === self::CUSTOMER) {
            if ($customer === '') throw new InvalidArgumentException();
            $detail = OwnerCustomers::detail($db, $shop, $customer);
            if ($intent === 'memoSave3' && $slot === 'n30') {
                if ((string) ($request['id'] ?? '') !== (string) $detail['note_revision']) throw new DomainException('Note changed');
                $note = $values['memo3'] ?? null;
                if (!is_string($note) || mb_strlen(trim($note)) > 500) throw new InvalidArgumentException();
                $change = ['kind' => 'note', 'note' => trim($note)];
            } elseif ($intent === 'dm3' && $slot === 'n8') {
                if (($request['dialog'] ?? null) !== 'owner/direct3' || ($request['source']['slot'] ?? null) !== 'n47') {
                    throw new InvalidArgumentException();
                }
                $text = $values['msg3'] ?? null;
                if (!is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > 1000) throw new InvalidArgumentException();
                $change = ['kind' => 'message', 'text' => trim($text)];
            } elseif ($intent === 'doBlock' && $slot === 'n12') {
                if (($request['dialog'] ?? null) !== 'owner/block3' || ($request['source']['slot'] ?? null) !== 'n51') {
                    throw new InvalidArgumentException();
                }
                $reason = $values['blockWhy'] ?? '';
                if (!is_string($reason)) throw new InvalidArgumentException();
                $change = ['kind' => $detail['blocked'] ? 'unblock' : 'block', 'reason' => trim($reason)];
                if (!$detail['blocked'] && ($change['reason'] === '' || mb_strlen($change['reason']) > 300)) throw new InvalidArgumentException();
            } else {
                throw new InvalidArgumentException();
            }
            $summary = [['label' => 'مشتری', 'value' => self::label($customer)],
                ['label' => 'عملیات', 'value' => ['note' => 'ذخیرهٔ یادداشت خصوصی', 'message' => 'ارسال پیام اختصاصی',
                    'block' => 'مسدود کردن مشتری', 'unblock' => 'رفع مسدودی مشتری'][$change['kind']]]];
            if (isset($change['note'])) $summary[] = ['label' => 'یادداشت', 'value' => $change['note'] === '' ? 'خالی' : $change['note']];
            if (isset($change['text'])) $summary[] = ['label' => 'پیام', 'value' => $change['text']];
            if (isset($change['reason']) && $change['reason'] !== '') $summary[] = ['label' => 'دلیل', 'value' => $change['reason']];
        } elseif ($route === self::CASE_SUBS) {
            if ($intent !== 'caseSelect' || $slot !== 'n14' || $customer === '') throw new InvalidArgumentException();
            $service = $request['id'] ?? null;
            if (!is_string($service) || !preg_match('/\A[a-f0-9]{32}\z/', $service)) throw new InvalidArgumentException();
            $link = OwnerCustomers::resendLink($db, $shop, $customer, $service);
            if ($link === null) throw new DomainException('Subscription link unavailable');
            $subs = OwnerCustomers::subscriptions($db, $shop, $customer);
            $match = null;
            foreach ($subs as $sub) if ($sub['service'] === $service) $match = $sub;
            if ($match === null && !OwnerCustomers::ownsInvoice($db, $shop, $customer, $service)) {
                throw new DomainException('Unknown subscription for this customer');
            }
            $change = ['kind' => 'resend', 'link' => $link];
            $usage = $match === null || $match['used_bytes'] === null ? 'نامعلوم'
                : self::bytes($match['used_bytes']) . ' از ' . ($match['limit_bytes'] > 0 ? self::bytes($match['limit_bytes']) : 'نامحدود');
            $summary = [['label' => 'مشتری', 'value' => self::label($customer)],
                ['label' => 'اشتراک', 'value' => substr($service, -8)],
                ['label' => 'مصرف', 'value' => $usage],
                ['label' => 'عملیات', 'value' => 'ارسال دوبارهٔ لینک اشتراک']];
        } elseif ($route === self::BROADCAST) {
            if ($intent !== 'preview' || $slot !== 'n12' || $context !== []) throw new InvalidArgumentException();
            $audience = $values['audience'] ?? null;
            $text = $values['msg'] ?? null;
            if (!in_array($audience, ['all', 'active'], true) || !is_string($text) || trim($text) === '' || mb_strlen(trim($text)) > 1000) {
                throw new InvalidArgumentException();
            }
            $recipients = OwnerCustomers::audience($db, $shop, $audience);
            if (count($recipients) > self::MAX_BROADCAST) $recipients = array_slice($recipients, 0, self::MAX_BROADCAST);
            $change = ['kind' => 'bulk_message', 'audience' => $audience, 'text' => trim($text), 'recipients' => $recipients];
            $summary = [['label' => 'مخاطبان', 'value' => $audience === 'active' ? 'مشتریان فعال' : 'همهٔ مشتریان'],
                ['label' => 'گیرندگان تلگرام', 'value' => count($recipients)], ['label' => 'پیام', 'value' => $change['text']]];
        } else {
            throw new InvalidArgumentException();
        }
        $payload = json_encode(['route' => $route, 'customer' => $customer, 'change' => $change], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $token = bin2hex(random_bytes(24));
        // Keep drafts that still have unfinished recipients so a crashed delivery can be resumed later.
        $db->prepare('DELETE FROM checkout_customer_review WHERE tenant_id=? AND expires_at<=?
            AND request_id NOT IN (SELECT request_id FROM checkout_customer_action WHERE tenant_id=? AND state=\'skipped\')')
            ->execute([$shop, time(), $shop]);
        $db->prepare('DELETE FROM checkout_customer_review WHERE tenant_id=? AND actor=? AND route=? AND customer_id=?
            AND request_id NOT IN (SELECT request_id FROM checkout_customer_action WHERE tenant_id=? AND state=\'skipped\')')
            ->execute([$shop, 'tg/' . $actor, $route, $customer, $shop]);
        $db->prepare('INSERT INTO checkout_customer_review
            (tenant_id,request_id,actor,route,customer_id,kind,draft,token_hash,expires_at)
            VALUES (?,UNHEX(?),?,?,?,?,?,?,?)')
            ->execute([$shop, $requestId, 'tg/' . $actor, $route, $customer, $change['kind'], $payload,
                hash('sha256', $token, true), time() + 300]);
        return ['route' => $route, 'token' => $token, 'summary' => $summary];
    }

    private static function commit(PDO $db, int $shop, string $route, int $actor, string $scope,
        string $requestId, array $request): array
    {
        $token = $request['token'] ?? null;
        if (!is_string($token) || !preg_match('/\A[a-f0-9]{48}\z/', $token)) throw new InvalidArgumentException();
        $context = $request['context'] ?? [];
        $customer = is_array($context) && is_string($context['id'] ?? null) ? $context['id'] : '';
        $read = $db->prepare('SELECT actor,route,customer_id,kind,draft FROM checkout_customer_review
            WHERE tenant_id=? AND request_id=UNHEX(?) AND token_hash=? AND expires_at>? FOR UPDATE');
        $read->execute([$shop, $requestId, hash('sha256', $token, true), time()]);
        $review = $read->fetch(PDO::FETCH_ASSOC);
        if (!$review) {
            $seen = $db->prepare('SELECT 1 FROM checkout_customer_action WHERE tenant_id=? AND request_id=UNHEX(?) LIMIT 1');
            $seen->execute([$shop, $requestId]);
            if (!$seen->fetchColumn()) throw new DomainException('Review expired or unknown');
            // Resume only when the original token holder repeats the request and recipients are unfinished.
            $retained = $db->prepare('SELECT actor,route,customer_id FROM checkout_customer_review
                WHERE tenant_id=? AND request_id=UNHEX(?) AND token_hash=? LIMIT 1');
            $retained->execute([$shop, $requestId, hash('sha256', $token, true)]);
            $holder = $retained->fetch(PDO::FETCH_ASSOC);
            $scopeMatches = $holder && $holder['route'] === $route && $holder['actor'] === 'tg/' . $actor
                && $holder['customer_id'] === $customer;
            $pending = $scopeMatches ? self::pendingDeliveries($db, $shop, $route, $actor, $requestId) : [];
            return ['model' => ['route' => $route, 'message' => 'این درخواست قبلاً ثبت شده است.'], 'deliveries' => $pending];
        }
        if ($review['route'] !== $route || $review['actor'] !== 'tg/' . $actor || $review['customer_id'] !== $customer) {
            throw new DomainException('Review scope mismatch');
        }
        $payload = json_decode((string) $review['draft'], true, 8, JSON_THROW_ON_ERROR);
        $change = $payload['change'];
        $kind = $change['kind'];
        $admin = 'tg/' . $actor;
        $deliveries = [];
        if ($kind === 'note') {
            OwnerCustomers::note($db, $shop, $customer, $admin, $requestId, (string) $change['note']);
            $message = 'یادداشت خصوصی ذخیره شد.';
        } elseif ($kind === 'block' || $kind === 'unblock') {
            OwnerCustomers::block($db, $shop, $customer, $admin, $requestId, $kind === 'block', (string) $change['reason']);
            $message = $kind === 'block' ? 'مشتری مسدود شد.' : 'مسدودی مشتری برداشته شد.';
        } elseif (in_array($kind, ['message', 'resend', 'bulk_message'], true)) {
            $recipients = $kind === 'bulk_message' ? $change['recipients'] : [$customer];
            $body = $kind === 'resend' ? (string) ($change['link'] ?? '') : (string) $change['text'];
            foreach ($recipients as $recipient) {
                OwnerCustomers::claim($db, $shop, $requestId, (string) $recipient, $kind, $admin);
                $deliveries[] = ['customer' => (string) $recipient, 'body' => $body, 'kind' => $kind];
            }
            if ($deliveries === []) {
                // Nothing to send: keep the review until it expires so a retry stays a no-op
                // without inventing an audit row for a recipient that does not exist.
                return ['model' => ['route' => $route, 'message' => 'مشتری دارای کانال تلگرام برای این پیام پیدا نشد.'], 'deliveries' => []];
            }
            $message = '';
            // The review draft is retained until every recipient has a final state so an interrupted
            // request (process death, API timeout) can resume only the unfinished recipients.
            return ['model' => ['route' => $route, 'message' => $message], 'deliveries' => $deliveries];
        } else {
            throw new InvalidArgumentException();
        }
        $db->prepare('DELETE FROM checkout_customer_review WHERE tenant_id=? AND request_id=UNHEX(?)')->execute([$shop, $requestId]);
        return ['model' => ['route' => $route, 'message' => $message], 'deliveries' => $deliveries];
    }

    /** @return list<array{customer:string,body:string,kind:string}> unfinished recipients for a stored delivery request */
    private static function pendingDeliveries(PDO $db, int $shop, string $route, int $actor, string $requestId): array
    {
        $pending = [];
        foreach (OwnerCustomers::actions($db, $shop, $requestId) as $row) {
            if ($row['state'] === 'skipped' && ($row['detail'] === 'pending' || str_starts_with($row['detail'], 'sending:'))) {
                $pending[] = $row;
            }
        }
        if ($pending === []) return [];
        $read = $db->prepare('SELECT actor,route,draft FROM checkout_customer_review WHERE tenant_id=? AND request_id=UNHEX(?) LIMIT 1');
        $read->execute([$shop, $requestId]);
        $review = $read->fetch(PDO::FETCH_ASSOC);
        if (!$review || $review['route'] !== $route || $review['actor'] !== 'tg/' . $actor) return [];
        $change = json_decode((string) $review['draft'], true, 8, JSON_THROW_ON_ERROR)['change'];
        $kind = (string) $change['kind'];
        if (!in_array($kind, ['message', 'resend', 'bulk_message'], true)) return [];
        $body = $kind === 'resend' ? (string) ($change['link'] ?? '') : (string) $change['text'];
        $deliveries = [];
        foreach ($pending as $row) {
            if ($row['kind'] !== $kind) continue;
            $deliveries[] = ['customer' => $row['customer'], 'body' => $body, 'kind' => $kind];
        }
        return $deliveries;
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'active' => 'فعال', 'expired' => 'منقضی', 'disabled' => 'غیرفعال',
            'limited' => 'محدودشده', 'on_hold' => 'در انتظار', default => 'نامعلوم',
        };
    }

    private static function label(string $customer): string
    {
        $tail = substr($customer, -4);
        return 'مشتری ' . self::digits($tail === '' ? '—' : $tail);
    }

    private static function digits(string $value): string
    {
        return strtr($value, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }

    private static function amount(int $value): string
    {
        $negative = $value < 0;
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\b)/', '٬', (string) abs($value));
        return ($negative ? '-' : '') . self::digits($grouped);
    }

    private static function bytes(int $bytes): string
    {
        if ($bytes >= 1073741824) return self::digits(rtrim(rtrim(number_format($bytes / 1073741824, 2, '.', ''), '0'), '.')) . ' گیگابایت';
        if ($bytes >= 1048576) return self::digits(rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.')) . ' مگابایت';
        return self::digits((string) $bytes) . ' بایت';
    }

    private static function date(int $stamp): string
    {
        return self::digits(gmdate('Y-m-d H:i', $stamp));
    }
    public static function labelFor(string $customer): string { return self::label($customer); }
    public static function shortIdFor(string $customer): string
    {
        return str_starts_with($customer, 'web:')
            ? 'web:' . substr($customer, -8)
            : (strlen($customer) > 12 ? '…' . substr($customer, -8) : $customer);
    }

}
