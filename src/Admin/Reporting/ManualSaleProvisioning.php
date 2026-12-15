<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Orders\Pricing\CustomDuration;
use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Orders\Pricing\PlanPrices;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\Delivery;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use InvalidArgumentException;
use PDO;
use Throwable;

final class ManualSaleProvisioning
{
    public const SOURCE = 'manual_management';

    public static function panels(PDO $pdo): array
    {
        $rows = $pdo->query("SELECT * FROM marzban_panel WHERE status='active' ORDER BY position, id")->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, self::supportsPanel(...)));
    }

    private static function supportsPanel(array $panel): bool
    {
        return Delivery::panelReconcilable($panel) && !in_array($panel['type'], ['jovadpanel', 'guard'], true)
            && ($panel['national_net_status'] ?? '') !== 'on_national_net' && !empty($panel['code_panel']);
    }

    private static function panel(PDO $pdo, string $value, bool $byName = false): ?array
    {
        $column = $byName ? 'name_panel' : 'code_panel';
        $query = $pdo->prepare("SELECT * FROM marzban_panel WHERE $column=? AND status='active' LIMIT 2");
        $query->execute([$value]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 && self::supportsPanel($rows[0]) ? $rows[0] : null;
    }

    public static function renewalCandidates(PDO $pdo, string $term, int $page = 0): array
    {
        $term = trim($term);
        if ($term === '' || strlen($term) > 4000) {
            return [];
        }
        $manual = ManualSales::subscriptions($pdo, $term, 'name', $page);
        $candidates = array_map(static fn (array $row): array => [
            'key' => $row['id'], 'id' => $row['provider_id'] ?? $row['id'], 'username' => $row['username'], 'panel' => $row['panel_name'],
        ], $manual);
        if (count($candidates) >= 9 || strlen($term) > ServiceSearch::MAX_QUERY_LENGTH) {
            return $candidates;
        }
        $scope = ServiceSearch::ADMIN_STATUS . " AND NOT EXISTS (SELECT 1 FROM admin_manual_subscription x WHERE x.source_invoice=BINARY invoice.id_invoice)";
        $exact = ltrim(ServiceSearch::asciiDigits($term), '#');
        [$condition, $params] = ServiceSearch::condition($pdo, $term, $scope, []);
        $number = ServiceSearch::numericId($term);
        if ($number !== null) {
            $condition = "($condition) OR BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(user_info),user_info,NULL),'$.panel_user_id'))=:manual_panel_id";
            $params[':manual_panel_id'] = $number;
        }
        $offset = $page === 0 ? 0 : max(0, min(9999, $page) * 8 - ManualSales::subscriptionCount($pdo, $term));
        $limit = 9 - count($candidates);
        $query = $pdo->prepare("SELECT id_invoice, username, Service_location FROM invoice
            WHERE ($scope) AND (BINARY id_invoice=:manual_exact OR ($condition))
            ORDER BY (BINARY id_invoice=:manual_sort) DESC, time_sell DESC, id_invoice DESC LIMIT $limit OFFSET $offset");
        $query->execute([':manual_exact' => $exact, ':manual_sort' => $exact] + $params);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $candidates[] = ['key' => 'invoice:' . $row['id_invoice'], 'id' => $row['id_invoice'], 'username' => $row['username'], 'panel' => $row['Service_location']];
        }
        return $candidates;
    }

    public static function debtCandidates(PDO $pdo, string $term, int $page = 0): array
    {
        $candidates = self::renewalCandidates($pdo, $term, $page);
        if ($candidates !== [] || $page !== 0) {
            return $candidates;
        }
        foreach (ServiceSearch::adminRebeccaMatches($pdo, $term) as $match) {
            $panel = self::panel($pdo, $match['panel'], true);
            $name = $match['account']['username'] ?? '';
            $id = ServiceSearch::numericId($match['account']['id'] ?? null);
            if ($panel !== null && $id !== null && is_string($name) && $name !== '' && mb_strlen($name) <= 40) {
                $candidates[] = ['key' => 'rebecca:' . $panel['code_panel'] . ':' . $id . ':' . $name,
                    'id' => $id, 'username' => $name, 'panel' => $panel['name_panel']];
                if (count($candidates) === 8) {
                    break;
                }
            }
        }
        return $candidates;
    }

    public static function registerDebt(PDO $pdo, object $provider, string $admin, string $id, string $target, int $amount): array
    {
        if (!ManualSales::validId($id) || $amount < 1 || $amount > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ بدهی را به‌صورت عدد صحیح و بیشتر از صفر وارد کنید.');
        }
        $expectedId = null;
        if (str_starts_with($target, 'rebecca:')) {
            [, $code, $expectedId, $name] = array_pad(explode(':', $target, 4), 4, '');
            $panel = self::panel($pdo, $code);
            if (($panel['type'] ?? '') !== 'rebecca' || ServiceSearch::numericId($expectedId) === null || $name === '') {
                throw new InvalidArgumentException('اشتراک ربکا را دوباره از نتایج جست‌وجو انتخاب کنید.');
            }
            $invoice = null;
            $sub = null;
        } else {
            [$sub, $invoice, $panel, $name] = self::resolve($pdo, $target, false);
        }
        $lock = PanelLimits::panel_limit_lock_acquire($panel['name_panel']);
        if ($lock === null) {
            throw new InvalidArgumentException('موقعیت در حال پردازش است. دوباره تأیید کنید.');
        }
        $serviceLock = bin2hex(random_bytes(16));
        $serviceKey = null;
        $locked = false;
        try {
            if ($existing = ManualSales::find($pdo, $id, includeDeleted: true)) {
                if ($existing['admin_id'] !== $admin || $existing['state'] !== 'delivered' || $existing['order_kind'] !== 'debt') {
                    throw new InvalidArgumentException('این ثبت بدهی قابل اجرا نیست.');
                }
                return $existing;
            }
            ManualSubscriptionRename::assertAliasIdle($pdo, $panel, $name, $expectedId);
            $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
            $source = $pdo->prepare('SELECT * FROM invoice WHERE Service_location=? AND BINARY username=? AND '
                . ServiceSearch::ADMIN_STATUS . ' LIMIT 2');
            $source->execute([$panel['name_panel'], $name]);
            $matches = $source->fetchAll(PDO::FETCH_ASSOC);
            if (count($matches) > 1 || ($invoice !== null && ($matches[0]['id_invoice'] ?? null) !== $invoice['id_invoice'])) {
                throw new InvalidArgumentException('حساب اشتراک در ربات یکتا و قابل تطبیق نیست.');
            }
            $invoice = $matches[0] ?? null;
            $attached = $pdo->prepare('SELECT id FROM admin_manual_subscription
                WHERE (panel_code=? AND BINARY username=?) OR source_invoice=? LIMIT 2');
            $attached->execute([$panel['code_panel'], $name, $invoice['id_invoice'] ?? null]);
            $attachedIds = $attached->fetchAll(PDO::FETCH_COLUMN);
            if (count($attachedIds) > 1 || ($sub !== null && ($attachedIds[0] ?? null) !== $sub['id'])) {
                throw new InvalidArgumentException('پروندهٔ اشتراک در دفتر دستی یکتا نیست.');
            }
            $idInLedger = $attachedIds[0] ?? $id;
            $serviceKey = ReservationStore::serviceKey($invoice['id_invoice'] ?? $idInLedger, '', '');
            $locked = $identity === null ? ReservationStore::lockAcquire($pdo, $serviceKey, $serviceLock)
                : ReservationStore::lockAcquireExisting($pdo, $serviceKey, $serviceLock);
            if (!$locked) {
                throw new InvalidArgumentException('اشتراک مشغول است. دوباره تأیید کنید.');
            }
            $sub = ManualSales::subscription($pdo, $idInLedger);
            if ($attachedIds !== [] && $sub === null) {
                throw new InvalidArgumentException('پرونده تغییر کرده است. اشتراک را دوباره جست‌وجو کنید.');
            }
            if ($sub !== null && $panel['type'] === 'rebecca') {
                ManualSubscriptionRename::assertIdle($pdo, $sub['id']);
            }
            if ($identity !== null && $sub === null && $invoice === null) {
                throw new InvalidArgumentException('اتصال حساب به دفتر فروش دستی تأیید نشد.');
            }
            if ($invoice !== null) {
                $fresh = SubscriptionInvoice::find($pdo, (string) $invoice['id_user'], $name, $invoice['id_invoice']);
                if ($fresh === null || $fresh['Service_location'] !== $panel['name_panel']) {
                    throw new InvalidArgumentException('اتصال اشتراک تغییر کرده است. دوباره بررسی کنید.');
                }
                $invoice = $fresh;
                $identity = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            }
            if ($identity !== null) {
                self::requireNoStagedEffects($pdo, $sub, $invoice);
            }
            $check = $pdo->prepare("SELECT 1 FROM admin_manual_sale WHERE subscription_id=? AND order_kind='debt' AND state='delivered' LIMIT 1");
            $check->execute([$idInLedger]);
            if ($check->fetchColumn() !== false) {
                throw new InvalidArgumentException('بدهی قبلی این اشتراک ثبت شده است. می‌توانید مبلغ همان سند را از سفارش‌های اشتراک اصلاح کنید.');
            }
            $live = $identity === null ? self::inspect($provider, $panel, $name, withRebeccaId: true)
                : self::inspectClaim($identity, $sub, $invoice);
            if (empty($live['exists']) || $live['status'] === 'deleted'
                || ($expectedId !== null && $expectedId !== ManualSales::providerId($live['raw']))
                || (($sub !== null || $invoice !== null) && !self::sameAccount($sub, $invoice, $panel, $live))
                || self::identity($live['raw']) === null) {
                throw new InvalidArgumentException('هویت فعلی اشتراک از پنل تأیید نشد. اشتراک را دوباره بررسی کنید.');
            }
            ManualSubscriptionRename::assertAliasIdle($pdo, $panel, $name, ManualSales::providerId($live['raw']));
            return Store::tx($pdo, static function () use ($pdo, $admin, $id, $amount, $name, $panel, $live, $invoice, $sub, $idInLedger): array {
                $now = time();
                if ($sub === null) {
                    self::insertSubscription($pdo, $idInLedger, $panel, $name, $invoice['id_invoice'] ?? null, $now);
                }
                self::updateSubscription($pdo, $idInLedger, $panel['code_panel'], $panel['name_panel'], $name, $live, []);
                $evidence = self::snapshot($live);
                unset($evidence['link']);
                $pdo->prepare("INSERT INTO admin_manual_sale (id,subscription_id,admin_id,panel_code,panel_name,username,
                    gigabytes,days,amount,order_kind,paid_requested,ip_limit,state,created_at,delivery_at,evidence)
                    VALUES (?,?,?,?,?,?,0,0,?,'debt',0,0,'delivered',?,?,?)")
                    ->execute([$id, $idInLedger, $admin, $panel['code_panel'], $panel['name_panel'], $name, $amount, $now, $now,
                        Claims::json(['verified' => $evidence])]);
                return ManualSales::find($pdo, $id);
            });
        } finally {
            if ($locked) {
                ReservationStore::lockRelease($pdo, $serviceKey, $serviceLock);
            }
            PanelLimits::panel_limit_lock_release($lock);
        }
    }

    private static function resolve(PDO $pdo, string $target, bool $renewing = true): array
    {
        $sub = ManualSales::validId($target) ? ManualSales::subscription($pdo, $target) : null;
        $source = $sub['source_invoice'] ?? (str_starts_with($target, 'invoice:') ? substr($target, 8) : null);
        if ($sub === null && ($source === null || $source === '' || strlen($source) > 200)) {
            throw new InvalidArgumentException('اشتراک پیدا نشد.');
        }
        $invoice = null;
        if ($source !== null) {
            $query = $pdo->prepare('SELECT * FROM invoice WHERE BINARY id_invoice=? LIMIT 1');
            $query->execute([$source]);
            $invoice = $query->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($invoice === null || ($renewing && (!SubscriptionInvoice::canExtend($invoice) || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)))) {
                throw new InvalidArgumentException('اشتراک اصلی یکتا یا قابل تمدید نیست.');
            }
        }
        $panel = $invoice === null ? self::panel($pdo, $sub['panel_code']) : self::panel($pdo, $invoice['Service_location'], true);
        if ($panel === null) {
            throw new InvalidArgumentException('موقعیت فعال و سازگار پیدا نشد.');
        }
        $username = $invoice['username'] ?? $sub['username'];
        return [$sub, $invoice, $panel, $username];
    }

    /** @return array<string, int|null> */
    public static function suggestedPrices(PDO $pdo, array $draft): array
    {
        $prices = array_fill_keys(array_keys(PlanPrices::GROUPS), null);
        try {
            $panel = isset($draft['target']) ? self::resolve($pdo, $draft['target'], false)[2]
                : self::panel($pdo, (string) ($draft['panel'] ?? ''));
        } catch (InvalidArgumentException $error) {
            return $prices;
        }
        if ($panel === null) {
            return $prices;
        }

        foreach (array_keys($prices) as $role) {
            $volumeRate = ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomvolume', $role);
            $duration = CustomDuration::fx_duration_config($panel, $role);
            if ($duration['enabled']) {
                $tariff = $duration['tariffs'][$draft['days']] ?? null;
                if ($tariff === null || ($volumeRate === null
                    && ($tariff == 0 || in_array($draft['days'], $duration['surcharge_days'], true)))) {
                    continue;
                }
            } elseif ($volumeRate === null || ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomtime', $role) === null) {
                continue;
            }
            try {
                $base = CustomDuration::fx_custom_price($panel, $role, $draft['volume'], $draft['days']);
            } catch (InvalidArgumentException $error) {
                continue;
            }
            $amount = round((float) ExchangePricing::fxFinalizeAmount($base, $panel, ['custom_volume', 'custom_time']));
            if (is_finite($amount) && $amount >= 0 && $amount <= ManualSales::MAX_PRICE) {
                $prices[$role] = (int) $amount;
            }
        }
        return $prices;
    }

    public static function live(PDO $pdo, object $provider, array $subscription): ?array
    {
        try {
            [, , $live] = self::currentSnapshot($pdo, $provider, $subscription['id']);
            return $live;
        } catch (InvalidArgumentException $error) {
            return null;
        }
    }

    /** Explicit delivery of a Rebecca subscription requires a current, verified link. */
    public static function deliverySnapshot(PDO $pdo, object $provider, string $subscription): array
    {
        try {
            [$sub, $panel, $live] = self::currentSnapshot($pdo, $provider, $subscription);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('لینک فعلی اشتراک از پنل تأیید نشد. دوباره بررسی کنید.');
        }
        if ($panel['type'] === 'rebecca' && ($live['link'] ?? null) === null) {
            throw new InvalidArgumentException('لینک فعلی اشتراک از پنل تأیید نشد. دوباره بررسی کنید.');
        }
        return [
            'subscription' => $sub,
            'snapshot' => $live ?? (Claims::decode($sub['snapshot']) ?? []),
        ];
    }

    private static function currentSnapshot(PDO $pdo, object $provider, string $id): array
    {
        [$sub, $invoice, $panel, $name] = self::resolve($pdo, $id, false);
        if ($sub === null) {
            throw new InvalidArgumentException('اشتراک پیدا نشد.');
        }
        if ($panel['type'] === 'rebecca') {
            ManualSubscriptionRename::assertIdle($pdo, $id);
            $claim = $invoice === null ? RebeccaAccountClaims::forPanel($pdo, $panel) : RebeccaAccountClaims::forInvoice($pdo, $invoice);
            if ($claim === null && self::hasRecordedClaim($pdo, $id)) {
                return [$sub, $panel, null];
            }
            $live = $claim === null ? self::inspectRenewal($provider, $panel, $name) : self::inspectClaim($claim, $sub, $invoice);
            if (!self::sameRenewalAccount($sub, $invoice, $panel, $live)
                || (!empty($live['id_from_alias_list']) && ($sub['link_hash'] === null
                    || $sub['link_hash'] !== ManualSales::linkHash(ManualSales::remoteLink($live['raw']))))) {
                return [$sub, $panel, null];
            }
            [$current, $currentInvoice, $currentPanel, $currentName] = self::resolve($pdo, $id, false);
            ManualSubscriptionRename::assertIdle($pdo, $id);
            $fields = array_flip(['id', 'provider_id', 'source_invoice', 'panel_code', 'panel_name', 'username', 'identity_hash', 'link_hash']);
            $panelFields = array_flip(['id', 'code_panel', 'name_panel', 'type', 'url_panel', 'api_key']);
            if ($current === null || array_intersect_key($current, $fields) !== array_intersect_key($sub, $fields)
                || $currentName !== $name || array_intersect_key($currentPanel, $panelFields) !== array_intersect_key($panel, $panelFields)
                || ($currentInvoice['id_user'] ?? null) !== ($invoice['id_user'] ?? null)
                || ServiceSearch::cachedPanelUserId($currentInvoice ?? []) !== ServiceSearch::cachedPanelUserId($invoice ?? [])) {
                throw new InvalidArgumentException('اتصال اشتراک تغییر کرده است. دوباره بررسی کنید.');
            }
            $sub = $current;
        } else {
            $live = self::inspect($provider, $panel, $name);
            if (!self::sameAccount($sub, $invoice, $panel, $live)) {
                return [$sub, $panel, null];
            }
        }
        return [$sub, $panel, self::rememberSnapshot($pdo, $sub, $live)];
    }

    private static function hasRecordedClaim(PDO $pdo, string $subscription): bool
    {
        $query = $pdo->prepare("SELECT 1 FROM admin_manual_sale WHERE subscription_id=?
            AND (JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(evidence), evidence, NULL), '$.claim_required')) = 'true'
            OR JSON_CONTAINS_PATH(IF(JSON_VALID(evidence), evidence, NULL), 'one', '$._rebecca')) LIMIT 1");
        $query->execute([$subscription]);
        return $query->fetchColumn() !== false;
    }

    public static function overview(PDO $pdo, string $term, string $sort, int $page, bool $debtOnly = false): array
    {
        $rows = ManualSales::subscriptions($pdo, $term, $sort, $page, $debtOnly);
        $pending = [];
        foreach (array_slice($rows, 0, 8) as $row) {
            $saved = Claims::decode($row['snapshot']) ?? [];
            if ($row['provider_id'] !== null && time() - (int) ($saved['observed_at'] ?? 0) > 180) {
                $pending[$row['panel_name']][$row['username']] = $row;
            }
        }
        if ($pending === []) {
            return $rows;
        }
        $marks = implode(',', array_fill(0, count($pending), '?'));
        $panels = $pdo->prepare("SELECT name_panel FROM marzban_panel WHERE type='rebecca' AND status='active' AND name_panel IN ($marks) LIMIT 2");
        $panels->execute(array_keys($pending));
        $changed = false;
        foreach ($panels->fetchAll(PDO::FETCH_COLUMN) as $panel) {
            foreach (Rebecca::rebeccaListUsers($panel, usernames: array_keys($pending[$panel])) as $raw) {
                $row = $pending[$panel][$raw['username'] ?? ''] ?? null;
                if ($row === null || (string) ($raw['id'] ?? '') !== $row['provider_id']) {
                    continue;
                }
                $live = ProviderState::snapshotFromDatauser($raw, 'rebecca');
                if (!empty($live['exists'])) {
                    self::rememberSnapshot($pdo, $row, $live);
                    $changed = true;
                }
            }
        }
        return $changed ? ManualSales::subscriptions($pdo, $term, $sort, $page, $debtOnly) : $rows;
    }

    private static function rememberSnapshot(PDO $pdo, array $subscription, array $live): array
    {
        $snapshot = self::snapshot($live);
        $saved = $snapshot;
        unset($saved['link']);
        $pdo->prepare('UPDATE admin_manual_subscription SET snapshot=? WHERE id=? AND snapshot <=> ?
            AND BINARY username=? AND BINARY panel_code=? AND BINARY panel_name=?
            AND BINARY provider_id <=> ? AND BINARY source_invoice <=> ?')
            ->execute([Claims::json($saved), $subscription['id'], $subscription['snapshot'], $subscription['username'],
                $subscription['panel_code'], $subscription['panel_name'], $subscription['provider_id'], $subscription['source_invoice']]);
        return $snapshot;
    }

    public static function submit(PDO $pdo, object $provider, string $admin, array $draft): array
    {
        $id = (string) ($draft['id'] ?? '');
        if (!ManualSales::validId($id)) {
            throw new InvalidArgumentException('کد تأیید سفارش معتبر نیست.');
        }
        if ($existing = self::existingSubmission($pdo, $id, $admin)) {
            return $existing;
        }
        $volume = (int) ($draft['volume'] ?? 0);
        $days = (int) ($draft['days'] ?? 0);
        $price = ManualSales::settlementAmount($draft['price'] ?? null);
        if ($volume < 1 || $volume > 100000 || $days < 1 || $days > 3650 || $price === null || $price > ManualSales::MAX_PRICE
            || !is_bool($draft['paid'] ?? null)) {
            throw new InvalidArgumentException('حجم، مدت، مبلغ یا وضعیت پرداخت معتبر نیست.');
        }
        $draft['price'] = $price;
        return !empty($draft['target']) ? self::renew($pdo, $provider, $admin, $draft) : self::create($pdo, $provider, $admin, $draft);
    }

    private static function existingSubmission(PDO $pdo, string $id, string $admin): ?array
    {
        $order = ManualSales::find($pdo, $id, includeDeleted: true);
        if ($order !== null && ($order['admin_id'] !== $admin || $order['state'] === 'deleted')) {
            throw new InvalidArgumentException('این سفارش به پیش‌نویس شما تعلق ندارد.');
        }
        return $order;
    }

    private static function create(PDO $pdo, object $provider, string $admin, array $draft): array
    {
        $username = ManualSales::username((string) ($draft['username'] ?? ''));
        $panel = self::panel($pdo, (string) ($draft['panel'] ?? ''));
        if ($username === null || $panel === null) {
            throw new InvalidArgumentException('نام اشتراک یا موقعیت صدور معتبر نیست.');
        }
        $id = $draft['id'];
        $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
        $lock = PanelLimits::panel_limit_lock_acquire($panel['name_panel']);
        if ($lock === null) {
            throw new InvalidArgumentException('موقعیت در حال پردازش است. دوباره تأیید کنید.');
        }
        try {
            if ($existing = self::existingSubmission($pdo, $id, $admin)) {
                return $existing;
            }
            ManualSubscriptionRename::assertAliasIdle($pdo, $panel, $username);
            $duplicate = $pdo->prepare("SELECT 1 FROM admin_manual_subscription x JOIN admin_manual_sale m ON m.subscription_id=x.id
                WHERE x.panel_code=? AND x.username=? AND m.state<>'failed' LIMIT 1");
            $duplicate->execute([$panel['code_panel'], $username]);
            $nameInUse = $pdo->prepare('SELECT 1 FROM invoice WHERE Service_location=? AND username=? LIMIT 1');
            $nameInUse->execute([$panel['name_panel'], $username]);
            if ($duplicate->fetchColumn() !== false || $nameInUse->fetchColumn() !== false) {
                throw new InvalidArgumentException('این نام در موقعیت انتخابی قبلاً ثبت شده است.');
            }
            $stats = PanelLimits::panel_limit_stats($panel);
            if (isset($stats['limit'])) {
                $manual = $pdo->prepare("SELECT COUNT(*) FROM admin_manual_subscription x JOIN admin_manual_sale m ON m.id=x.id
                    WHERE x.panel_code=? AND x.source_invoice IS NULL AND x.created_at>=? AND m.order_kind='sale' AND m.state<>'failed'");
                $manual->execute([$panel['code_panel'], $stats['reset_at']]);
                if ($stats['used'] + (int) $manual->fetchColumn() >= $stats['limit']) {
                    throw new InvalidArgumentException('ظرفیت صدور این موقعیت تکمیل است.');
                }
            }
            if ($identity === null) {
                $before = self::inspect($provider, $panel, $username);
                if (empty($before['ok']) || !empty($before['exists'])) {
                    throw new InvalidArgumentException('آزاد بودن نام در پنل تأیید نشد. نام یا موقعیت را بررسی کنید.');
                }
            }
            $now = time();
            $evidence = ['expires' => $now + (int) $draft['days'] * 86400,
                'on_hold' => self::rebeccaStartsOnConnect($panel)];
            if ($identity !== null) {
                $evidence['claim_required'] = true;
            }
            $limit = ConnectionPolicy::customIpLimit($panel);
            Store::tx($pdo, static function () use ($pdo, $draft, $admin, $panel, $username, $id, $now, $limit, $evidence, $identity): void {
                self::insertSubscription($pdo, $id, $panel, $username, null, $now);
                $identity?->reserve(RebeccaAccountClaims::MANUAL, $id, $username);
                self::insertOrder($pdo, $draft, $id, $admin, $panel, $username, 'sale', $limit, $evidence, $now);
            });
        } finally {
            PanelLimits::panel_limit_lock_release($lock);
        }
        $order = self::checkPersistedDraft($pdo, $id, $draft);
        if ($order['state'] !== 'provisioning') {
            return $order;
        }
        $remote = [];
        $payload = ['expire' => $evidence['expires'], 'data_limit' => (int) $draft['volume'] * RX_PF_GIB,
            'from_id' => $admin, 'username' => '', 'type' => 'manual sale ' . $id, 'ip_limit' => $limit, 'manual_management' => true];
        if ($identity !== null) {
            return self::completeClaimSale($pdo, $identity, $order, $payload);
        }
        try {
            $remote = $provider->createUser($panel['name_panel'], 'customvolume', $username, $payload, false);
        } catch (Throwable $error) {
            error_log('[manual management] Sale needs review ' . $id . ' ' . $error::class);
        }
        $acknowledged = ($remote['status'] ?? '') === 'successful' && ($remote['username'] ?? null) === $username;
        if ($acknowledged) {
            $evidence += ['acknowledged' => true, 'identity' => self::identity($remote),
                'provider_id' => ManualSales::providerId($remote)];
        }
        if ($acknowledged || $panel['type'] === 'rebecca') {
            return self::checkSale($pdo, $provider, $order, $panel, $evidence, $acknowledged ? $remote : []);
        }
        return self::saleReview($pdo, $order, $evidence, 'unconfirmed');
    }

    private static function renew(PDO $pdo, object $provider, string $admin, array $draft): array
    {
        $target = (string) $draft['target'];
        [$subscription, $invoice, $panel, $expectedName] = self::resolve($pdo, $target);
        $identity = $invoice === null ? RebeccaAccountClaims::forPanel($pdo, $panel) : RebeccaAccountClaims::forInvoice($pdo, $invoice);
        $invoiceId = $invoice['id_invoice'] ?? '';
        $expectedOwner = $invoice['id_user'] ?? null;
        $expectedPanel = $panel['id'];
        $id = $draft['id'];
        $lockOwner = bin2hex(random_bytes(16));
        $serviceKey = ReservationStore::serviceKey($invoiceId !== '' ? $invoiceId : $subscription['id'], '', '');
        if ($invoiceId !== '' && !SubscriptionInvoice::holdChange($pdo, $invoiceId)) {
            throw new InvalidArgumentException('تغییر دیگری روی این اشتراک در جریان است.');
        }
        try {
            if (!($identity === null ? ReservationStore::lockAcquire($pdo, $serviceKey, $lockOwner)
                : ReservationStore::lockAcquireExisting($pdo, $serviceKey, $lockOwner))) {
                throw new InvalidArgumentException('اشتراک مشغول است. دوباره تأیید کنید.');
            }
            if ($existing = self::existingSubmission($pdo, $id, $admin)) {
                return $existing;
            }
            [$subscription, $invoice, $panel, $username] = self::resolve($pdo, $target);
            if (($invoice['id_invoice'] ?? '') !== $invoiceId || ($invoice['id_user'] ?? null) !== $expectedOwner
                || $panel['id'] !== $expectedPanel || $username !== $expectedName
                || ReservationStore::serviceKey($invoice['id_invoice'] ?? $subscription['id'], '', '') !== $serviceKey) {
                throw new InvalidArgumentException('اتصال اشتراک تغییر کرده است. دوباره بررسی کنید.');
            }
            if ($invoiceId !== '' && $subscription === null) {
                $query = $pdo->prepare('SELECT id FROM admin_manual_subscription WHERE source_invoice=?');
                $query->execute([$invoiceId]);
                $found = $query->fetchColumn();
                $subscription = $found !== false ? ManualSales::subscription($pdo, $found) : null;
            }
            $subId = $subscription['id'] ?? $id;
            if ($panel['type'] === 'rebecca') {
                ManualSubscriptionRename::assertIdle($pdo, $subId);
                if ($identity === null && self::hasRecordedClaim($pdo, $subId)) {
                    throw new InvalidArgumentException('هویت فعلی این اشتراک در پنل تأیید نشد.');
                }
            }
            $pending = $pdo->prepare("SELECT 1 FROM admin_manual_sale WHERE subscription_id=? AND state IN ('provisioning','review') LIMIT 1");
            $pending->execute([$subId]);
            if ($pending->fetchColumn() !== false) {
                throw new InvalidArgumentException('ابتدا سفارش در انتظار بررسی این اشتراک را تعیین تکلیف کنید.');
            }
            $pending = $pdo->prepare("SELECT 1 FROM renewal_operation WHERE service_key=? AND state IN ('applying','uncertain','reconciling','manual_review') LIMIT 1");
            $pending->execute([$serviceKey]);
            if ($pending->fetchColumn() !== false) {
                throw new InvalidArgumentException('یک تمدید قبلی هنوز تعیین تکلیف نشده است.');
            }
            if ($identity !== null) {
                $identity = ($invoice === null ? RebeccaAccountClaims::forPanel($pdo, $panel) : RebeccaAccountClaims::forInvoice($pdo, $invoice))
                    ?? throw new InvalidArgumentException('هویت اشتراک تأیید نشد.');
                self::requireNoStagedEffects($pdo, $subscription, $invoice);
            }
            $live = $identity === null ? self::inspectRenewal($provider, $panel, $username) : self::inspectClaim($identity, $subscription, $invoice);
            if (!self::sameRenewalAccount($subscription, $invoice, $panel, $live) || self::identity($live['raw']) === null) {
                throw new InvalidArgumentException('هویت فعلی این اشتراک در پنل تأیید نشد.');
            }
            $now = time();
            $plan = Plans::renewalCompute($now, 'reset_all', true, $live, $draft['volume'], $draft['days'], [
                'pending_supported' => Plans::renewalPendingSupported($panel['type']), 'panel_type' => $panel['type'],
            ]);
            if (!$plan['ok']) {
                throw new InvalidArgumentException('تمدید کامل برای وضعیت فعلی این اشتراک در دسترس نیست.');
            }
            $evidence = ['plan' => $plan, 'identity' => self::identity($live['raw']), 'panel' => $panel['name_panel'],
                'link_hash' => ManualSales::linkHash(ManualSales::remoteLink($live['raw']))];
            if ($identity !== null) {
                $evidence['_rebecca'] = $invoice === null
                    ? $identity->manualEvidence($subscription) : $identity->invoiceEvidence($invoice);
            }
            Store::tx($pdo, static function () use ($pdo, $subscription, $subId, $invoiceId, $panel, $username, $now, $draft, $admin, $live, $evidence): void {
                if ($subscription === null) {
                    self::insertSubscription($pdo, $subId, $panel, $username, $invoiceId, $now);
                    self::updateSubscription($pdo, $subId, $panel['code_panel'], $panel['name_panel'], $username, $live, []);
                }
                self::insertOrder($pdo, $draft, $subId, $admin, $panel, $username, 'renew', 0, $evidence, $now);
            });
            $order = self::checkPersistedDraft($pdo, $id, $draft);
            if ($order['state'] !== 'provisioning') {
                return $order;
            }
            try {
                $apply = static fn (): array => $provider->applyRenewalPlan($panel, $live['raw'], $invoice ?? [], [], $plan, [
                    'source' => self::SOURCE, 'service_key' => $serviceKey, 'lock_owner' => $lockOwner,
                    'op_id' => $id, 'ref' => $id, 'username' => $username,
                ]);
                $result = $identity === null ? $apply() : ReservationStore::withExistingSchema($pdo, $apply);
                $after = $identity === null ? self::inspectRenewal($provider, $panel, $username) : self::inspectClaim($identity, $subscription, $invoice);
                if (!empty($result['rx_renewal']['verified']) && self::renewalMatches($after, $evidence)
                    && ($panel['type'] !== 'rebecca' || self::sameRenewalAccount($subscription, $invoice, $panel, $after))) {
                    return self::complete($pdo, $order, $after);
                }
                if (!empty($result['no_mutation'])) {
                    return self::state($pdo, $id, 'failed');
                }
            } catch (Throwable $error) {
                error_log('[manual management] Renewal needs review ' . $id . ' ' . $error::class);
            }
            return self::state($pdo, $id, 'review');
        } finally {
            ReservationStore::lockRelease($pdo, $serviceKey, $lockOwner);
            if ($invoiceId !== '') {
                SubscriptionInvoice::releaseChange($pdo, $invoiceId);
            }
        }
    }

    public static function verify(PDO $pdo, object $provider, string $id): array
    {
        $order = ManualSales::find($pdo, $id) ?? throw new InvalidArgumentException('سفارش پیدا نشد.');
        if (!in_array($order['state'], ['review', 'provisioning'], true)) {
            return $order;
        }
        if (self::needsRecoveryAmountReview($order)) {
            return self::holdForAmountReview($pdo, $order);
        }
        if ($order['state'] === 'provisioning' && time() - (int) $order['created_at'] < 60) {
            return $order;
        }
        $evidence = Claims::decode($order['evidence']) ?? [];
        $panel = self::panel($pdo, $order['panel_code']);
        if ($panel === null || ($evidence['panel'] ?? $panel['name_panel']) !== $panel['name_panel']) {
            if ($panel === null || $panel['type'] === 'rebecca') {
                ManualSubscriptionRename::assertIdle($pdo, $order['subscription_id']);
            }
            return $order['order_kind'] === 'sale' ? self::saleReview($pdo, $order, $evidence, 'panel_unavailable') : $order;
        }
        if ($order['order_kind'] === 'renew') {
            return self::verifyRenewal($pdo, $provider, $order, $panel, $evidence);
        }
        $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
        if ($identity !== null) {
            return self::completeClaimSale($pdo, $identity, $order);
        }
        if (($evidence['claim_required'] ?? null) === true) {
            return $order;
        }
        if ($panel['type'] === 'rebecca' && ManualSubscriptionRename::available($pdo)) {
            $key = ReservationStore::serviceKey($order['subscription_id'], '', '');
            $owner = bin2hex(random_bytes(16));
            if (!ReservationStore::lockAcquire($pdo, $key, $owner)) {
                return $order;
            }
            try {
                ManualSubscriptionRename::assertIdle($pdo, $order['subscription_id']);
                $current = ManualSales::find($pdo, $id);
                if ($current === null || !in_array($current['state'], ['review', 'provisioning'], true)) {
                    return $current ?? $order;
                }
                if (self::needsRecoveryAmountReview($current)) {
                    return self::holdForAmountReview($pdo, $current);
                }
                return self::checkSale($pdo, $provider, $current, $panel, Claims::decode($current['evidence']) ?? []);
            } finally {
                ReservationStore::lockRelease($pdo, $key, $owner);
            }
        }
        return self::checkSale($pdo, $provider, $order, $panel, $evidence);
    }

    private static function completeClaimSale(PDO $pdo, RebeccaAccountClaims $identity, array $order, ?array $payload = null): array
    {
        $evidence = Claims::decode($order['evidence']) ?? [];
        $evidence['claim_required'] = true;
        try {
            $remote = $identity->provision(RebeccaAccountClaims::MANUAL, $order['subscription_id'], $order['username'],
                [], $payload ?? [], readOnly: $payload === null);
            if (($remote['no_mutation'] ?? null) === true) {
                return self::state($pdo, $order['id'], 'failed');
            }
            if ($remote !== null) {
                $live = ProviderState::snapshotFromDatauser($remote['provider_state'] + $remote, 'rebecca');
                if (!empty($live['ok'])) {
                    return self::complete($pdo, $order, $live, $remote);
                }
            }
        } catch (Throwable $error) {
            error_log('[manual management] Claim needs review ' . $order['id'] . ' ' . $error::class);
        }
        return self::saleReview($pdo, $order, $evidence, 'identity_unconfirmed');
    }

    private static function requireRebeccaOwner(RebeccaAccountClaims $identity, ?array $sub, ?array $invoice, string $name, array $raw): void
    {
        $kind = $invoice === null ? RebeccaAccountClaims::MANUAL : RebeccaAccountClaims::INVOICE;
        $owner = $invoice['id_invoice'] ?? $sub['id'] ?? '';
        $id = ManualSales::providerId($raw);
        if ($owner === '' || $id === null || ($sub !== null && $sub['provider_id'] !== null && $sub['provider_id'] !== $id)) {
            throw new InvalidArgumentException('هویت اشتراک تأیید نشد.');
        }
        $identity->requireConfirmed($kind, $owner, $name, $id);
    }

    private static function inspectClaim(RebeccaAccountClaims $claim, ?array $sub, ?array $invoice): array
    {
        $raw = $invoice !== null ? $claim->invoiceUser($invoice) : $claim->renewalUser($claim->manualOwner($sub));
        if ($sub !== null && ($sub['source_invoice'] !== ($invoice['id_invoice'] ?? null)
            || $sub['username'] !== $raw['username']
            || ($sub['provider_id'] !== null && $sub['provider_id'] !== $raw['panel_user_id']))) {
            throw new InvalidArgumentException('هویت اشتراک تأیید نشد.');
        }
        return ProviderState::snapshotFromDatauser($raw, 'rebecca');
    }

    private static function requireNoStagedEffects(PDO $pdo, ?array $sub, ?array $invoice, array $owned = []): void
    {
        if ($invoice === null) {
            ManualSubscriptionRename::assertNoManualEffects($pdo, $sub['id'], $owned['manual'] ?? '', $owned['renewal'] ?? '');
        } elseif (SubscriptionInvoice::stagedPending($pdo, $invoice, $owned) !== null) {
            throw new InvalidArgumentException('ابتدا عملیات قبلی این اشتراک را تعیین تکلیف کنید.');
        }
    }

    private static function checkSale(PDO $pdo, object $provider, array $order, array $panel, array $evidence, array $remote = []): array
    {
        $id = $order['id'];
        $live = self::inspect($provider, $panel, $order['username']);
        if ($remote !== [] && !empty($live['ok']) && empty($live['exists'])) {
            usleep(150000);
            $live = self::inspect($provider, $panel, $order['username']);
        }
        if (empty($live['ok'])) {
            return self::saleReview($pdo, $order, $evidence, 'read_failed');
        }
        if (empty($live['exists'])) {
            if ($panel['type'] !== 'rebecca' && empty($evidence['acknowledged']) && empty($evidence['identity'])
                && time() - (int) $order['created_at'] > RX_RN_LOCK_SECONDS) {
                return self::state($pdo, $id, 'failed');
            }
            return self::saleReview($pdo, $order, $evidence, 'not_visible');
        }
        if (!self::createdMatches($live, $order, $evidence, $panel)) {
            return self::saleReview($pdo, $order, $evidence, 'terms_mismatch');
        }

        $raw = $live['raw'];
        $rebecca = $panel['type'] === 'rebecca';
        $actualId = ManualSales::providerId($raw);
        $knownId = $evidence['provider_id'] ?? null;
        if ($rebecca && $actualId === null) {
            try {
                $actualId = Rebecca::rebeccaExactAccountId($panel['name_panel'], $order['username']);
            } catch (Throwable $error) {
                error_log('[manual management] Sale ID lookup ' . $id . ' ' . $error::class);
                return self::saleReview($pdo, $order, $evidence, 'read_failed');
            }
            $raw['panel_user_id'] = $actualId;
        }
        if ($knownId !== null && $actualId !== null && $knownId !== $actualId) {
            return self::saleReview($pdo, $order, $evidence, 'identity_mismatch');
        }
        $linkHash = ManualSales::linkHash(ManualSales::remoteLink($raw));
        $known = $evidence['identity'] ?? null;
        $same = $known !== null && ($known === self::identity($raw) || ($knownId === null && $known === $linkHash));
        if (!$same && ($remote === [] || $rebecca)) {
            $note = $raw['note'] ?? null;
            if (!is_string($note) && $rebecca) {
                try {
                    $response = Rebecca::rebeccaGetUser($panel['name_panel'], $order['username']);
                } catch (Throwable $error) {
                    error_log('[manual management] Sale identity lookup ' . $id . ' ' . $error::class);
                    return self::saleReview($pdo, $order, $evidence, 'read_failed');
                }
                $note = $response['data']['note'] ?? null;
            }
            if (!is_string($note) || !str_ends_with(trim($note), '| manual sale ' . $id)) {
                return self::saleReview($pdo, $order, $evidence, 'identity_unconfirmed');
            }
        }
        if ($rebecca && Rebecca::canonicalUserId($actualId) === null) {
            return self::saleReview($pdo, $order, $evidence, 'id_unavailable');
        }
        if ($rebecca) {
            $link = Rebecca::rebeccaSubscriptionUrl($raw, (string) ($panel['url_panel'] ?? ''))
                ?: Rebecca::rebeccaSubscriptionUrl($remote, (string) ($panel['url_panel'] ?? ''));
            if ($link === '') {
                return self::saleReview($pdo, $order, $evidence, 'link_unavailable');
            }
            $raw['subscription_url'] = $link;
        }
        $live['raw'] = $raw;
        return self::complete($pdo, $order, $live, $remote);
    }

    private static function saleReview(PDO $pdo, array $order, array $evidence, string $reason): array
    {
        $evidence['review_reason'] = $reason;
        if ($order['state'] === 'review' && Claims::decode($order['evidence']) === $evidence) {
            return $order;
        }
        return self::state($pdo, $order['id'], 'review', $evidence);
    }

    public static function reviewMessage(array $order): ?string
    {
        if (self::needsRecoveryAmountReview($order)) {
            return 'مبلغ سفارش برای ثبت دریافت یا تأیید تحویلِ این سفارش نیازمند بررسی مالی است. سوابق سفارش را بررسی کنید.';
        }
        if ($order['state'] === 'provisioning') {
            return 'صدور یا تمدید در جریان است. کمی بعد دوباره نتیجه را بررسی کنید.';
        }
        if ($order['state'] !== 'review') {
            return null;
        }
        $evidence = Claims::decode($order['evidence']) ?? [];
        return match ($evidence['review_reason'] ?? '') {
            'panel_unavailable' => 'موقعیت سفارش برای بررسی در دسترس نیست.',
            'read_failed' => 'خواندن وضعیت سرویس از پنل ناموفق بود. اتصال موقعیت را بررسی کنید.',
            'not_visible' => 'سرویس هنوز در پنل پیدا نشده است. همین سفارش را دوباره بررسی کنید.',
            'terms_mismatch' => 'حجم یا اعتبار سرویس در پنل با سفارش مطابقت ندارد. مشخصات را در پنل بررسی کنید.',
            'identity_mismatch', 'identity_unconfirmed' => 'تعلق سرویس روی پنل به این سفارش تأیید نشد.',
            'id_unavailable' => 'شناسهٔ عددی سرویس هنوز از ربکا دریافت نشده است.',
            'link_unavailable' => 'لینک اتصال اشتراک هنوز از ربکا دریافت نشده است.',
            'renewal_journal_unavailable' => 'سابقهٔ اجرای تمدید در دسترس نیست. همین سفارش را برای بررسی نگه دارید.',
            default => 'تحویل هنوز تأیید نشده است. وضعیت را از همین سفارش دوباره بررسی کنید.',
        };
    }

    public static function needsRecoveryAmountReview(array $order): bool
    {
        return in_array($order['state'], ['review', 'provisioning'], true)
            && ((ManualSales::shouldRecordInitialReceipt($order) && ManualSales::settlementAmount($order['amount']) === null)
                || (Claims::decode($order['evidence'] ?? null)['review_reason'] ?? null) === 'amount_changed');
    }

    private static function holdForAmountReview(PDO $pdo, array $order): array
    {
        if ($order['state'] === 'review') return $order;
        return Store::tx($pdo, static function () use ($pdo, $order): array {
            $current = ManualSales::find($pdo, $order['id'], true);
            if ($current !== null && self::needsRecoveryAmountReview($current)) {
                return self::state($pdo, $current['id'], 'review');
            }
            return $current ?? $order;
        });
    }

    public static function startsOnConnect(array $order): bool
    {
        $snapshot = (Claims::decode($order['evidence']) ?? [])['verified'] ?? [];
        return ($snapshot['status'] ?? '') === 'on_hold' && !empty($snapshot['pending_duration']);
    }

    public static function mayRemoveService(PDO $pdo, array $subscription): bool
    {
        $invoice = $subscription['source_invoice'];
        if ($invoice === null) {
            $check = $pdo->prepare("SELECT 1 FROM admin_manual_sale WHERE id=? AND subscription_id=?
                AND order_kind='sale' AND delivery_at IS NOT NULL");
            $check->execute([$subscription['id'], $subscription['id']]);
            return $check->fetchColumn() !== false;
        }
        $check = $pdo->prepare('SELECT 1 FROM invoice WHERE id_invoice=? AND bottype=?');
        $check->execute([$invoice, ManualSales::INVOICE_TYPE]);
        return $check->fetchColumn() !== false;
    }

    public static function deleteSubscription(PDO $pdo, string $id, ?object $provider = null): void
    {
        $sub = ManualSales::subscription($pdo, $id) ?? throw new InvalidArgumentException('اشتراک دستی پیدا نشد.');
        $invoiceId = $sub['source_invoice'];
        $key = ReservationStore::serviceKey($invoiceId ?? $id, '', '');
        $lock = bin2hex(random_bytes(16));
        $panel = self::panel($pdo, $sub['panel_code']);
        $identity = $panel === null ? null : RebeccaAccountClaims::forPanel($pdo, $panel);
        $holdsInvoice = $provider !== null && $invoiceId !== null;
        if ($holdsInvoice && !SubscriptionInvoice::holdChange($pdo, $invoiceId)) {
            throw new InvalidArgumentException('تغییر دیگری روی این اشتراک در جریان است.');
        }
        try {
            if (!($identity === null ? ReservationStore::lockAcquire($pdo, $key, $lock)
                : ReservationStore::lockAcquireExisting($pdo, $key, $lock))) {
                throw new InvalidArgumentException('اشتراک مشغول است. دوباره تلاش کنید.');
            }
            $sub = ManualSales::subscription($pdo, $id) ?? throw new InvalidArgumentException('اشتراک دستی پیدا نشد.');
            if ($sub['source_invoice'] !== $invoiceId) {
                throw new InvalidArgumentException('اتصال اشتراک تغییر کرده است. دوباره بررسی کنید.');
            }
            // Ledger-only removal has no provider parameter, so check the durable subscription binding too.
            $panelType = self::panel($pdo, $sub['panel_code'])['type'] ?? null;
            if ($panelType === null || $panelType === 'rebecca') {
                ManualSubscriptionRename::assertIdle($pdo, $id);
            }
            $invoice = $invoiceId === null ? null : SubscriptionRefunds::invoice($pdo, $invoiceId);
            $identity = $invoice === null ? $identity : RebeccaAccountClaims::forInvoice($pdo, $invoice);
            if ($identity !== null && ($invoiceId === null || $invoice !== null)) {
                self::requireNoStagedEffects($pdo, $sub, $invoice);
            }
            ManualSales::ensureRemovable($pdo, $id);
            if ($provider === null && $identity !== null && $sub['provider_id'] !== null) {
                self::requireRebeccaOwner($identity, $sub, $invoiceId === null ? null : ['id_invoice' => $invoiceId], $sub['username'],
                    ['panel_user_id' => $sub['provider_id']]);
            }
            if ($provider !== null) {
                self::removeService($pdo, $provider, $sub);
            }
            ManualSales::removeSubscription($pdo, $id, $provider !== null ? $invoiceId : null);
        } finally {
            ReservationStore::lockRelease($pdo, $key, $lock);
            if ($holdsInvoice) {
                SubscriptionInvoice::releaseChange($pdo, $invoiceId);
            }
        }
    }

    private static function removeService(PDO $pdo, object $provider, array $sub): void
    {
        if (!self::mayRemoveService($pdo, $sub)) {
            throw new InvalidArgumentException('برای اشتراک‌های افزوده‌شده، حذف از دفتر دستی در دسترس است.');
        }
        [, $invoice, $panel, $name] = self::resolve($pdo, $sub['id'], false);
        if ($invoice !== null && SubscriptionInvoice::hasOpenTransfer($pdo, $invoice['id_invoice'])) {
            throw new InvalidArgumentException('ابتدا انتقال یا جابه‌جایی در جریان این اشتراک را تعیین تکلیف کنید.');
        }
        $check = $pdo->prepare('SELECT 1 FROM invoice WHERE Service_location=? AND BINARY username=? AND ' . ServiceSearch::ADMIN_STATUS
            . ' AND id_invoice<>? LIMIT 1');
        $check->execute([$panel['name_panel'], $name, $invoice['id_invoice'] ?? '']);
        if ($check->fetchColumn() !== false) {
            throw new InvalidArgumentException('یک اشتراک دیگر ربات به همین سرویس متصل است.');
        }
        $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
        if ($identity !== null) {
            $id = $sub['provider_id'] ?? ($invoice === null ? null : ServiceSearch::cachedPanelUserId($invoice));
            if (!is_string($id)) {
                throw new InvalidArgumentException('هویت سرویس روی پنل برای حذف تأیید نشد.');
            }
            $kind = $invoice === null ? RebeccaAccountClaims::MANUAL : RebeccaAccountClaims::INVOICE;
            $owner = $invoice['id_invoice'] ?? $sub['id'];
            $identity->startRemoval($kind, $owner, $name, $id);
            if (!$identity->confirmRemoval($kind, $owner, $name, $id)) {
                throw new InvalidArgumentException('حذف اشتراک از پنل تأیید نشد. پرونده در دفتر دستی باقی است.');
            }
            return;
        }
        $before = self::inspect($provider, $panel, $name, withRebeccaId: true);
        if (self::removalConfirmed($before, $sub, $invoice, $panel)) {
            return;
        }
        if (($sub['identity_hash'] === null && $sub['provider_id'] === null && $sub['link_hash'] === null
                && ($invoice === null || ServiceSearch::cachedPanelUserId($invoice) === null))
            || !self::sameAccount($sub, $invoice, $panel, $before)) {
            throw new InvalidArgumentException('هویت سرویس روی پنل برای حذف تأیید نشد.');
        }
        $result = null;
        try {
            $result = $provider->RemoveUser($panel['name_panel'], $name);
        } catch (Throwable $error) {
            error_log('[manual management] Service removal outcome pending ' . $sub['id'] . ' ' . $error::class);
        }
        $after = self::inspect($provider, $panel, $name);
        if (self::removalConfirmed($after, $sub, $invoice, $panel)) {
            return;
        }
        if (in_array((int) ($result['http_code'] ?? 0), [401, 403], true)) {
            throw new InvalidArgumentException('پنل به کلید API این موقعیت اجازهٔ حذف اشتراک نمی‌دهد. پرونده در دفتر دستی باقی است.');
        }
        if (($result['status'] ?? '') === 'successful') {
            usleep(250000);
            if (self::removalConfirmed(self::inspect($provider, $panel, $name), $sub, $invoice, $panel)) {
                return;
            }
        }
        throw new InvalidArgumentException('حذف اشتراک از پنل تأیید نشد. پرونده در دفتر دستی باقی است.');
    }

    private static function removalConfirmed(array $live, array $sub, ?array $invoice, array $panel): bool
    {
        if (empty($live['ok'])) {
            return false;
        }
        if ($panel['type'] !== 'rebecca') {
            return empty($live['exists']);
        }
        if (!empty($live['exists'])) {
            return $live['status'] === 'deleted' && self::sameAccount($sub, $invoice, $panel, $live);
        }
        return ($live['http_code'] ?? 0) === 404
            && preg_match('/\Auser (?:not found|does not exist)[.!]?\z/iD', trim((string) ($live['error'] ?? ''))) === 1;
    }

    private static function verifyRenewal(PDO $pdo, object $provider, array $order, array $panel, array $evidence): array
    {
        $id = $order['id'];
        $sub = ManualSales::subscription($pdo, $order['subscription_id']);
        $key = ReservationStore::serviceKey($sub['source_invoice'] ?? $order['subscription_id'], '', '');
        $lock = bin2hex(random_bytes(16));
        $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
        if ($identity === null && isset($evidence['_rebecca'])) {
            return $order;
        }
        if (!($identity === null ? ReservationStore::lockAcquire($pdo, $key, $lock)
            : ReservationStore::lockAcquireExisting($pdo, $key, $lock))) {
            return $order;
        }
        try {
            $current = ManualSales::find($pdo, $id);
            if ($current === null || !in_array($current['state'], ['review', 'provisioning'], true)
                || $current['subscription_id'] !== $order['subscription_id'] || $current['order_kind'] !== 'renew'
                || $current['panel_code'] !== $order['panel_code'] || $current['username'] !== $order['username']) {
                return $current ?? $order;
            }
            $order = $current;
            $evidence = Claims::decode($order['evidence']) ?? [];
            if (($identity === null && isset($evidence['_rebecca']))
                || ($evidence['panel'] ?? $panel['name_panel']) !== $panel['name_panel']) {
                return $order;
            }
            if (self::needsRecoveryAmountReview($order)) {
                return self::holdForAmountReview($pdo, $order);
            }
            if ($panel['type'] === 'rebecca') {
                ManualSubscriptionRename::assertIdle($pdo, $order['subscription_id']);
            }
            $find = static fn (): ?array => ReservationStore::opFind($pdo, $id);
            $op = $identity === null ? $find() : ReservationStore::withExistingSchema($pdo, $find);
            if ($op === null) {
                return self::saleReview($pdo, $order, $evidence, 'renewal_journal_unavailable');
            }
            if ($op['source'] !== self::SOURCE || $op['service_key'] !== $key || $op['username'] !== $order['username']) {
                return $order;
            }
            $invoice = null;
            if ($panel['type'] === 'rebecca') {
                if ($op['name_panel'] !== $panel['name_panel'] || $op['ref'] !== $id) {
                    return $order;
                }
                try {
                    [$sub, $invoice, $boundPanel, $boundName] = self::resolve($pdo, $order['subscription_id']);
                } catch (InvalidArgumentException) {
                    return $order;
                }
                if ($sub === null || $boundPanel['id'] !== $panel['id'] || $boundName !== $order['username']) {
                    return $order;
                }
            }
            if ($identity !== null) {
                if (ReservationStore::serviceKey($invoice['id_invoice'] ?? $sub['id'], '', '') !== $key) {
                    return $order;
                }
                $proof = $invoice === null ? $identity->manualEvidence($sub) : $identity->invoiceEvidence($invoice);
                $target = Claims::decode($op['target_state'] ?? null);
                if (($target['_rebecca_provider_id'] ?? null) !== $proof['id']
                    || ($invoice !== null && ($target['_rebecca'] ?? null) !== $proof)
                    || (isset($evidence['_rebecca']) && $evidence['_rebecca'] !== $proof)) {
                    return $order;
                }
                self::requireNoStagedEffects($pdo, $sub, $invoice, ['manual' => $id, 'renewal' => $id]);
            }
            if ($op['state'] === 'failed' && in_array(ReservationStore::opStage($op), ['reset_failed', 'modify_failed'], true)) {
                return self::state($pdo, $id, 'failed');
            }
            try {
                $live = $identity === null ? self::inspectRenewal($provider, $panel, $order['username']) : self::inspectClaim($identity, $sub, $invoice);
            } catch (InvalidArgumentException) {
                return $order;
            }
            if (in_array(ReservationStore::opStage($op), ['modify_sent', 'done', 'reconciled'], true)
                && !ReservationStore::resetStillPending($op, $live) && self::renewalMatches($live, $evidence)
                && ($panel['type'] !== 'rebecca' || self::sameRenewalAccount($sub, $invoice, $panel, $live))) {
                return self::complete($pdo, $order, $live, reconcileRenewal: true);
            }
            return $order;
        } finally {
            ReservationStore::lockRelease($pdo, $key, $lock);
        }
    }

    private static function inspectRenewal(object $provider, array $panel, string $username): array
    {
        $live = self::inspect($provider, $panel, $username);
        if ($panel['type'] !== 'rebecca' || empty($live['exists'])) {
            return $live;
        }
        if (!in_array($live['status'], ['active', 'disabled', 'expired', 'limited', 'on_hold'], true)) {
            return ['ok' => false];
        }
        $observed = $live['raw']['panel_user_id'] ?? null;
        $id = $observed === null
            ? Rebecca::rebeccaExactAccountId($panel['name_panel'], $username)
            : Rebecca::canonicalUserId($observed);
        if ($id === null) {
            return ['ok' => false];
        }
        $live['raw']['panel_user_id'] = $id;
        $live['id_from_alias_list'] = $observed === null;
        return $live;
    }

    private static function sameRenewalAccount(?array $sub, ?array $invoice, array $panel, array $live): bool
    {
        if ($panel['type'] === 'rebecca') {
            if (empty($live['exists'])) {
                return false;
            }
            $id = $live['raw']['panel_user_id'];
            if ($sub !== null && ($sub['panel_code'] !== $panel['code_panel']
                || ($sub['provider_id'] !== null && $sub['provider_id'] !== $id))) {
                return false;
            }
            if ($invoice !== null) {
                $cached = json_decode((string) ($invoice['user_info'] ?? ''), true);
                $recorded = $cached['panel_user_id'] ?? null;
                if ($invoice['Service_location'] !== $panel['name_panel'] || ($recorded !== null
                    && (Rebecca::canonicalUserId($recorded) !== $id || ($cached['username'] ?? $invoice['username']) !== $invoice['username']))) {
                    return false;
                }
            }
            // A legacy link can corroborate an unbound subscription only when a link was actually recorded.
            if (!empty($sub['identity_hash']) && $sub['provider_id'] === null && $sub['link_hash'] === null
                && $sub['identity_hash'] !== self::identity($live['raw'])) {
                return false;
            }
        }
        return self::sameAccount($sub, $invoice, $panel, $live);
    }

    private static function inspect(object $provider, array $panel, string $username, bool $withRebeccaId = false): array
    {
        $live = ProviderState::panelSnapshot($provider, $panel['name_panel'], $username, $panel['type']);
        if (!empty($live['exists']) && $live['username'] !== $username) {
            return ['ok' => false];
        }
        if ($withRebeccaId && !empty($live['exists']) && $live['status'] !== 'deleted'
            && $panel['type'] === 'rebecca' && ManualSales::providerId($live['raw']) === null) {
            $live['raw']['panel_user_id'] = Rebecca::rebeccaExactAccountId($panel['name_panel'], $username);
        }
        return $live;
    }

    private static function rebeccaStartsOnConnect(array $panel): bool
    {
        return $panel['type'] === 'rebecca' && ($panel['conecton'] ?? '') === 'onconecton';
    }

    private static function createdMatches(array $live, array $order, array $evidence, array $panel): bool
    {
        if ($live['status'] === 'deleted' || $live['data_limit'] !== (int) $order['gigabytes'] * RX_PF_GIB) {
            return false;
        }
        $duration = (int) $order['days'] * 86400;
        if ($live['pending']) {
            return ($evidence['on_hold'] ?? ($panel['type'] === 'rebecca')) && $live['pending_duration'] !== null
                && abs($live['pending_duration'] - $duration) <= RX_PF_EXPIRE_TOLERANCE;
        }
        return abs($live['expire'] - (int) ($evidence['expires'] ?? ((int) $order['created_at'] + $duration))) <= RX_PF_EXPIRE_TOLERANCE;
    }

    private static function renewalMatches(array $live, array $evidence): bool
    {
        if (empty($live['exists']) || empty($evidence['identity']) || self::identity($live['raw']) !== $evidence['identity']
            || empty($evidence['plan']) || empty(Plans::renewalVerify($live, $evidence['plan'])['ok'])) {
            return false;
        }
        if (isset($evidence['_rebecca'])) {
            $id = $evidence['_rebecca']['id'] ?? null;
            return is_string($id) && Rebecca::canonicalUserId($id) === $id && ($live['raw']['panel_user_id'] ?? null) === $id;
        }
        return empty($evidence['link_hash']) || $evidence['link_hash'] === ManualSales::linkHash(ManualSales::remoteLink($live['raw']));
    }

    private static function identity(array $raw): ?string
    {
        $stable = ManualSales::providerId($raw);
        return $stable !== null ? hash('sha256', 'provider:' . $stable) : ManualSales::linkHash(ManualSales::remoteLink($raw));
    }

    private static function sameAccount(?array $sub, ?array $invoice, array $panel, array $live): bool
    {
        if (empty($live['exists'])) {
            return false;
        }
        $raw = $live['raw'];
        $samePanel = $sub === null || $sub['panel_code'] === $panel['code_panel'];
        $cached = $invoice === null ? null : ServiceSearch::cachedPanelUserId($invoice);
        if ($samePanel && !empty($sub['identity_hash'])) {
            return $sub['identity_hash'] === self::identity($raw)
                || ($sub['provider_id'] === null && $sub['link_hash'] === ManualSales::linkHash(ManualSales::remoteLink($raw)));
        }
        if ($samePanel && !empty($sub['provider_id'])) {
            return $sub['provider_id'] === ManualSales::providerId($raw);
        }
        if ($samePanel && !empty($sub['link_hash'])) {
            return $sub['link_hash'] === ManualSales::linkHash(ManualSales::remoteLink($raw));
        }
        return $invoice !== null && ($cached === null || $cached === ManualSales::providerId($raw));
    }

    private static function snapshot(array $live): array
    {
        return ProviderState::limits($live) + ['status' => $live['status'],
            'pending_duration' => $live['pending_duration'], 'observed_at' => time(), 'link' => ManualSales::remoteLink($live['raw'])];
    }

    private static function insertSubscription(PDO $pdo, string $id, array $panel, string $username, ?string $invoice, int $now): void
    {
        $pdo->prepare('INSERT INTO admin_manual_subscription (id, panel_code, panel_name, username, source_invoice, created_at)
            VALUES (?,?,?,?,?,?)')->execute([$id, $panel['code_panel'], $panel['name_panel'], $username, $invoice, $now]);
    }

    private static function insertOrder(PDO $pdo, array $draft, string $sub, string $admin, array $panel, string $name, string $kind, int $limit, array $evidence, int $now): void
    {
        $pdo->prepare("INSERT INTO admin_manual_sale (id, subscription_id, admin_id, panel_code, panel_name, username,
            gigabytes, days, amount, order_kind, paid_requested, ip_limit, state, created_at, evidence)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'provisioning',?,?)")->execute([
                $draft['id'], $sub, $admin, $panel['code_panel'], $panel['name_panel'], $name,
                (int) $draft['volume'], (int) $draft['days'], $draft['price'], $kind, $draft['paid'] ? 1 : 0, $limit, $now, Claims::json($evidence),
            ]);
    }

    private static function checkPersistedDraft(PDO $pdo, string $id, array $draft): array
    {
        $order = ManualSales::find($pdo, $id) ?? throw new InvalidArgumentException('سفارش پیدا نشد.');
        if ($order['state'] === 'provisioning' && (ManualSales::settlementAmount($order['amount']) !== $draft['price']
                || (int) $order['paid_requested'] !== (int) $draft['paid']
                || $order['paid_at'] !== null || (int) $order['payment_revision'] !== 0)) {
            return self::saleReview($pdo, $order, Claims::decode($order['evidence']) ?? [], 'amount_changed');
        }
        return $order;
    }

    private static function updateSubscription(PDO $pdo, string $id, string $code, string $panel, string $name, array $live, array $remote): void
    {
        $raw = $live['raw'] + $remote;
        $link = ManualSales::remoteLink($live['raw']) ?? ManualSales::remoteLink($remote);
        $snapshot = self::snapshot($live);
        unset($snapshot['link']);
        $pdo->prepare('UPDATE admin_manual_subscription SET panel_code=?, panel_name=?, username=?, link=COALESCE(?,link),
            link_hash=COALESCE(?,link_hash), identity_hash=COALESCE(?,identity_hash), provider_id=COALESCE(?,provider_id), snapshot=? WHERE id=?')
            ->execute([$code, $panel, $name, $link, ManualSales::linkHash($link), self::identity($raw), ManualSales::providerId($raw), Claims::json($snapshot), $id]);
    }

    private static function complete(PDO $pdo, array $expected, array $live, array $remote = [], bool $reconcileRenewal = false): array
    {
        return Store::tx($pdo, static function () use ($pdo, $expected, $live, $remote, $reconcileRenewal): array {
            $id = $expected['id'];
            $order = ManualSales::find($pdo, $id, true) ?? throw new InvalidArgumentException('سفارش پیدا نشد.');
            if (!in_array($order['state'], ['review', 'provisioning'], true)) {
                return $order;
            }
            foreach (['subscription_id', 'panel_code', 'panel_name', 'username', 'order_kind'] as $field) {
                if ($order[$field] !== $expected[$field]) return $order;
            }
            foreach (['amount', 'payment_revision', 'paid_at', 'paid_requested'] as $field) {
                if ($order[$field] !== $expected[$field]) {
                    return self::saleReview($pdo, $order, Claims::decode($order['evidence']) ?? [], 'amount_changed');
                }
            }
            if (self::needsRecoveryAmountReview($order)) {
                return self::state($pdo, $id, 'review');
            }
            $receipt = ManualSales::shouldRecordInitialReceipt($order) ? ManualSales::settlementAmount($order['amount']) : null;
            $now = time();
            self::updateSubscription($pdo, $order['subscription_id'], $order['panel_code'], $order['panel_name'], $order['username'], $live, $remote);
            if ($order['evidence'] === null && $order['order_kind'] === 'sale' && $order['subscription_id'] === $id) {
                // A previously started sale may still have the invoice created by the legacy workflow.
                $legacyData = array_intersect_key($live['raw'] + $remote, array_flip(['username', 'subscription_url', 'panel_user_id', 'uuid', 'links', 'configs']));
                $pdo->prepare("UPDATE invoice SET Status='active', user_info=?, time_sell=?
                    WHERE id_invoice=? AND bottype=? AND Status IN ('processing','manual_review')")
                    ->execute([Claims::json($legacyData), (string) $now, $id, ManualSales::INVOICE_TYPE]);
            }
            $actual = self::snapshot($live);
            unset($actual['link']);
            $evidence = (Claims::decode($order['evidence']) ?? []) + ['verified' => $actual];
            $pdo->prepare("UPDATE admin_manual_sale SET state='delivered', delivery_at=?, evidence=? WHERE id=?")
                ->execute([$now, Claims::json($evidence), $id]);
            if ($receipt !== null) {
                ManualSales::writePayment($pdo, $id, $order['admin_id'], 1, $receipt, $now, true, 'ثبت هنگام تأیید سفارش');
            }
            if ($reconcileRenewal) {
                ReservationStore::opUpdate($pdo, $id, ['state' => 'verified', 'stage' => 'reconciled',
                    'result_state' => self::snapshot($live), 'last_error' => null]);
                $journal = $pdo->prepare('SELECT state, stage FROM renewal_operation WHERE op_id=?');
                $journal->execute([$id]);
                if ($journal->fetch(PDO::FETCH_NUM) !== ['verified', 'reconciled']) {
                    throw new RuntimeException('manual_renewal_reconciliation_not_recorded');
                }
            }
            return ManualSales::find($pdo, $id);
        });
    }

    private static function state(PDO $pdo, string $id, string $state, ?array $evidence = null): array
    {
        $pdo->prepare("UPDATE admin_manual_sale SET state=?, evidence=COALESCE(?,evidence) WHERE id=? AND state IN ('review','provisioning')")
            ->execute([$state, $evidence === null ? null : Claims::json($evidence), $id]);
        return ManualSales::find($pdo, $id);
    }
}
