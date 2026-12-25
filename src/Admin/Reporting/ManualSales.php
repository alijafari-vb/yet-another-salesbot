<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Subscriptions\ServiceSearch;
use InvalidArgumentException;
use PDO;

final class ManualSales
{
    public const INVOICE_TYPE = 'admin_manual_sale'; // Legacy sales only.
    public const MAX_PRICE = 999999999999;
    public const SORTS = ['recent', 'name', 'name_desc', 'debt', 'debt_asc', 'quota', 'quota_desc'];
    public const ORDER_SORTS = ['recent', 'name', 'name_desc', 'amount', 'amount_asc', 'status', 'status_desc'];
    public const FILTERS = ['all' => 'همهٔ سفارش‌ها', 'unpaid' => 'پرداخت‌نشده‌ها', 'paid' => 'پرداخت‌شده‌ها',
        'renew' => 'تمدیدها', 'sale' => 'فروش‌ها', 'debt' => 'بدهی قبلی', 'review' => 'نیازمند بررسی'];
    public const ORDER_STATES = ['provisioning' => 'در حال اجرا', 'review' => 'نیازمند بررسی', 'failed' => 'انجام نشد'];

    public static function install(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale (
            id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            admin_id VARCHAR(32) NOT NULL, customer_id VARCHAR(32) NULL,
            panel_code VARCHAR(64) NOT NULL, panel_name VARCHAR(300) NOT NULL, username VARCHAR(40) NOT NULL,
            gigabytes INT UNSIGNED NOT NULL, days SMALLINT UNSIGNED NOT NULL, amount BIGINT UNSIGNED NOT NULL,
            ip_limit SMALLINT UNSIGNED NOT NULL, state VARCHAR(20) NOT NULL, created_at BIGINT UNSIGNED NOT NULL,
            delivery_at BIGINT UNSIGNED NULL, paid_at BIGINT UNSIGNED NULL, payment_revision INT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_ms_admin (admin_id, created_at), KEY idx_ms_customer (customer_id, created_at),
            KEY idx_ms_outstanding (state, paid_at, created_at), KEY idx_ms_panel_user (panel_code, username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale_payment (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sale_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision INT UNSIGNED NOT NULL, actor_id VARCHAR(32) NOT NULL, occurred_at BIGINT UNSIGNED NOT NULL,
            action VARCHAR(12) NOT NULL, amount BIGINT NOT NULL, reason VARCHAR(250) NOT NULL,
            UNIQUE KEY uniq_ms_payment (sale_id, revision), KEY idx_ms_payment_time (occurred_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_subscription (
            id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            panel_code VARCHAR(64) NOT NULL, panel_name VARCHAR(300) NOT NULL, username VARCHAR(191) NOT NULL,
            source_invoice VARCHAR(200) COLLATE utf8mb4_bin NULL,
            link TEXT NULL, link_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL, provider_id VARCHAR(191) NULL,
            snapshot TEXT NULL, created_at BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_ms_source_invoice (source_invoice), KEY idx_ms_link (link_hash),
            KEY idx_ms_username (username), KEY idx_ms_identity (panel_code, username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        if (!Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'subscription_id')) {
            $pdo->exec("ALTER TABLE admin_manual_sale
                ADD COLUMN subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD COLUMN order_kind VARCHAR(8) NOT NULL DEFAULT 'sale',
                ADD COLUMN paid_requested TINYINT NOT NULL DEFAULT 0,
                ADD COLUMN evidence MEDIUMTEXT NULL,
                ADD KEY idx_ms_subscription (subscription_id, state, created_at)");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale_price (
            sale_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, revision INT UNSIGNED NOT NULL,
            actor_id VARCHAR(32) NOT NULL, occurred_at BIGINT UNSIGNED NOT NULL,
            old_amount BIGINT UNSIGNED NOT NULL, new_amount BIGINT UNSIGNED NOT NULL, reason VARCHAR(250) NOT NULL,
            PRIMARY KEY (sale_id, revision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Each old sale already has a stable ID and its own legacy invoice. Keep those IDs and receipts.
        Store::tx($pdo, static function () use ($pdo): void {
            $pdo->exec("INSERT INTO admin_manual_subscription (id, panel_code, panel_name, username, source_invoice, created_at)
                SELECT id, panel_code, panel_name, username, id, created_at FROM admin_manual_sale WHERE subscription_id IS NULL
                ON DUPLICATE KEY UPDATE id=admin_manual_subscription.id");
            $rows = $pdo->query("SELECT m.id, i.user_info FROM admin_manual_sale m LEFT JOIN invoice i
                ON BINARY i.id_invoice=m.id AND i.bottype='admin_manual_sale' WHERE m.subscription_id IS NULL");
            $update = $pdo->prepare('UPDATE admin_manual_subscription SET link=?, link_hash=?, provider_id=? WHERE id=?');
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $remote = json_decode((string) $row['user_info'], true);
                $link = self::remoteLink(is_array($remote) ? $remote : []);
                $providerId = self::providerId(is_array($remote) ? $remote : []);
                $update->execute([$link, self::linkHash($link), $providerId, $row['id']]);
            }
            $pdo->exec('UPDATE admin_manual_sale SET subscription_id=id, paid_requested=(paid_at IS NOT NULL) WHERE subscription_id IS NULL');
        });
    }

    public static function available(PDO $pdo): bool
    {
        return Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'subscription_id')
            && Db::rxTableColumnPresent($pdo, 'admin_manual_subscription', 'snapshot')
            && Db::rxTableColumnPresent($pdo, 'admin_manual_sale_price', 'revision');
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[a-f0-9]{16}\z/', $id) === 1;
    }

    public static function find(PDO $pdo, string $id, bool $lock = false, bool $includeDeleted = false): ?array
    {
        $query = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=?'
            . ($includeDeleted ? '' : " AND state<>'deleted'") . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function usesReceipts(array $order): bool
    {
        return isset($order['received_amount']);
    }

    public static function collected(array $order): int
    {
        return (int) ($order['received_amount'] ?? $order['collected'] ?? ($order['paid_at'] === null ? 0 : $order['amount']));
    }

    // Shared expression for unconverted orders and orders using individual receipts.
    public static function collectedSql(PDO $pdo): string
    {
        $legacy = 'CASE WHEN m.paid_at IS NOT NULL THEN m.amount ELSE 0 END';
        return Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount')
            ? "COALESCE(m.received_amount, $legacy)" : "($legacy)";
    }

    public static function subscription(PDO $pdo, string $id): ?array
    {
        $received = self::collectedSql($pdo);
        $hasReceipts = Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount')
            ? 'MAX(m.received_amount IS NOT NULL)' : '0';
        $group = 'x.id, x.panel_code, x.panel_name, x.username, x.source_invoice, x.link, x.link_hash, x.identity_hash, x.provider_id, x.snapshot, x.created_at';
        if (Db::rxTableColumnPresent($pdo, 'admin_manual_subscription', 'person_id')) {
            $group .= ', x.person_id';
        }
        $query = $pdo->prepare("SELECT x.*, COALESCE(SUM(m.amount),0) AS booked,
            $hasReceipts AS has_receipt_orders,
            COALESCE(SUM($received),0) AS collected,
            COALESCE(SUM(CAST(m.amount AS DECIMAL(20,0)) - $received),0) AS debt,
            COUNT(m.id) AS orders FROM admin_manual_subscription x LEFT JOIN admin_manual_sale m
            ON m.subscription_id=x.id AND m.state='delivered' WHERE x.id=? GROUP BY $group");
        $query->execute([$id]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function subscriptions(PDO $pdo, string $term, string $sort, int $page, bool $debtOnly = false): array
    {
        [$where, $parameters] = self::search($term, false);
        $json = "IF(JSON_VALID(x.snapshot),x.snapshot,NULL)";
        $expiry = "CAST(JSON_UNQUOTE(JSON_EXTRACT($json,'$.expire')) AS SIGNED)";
        $limit = "CAST(JSON_UNQUOTE(JSON_EXTRACT($json,'$.data_limit')) AS SIGNED)";
        $used = "CAST(JSON_UNQUOTE(JSON_EXTRACT($json,'$.used_traffic')) AS SIGNED)";
        $expires = "CASE WHEN $expiry>0 THEN $expiry WHEN $expiry=0 THEN 429496729600 END";
        $traffic = "CASE WHEN $limit>0 THEN GREATEST($limit-$used,0) WHEN $limit=0 THEN 9223372036854775807 END";
        $order = match ($sort) {
            'name' => 'x.username ASC, x.id ASC',
            'name_desc' => 'x.username DESC, x.id DESC',
            'debt' => 'debt DESC, latest DESC, x.id DESC',
            'debt_asc' => 'debt ASC, latest DESC, x.id DESC',
            'quota' => 'quota_expires IS NULL, quota_expires ASC, quota_traffic IS NULL, quota_traffic ASC, x.id DESC',
            'quota_desc' => 'quota_expires IS NULL, quota_expires DESC, quota_traffic IS NULL, quota_traffic DESC, x.id DESC',
            default => 'latest DESC, x.id DESC',
        };
        $offset = self::offset($page);
        $having = $debtOnly ? ' HAVING debt > 0' : '';
        $received = self::collectedSql($pdo);
        $stmt = $pdo->prepare("SELECT x.id, x.username, x.panel_name, x.provider_id, x.snapshot, COUNT(m.id) AS orders,
            COALESCE(SUM(CAST(m.amount AS DECIMAL(20,0)) - $received),0) AS debt,
            COALESCE(MAX(m.created_at), x.created_at) AS latest, $expires AS quota_expires, $traffic AS quota_traffic
            FROM admin_manual_subscription x LEFT JOIN admin_manual_sale m ON m.subscription_id=x.id AND m.state='delivered'
            WHERE ($where) AND " . self::visibleSubscription() . " GROUP BY x.id, x.username, x.panel_name, x.provider_id, x.snapshot, x.created_at $having
            ORDER BY $order LIMIT 9 OFFSET $offset");
        $stmt->execute($parameters);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function subscriptionCount(PDO $pdo, string $term): int
    {
        [$where, $parameters] = self::search($term, false);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM admin_manual_subscription x WHERE ($where) AND " . self::visibleSubscription());
        $stmt->execute($parameters);
        return (int) $stmt->fetchColumn();
    }

    private static function visibleSubscription(): string
    {
        return "EXISTS (SELECT 1 FROM admin_manual_sale issued WHERE issued.subscription_id=x.id
            AND (issued.state='delivered' OR (issued.state='deleted' AND issued.delivery_at IS NOT NULL)))";
    }

    public static function listing(PDO $pdo, string $filter, int $page, string $term = '', string $subscription = '', string $sort = 'recent'): array
    {
        [$where, $parameters] = self::search($term, true);
        $where .= " AND m.state<>'deleted'" . match ($filter) {
            'unpaid' => " AND m.state='delivered' AND m.paid_at IS NULL",
            'paid' => " AND m.state='delivered' AND m.paid_at IS NOT NULL",
            'sale' => " AND m.order_kind='sale'",
            'renew' => " AND m.order_kind='renew'",
            'debt' => " AND m.order_kind='debt'",
            'review' => " AND m.state IN ('provisioning','review')",
            default => '',
        };
        if ($subscription !== '') {
            $where .= ' AND m.subscription_id=?';
            $parameters[] = $subscription;
        }
        $statusOrder = "CASE WHEN m.state='delivered' AND m.paid_at IS NULL THEN 0
            WHEN m.state='delivered' THEN 1 WHEN m.state='failed' THEN 3 ELSE 2 END";
        $order = match ($sort) {
            'name' => 'm.username ASC, ',
            'name_desc' => 'm.username DESC, ',
            'amount' => 'm.amount DESC, ',
            'amount_asc' => 'm.amount ASC, ',
            'status' => "$statusOrder ASC, ",
            'status_desc' => "$statusOrder DESC, ",
            default => '',
        };
        $offset = self::offset($page);
        $query = $pdo->prepare("SELECT m.* FROM admin_manual_sale m JOIN admin_manual_subscription x ON x.id=m.subscription_id
            WHERE $where ORDER BY {$order}m.created_at DESC, m.id DESC LIMIT 9 OFFSET $offset");
        $query->execute($parameters);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function remaining(array $subscription, ?int $now = null): array
    {
        $snapshot = json_decode((string) ($subscription['snapshot'] ?? ''), true);
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $now ??= time();
        $expiry = (int) ($snapshot['expire'] ?? 0);
        $limit = (int) ($snapshot['data_limit'] ?? 0);
        $status = $snapshot['status'] ?? '';
        $seconds = $expiry > 0 ? max(0, $expiry - $now) : null;
        $bytes = $limit > 0 && isset($snapshot['used_traffic']) ? max(0, $limit - (int) $snapshot['used_traffic']) : null;
        $days = $seconds === null ? (isset($snapshot['pending_duration']) ? 'آماده‌به‌کار' : (isset($snapshot['expire']) ? '∞' : '—'))
            : ($seconds > 0 && $seconds < 86400 ? '<۱ روز' : intdiv($seconds, 86400) . ' روز');
        $traffic = $bytes === null ? (isset($snapshot['data_limit']) && $limit === 0 ? '∞' : '—')
            : ($bytes > 0 && $bytes < 1024 ** 2 ? '<۱ مگ' : ($bytes >= RX_PF_GIB ? round($bytes / RX_PF_GIB, 1) . ' گیگ' : round($bytes / 1024 ** 2) . ' مگ'));
        $state = match (true) {
            in_array($status, ['expired', 'limited', 'disabled', 'missing', 'end_of_time', 'end_of_volume'], true), $seconds === 0, $bytes === 0 => 'expired',
            $status === 'active' => 'active',
            default => 'unknown',
        };
        return ['days' => $days, 'traffic' => $traffic, 'state' => $state,
            'badge' => match ($state) {'active' => '🟢', 'expired' => '🔴', default => '⚪'},
            'description' => match ($state) {'active' => 'فعال', 'expired' => 'منقضی یا غیرفعال', default => 'وضعیت نامشخص یا آمادهٔ فعال‌سازی'},
            'low_days' => $seconds !== null && $seconds < 5 * 86400,
            'low_traffic' => $bytes !== null && $bytes < RX_PF_GIB,
            'high_debt' => (int) ($subscription['debt'] ?? 0) > 1000000];
    }

    private static function offset(int $page): int
    {
        return max(0, min(9999, $page)) * 8;
    }

    private static function search(string $term, bool $orders): array
    {
        $term = trim($term);
        if ($term === '') {
            return ['1=1', []];
        }
        if (strlen($term) > 4000) {
            return ['1=0', []];
        }
        if (str_contains($term, '://')) {
            return ['x.link_hash=?', [self::linkHash($term)]];
        }
        $term = ltrim(ServiceSearch::asciiDigits($term), '#');
        $like = '%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where = "x.id=? OR x.source_invoice=? OR x.provider_id=? OR x.username LIKE ? ESCAPE '!'";
        return $orders ? ["($where OR m.id=?)", [$term, $term, $term, $like, $term]] : ["($where)", [$term, $term, $term, $like]];
    }

    public static function status(array $order): string
    {
        if ($order['state'] === 'delivered' && $order['paid_at'] === null && self::collected($order) > 0) {
            return 'دریافت جزئی';
        }
        return $order['state'] === 'delivered'
            ? ($order['paid_at'] === null ? 'پرداخت‌نشده' : ((int) $order['amount'] === 0 ? 'رایگان' : 'پرداخت‌شده'))
            : (self::ORDER_STATES[$order['state']] ?? 'نامشخص');
    }

    public static function statusIcon(array $order): string
    {
        return match ($order['state']) {
            'delivered' => $order['paid_at'] !== null ? '✅' : (self::collected($order) > 0 ? '◐' : '❌'),
            'failed' => '⚠️',
            default => '⏳',
        };
    }

    public static function kindIcon(array $order): string
    {
        return match ($order['order_kind']) {'renew' => '🔄', 'debt' => '🧾', default => '🆕'};
    }

    public static function kindLabel(array $order): string
    {
        return match ($order['order_kind']) {'renew' => 'تمدید دستی', 'debt' => 'بدهی قبلی', default => 'فروش دستی'};
    }

    public static function remoteLink(array $data): ?string
    {
        $link = $data['subscription_url'] ?? null;
        if (ServiceDelivery::rxValidSubscriptionUrl($link) && strlen($link) <= 4000) {
            return ServiceDelivery::rxNormalizeSubscriptionUrl($link);
        }
        $config = $data['configs'][0] ?? $data['links'][0] ?? null;
        return is_string($config) && strlen($config) <= 4000 && preg_match('~\A[a-z][a-z0-9+.-]*://\S+\z~iD', $config) === 1 ? $config : null;
    }

    public static function linkHash(?string $link): ?string
    {
        return $link === null ? null : hash('sha256', ServiceDelivery::rxNormalizeSubscriptionUrl(trim($link)));
    }

    public static function providerId(array $data): ?string
    {
        $id = $data['panel_user_id'] ?? $data['uuid'] ?? null;
        return (is_string($id) || is_int($id)) && strlen((string) $id) <= 191 && (string) $id !== '' ? (string) $id : null;
    }

    public static function number(string $input, int $min, int $max): ?int
    {
        $input = ServiceSearch::asciiDigits(trim($input));
        if (preg_match('/\A[0-9]{1,3}(?:[,٬][0-9]{3})+\z/u', $input)) {
            $input = str_replace([',', '٬'], '', $input);
        }
        if (!preg_match('/\A[0-9]{1,12}\z/', $input)) {
            return null;
        }
        $value = (int) $input;
        return $value >= $min && $value <= $max ? $value : null;
    }

    public static function username(string $input): ?string
    {
        $input = strtolower(trim($input));
        return preg_match('/\A[a-z0-9][a-z0-9_-]{1,30}[a-z0-9]\z/', $input) ? $input : null;
    }

    public static function changePayment(PDO $pdo, string $id, string $admin, int $revision, bool $paid, string $reason = ''): array
    {
        $reason = self::reason($reason, !$paid);
        return Store::tx($pdo, static function () use ($pdo, $id, $admin, $revision, $paid, $reason): array {
            self::assertLegacyFinancialOpen($pdo);
            $row = self::editable($pdo, $id, $revision);
            if ((int) $row['amount'] === 0 || $paid === ($row['paid_at'] !== null)) {
                return $row;
            }
            self::writePayment($pdo, $id, $admin, $revision + 1, (int) $row['amount'], time(), $paid,
                $reason !== '' ? $reason : 'ثبت دریافت وجه');
            return self::find($pdo, $id);
        });
    }

    public static function changeAmount(PDO $pdo, string $id, string $admin, int $revision, int $amount, string $reason): array
    {
        $reason = self::reason($reason, true);
        if ($amount < 0 || $amount > self::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ جدید معتبر نیست.');
        }
        return Store::tx($pdo, static function () use ($pdo, $id, $admin, $revision, $amount, $reason): array {
            self::assertLegacyFinancialOpen($pdo);
            $row = self::editable($pdo, $id, $revision);
            $old = (int) $row['amount'];
            if ($amount === $old) {
                return $row;
            }
            $now = time();
            if ($old > 0 && $row['paid_at'] !== null) {
                self::writePayment($pdo, $id, $admin, ++$revision, $old, $now, false, 'ابطال دریافت قبلی برای اصلاح مبلغ');
            }
            $pdo->prepare('INSERT INTO admin_manual_sale_price (sale_id, revision, actor_id, occurred_at, old_amount, new_amount, reason)
                VALUES (?,?,?,?,?,?,?)')->execute([$id, ++$revision, $admin, $now, $old, $amount, $reason]);
            $pdo->prepare('UPDATE admin_manual_sale SET amount=?, paid_at=?, payment_revision=? WHERE id=?')
                ->execute([$amount, $amount === 0 ? $now : null, $revision, $id]);
            return self::find($pdo, $id);
        });
    }

    private static function editable(PDO $pdo, string $id, int $revision): array
    {
        $row = self::find($pdo, $id, true);
        if (!$row || $row['state'] !== 'delivered') {
            throw new InvalidArgumentException('اصلاح مالی پس از تأیید تحویل امکان‌پذیر است.');
        }
        if (self::usesReceipts($row)) {
            throw new InvalidArgumentException('دریافت و ابطال این سفارش از بخش دریافت‌های سفارش در پنل وب انجام می‌شود.');
        }
        if ($revision !== (int) $row['payment_revision']) {
            throw new InvalidArgumentException('سفارش تغییر کرده است. جزئیات را دوباره باز کنید.');
        }
        return $row;
    }

    private static function reason(string $reason, bool $required): string
    {
        $reason = trim($reason);
        if (($required && $reason === '') || mb_strlen($reason) > 250 || str_contains($reason, '://')) {
            throw new InvalidArgumentException('دلیل یا شمارهٔ پیگیری را حداکثر در ۲۵۰ نویسه و بدون لینک وارد کنید.');
        }
        return $reason;
    }

    public static function deleteOrder(PDO $pdo, string $id, int $revision): void
    {
        ManualLedger::assertWritingAllowed($pdo);
        $prelocked = self::prelockedPeopleForTarget($pdo, 'id', $id);
        Store::tx($pdo, static function () use ($pdo, $id, $revision, $prelocked): void {
            if ($prelocked !== []) {
                ManualLedger::lockPeople($pdo, $prelocked);
            }
            self::assertLegacyFinancialOpen($pdo);
            $order = self::find($pdo, $id, true);
            if ($order === null || (int) $order['payment_revision'] !== $revision) {
                throw new InvalidArgumentException('سفارش تغییر کرده است. جزئیات را دوباره باز کنید.');
            }
            if (self::usesReceipts($order)) {
                throw new InvalidArgumentException('سفارش دارای دفتر دریافت جداگانه است و در این مسیر حذف نمی‌شود.');
            }
            if (in_array($order['state'], ['provisioning', 'review'], true)) {
                throw new InvalidArgumentException('ابتدا نتیجهٔ سفارش را از پنل بررسی کنید.');
            }
            self::retireOrders($pdo, 'id', $id, (string) $order['admin_id'], 'حذف سفارش', false, $prelocked);
        });
    }

    public static function ensureRemovable(PDO $pdo, string $id): void
    {
        $check = $pdo->prepare("SELECT 1 FROM admin_manual_sale WHERE subscription_id=? AND state IN ('provisioning','review') LIMIT 1");
        $check->execute([$id]);
        if ($check->fetchColumn() !== false) {
            throw new InvalidArgumentException('ابتدا سفارش‌های نیازمند بررسی این اشتراک را تعیین تکلیف کنید.');
        }
        if (Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount')) {
            $check = $pdo->prepare("SELECT 1 FROM admin_manual_sale WHERE subscription_id=? AND received_amount IS NOT NULL LIMIT 1");
            $check->execute([$id]);
            if ($check->fetchColumn() !== false) {
                throw new InvalidArgumentException('این اشتراک سفارش‌های دارای دفتر دریافت جداگانه دارد.');
            }
        }
    }

    public static function removeSubscription(PDO $pdo, string $id, ?string $legacyInvoice, string $actor = 'system',
        string $reason = 'حذف اشتراک', bool $allowCreditor = false): void
    {
        ManualLedger::assertWritingAllowed($pdo);
        $prelocked = self::prelockedPeopleForTarget($pdo, 'subscription_id', $id, $actor, true);
        Store::tx($pdo, static function () use ($pdo, $id, $legacyInvoice, $actor, $reason, $allowCreditor, $prelocked): void {
            if ($prelocked !== []) {
                ManualLedger::lockPeople($pdo, $prelocked);
            }
            ManualLedger::assertWritingAllowed($pdo);
            self::ensureRemovable($pdo, $id);
            if ($legacyInvoice !== null) {
                $pdo->prepare("UPDATE invoice SET Status='removebyadmin' WHERE id_invoice=? AND bottype=?")
                    ->execute([$legacyInvoice, self::INVOICE_TYPE]);
            }
            self::retireOrders($pdo, 'subscription_id', $id, $actor, $reason, $allowCreditor, $prelocked);
            $pdo->prepare('DELETE FROM admin_manual_subscription WHERE id=?')->execute([$id]);
        });
    }

    /** Resolve the people who could be touched before the first consistent read inside the transaction. */
    private static function prelockedPeopleForTarget(PDO $pdo, string $column, string $id, string $actor = 'system',
        bool $resolveOwner = false): array
    {
        if (!ManualLedger::active($pdo)) {
            return [];
        }
        $select = $pdo->prepare("SELECT * FROM admin_manual_sale WHERE $column=? AND state<>'deleted'");
        $select->execute([$id]);
        $ids = [];
        $owners = [];
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $order) {
            $personId = is_string($order['person_id'] ?? null) ? $order['person_id'] : '';
            if ($personId === '' && $order['subscription_id'] !== null) {
                $subscriptionId = (string) $order['subscription_id'];
                if ($resolveOwner) {
                    if (!array_key_exists($subscriptionId, $owners)) {
                        $owners[$subscriptionId] = ManualPeople::ownerForSubscription($pdo, $subscriptionId, $actor);
                    }
                    $personId = $owners[$subscriptionId];
                } else {
                    $subscription = $pdo->prepare('SELECT person_id FROM admin_manual_subscription WHERE id=?');
                    $subscription->execute([$subscriptionId]);
                    $candidate = $subscription->fetchColumn();
                    if (is_string($candidate) && $candidate !== '') {
                        $personId = $candidate;
                    } else {
                        $placeholder = ManualPeople::byCreateKey($pdo, 'mig:subscription:' . $subscriptionId);
                        $personId = is_array($placeholder) ? (string) $placeholder['id'] : '';
                    }
                }
            }
            if ($personId !== '' && ManualLedger::validId($personId)) {
                $ids[] = $personId;
            }
        }
        return array_values(array_unique($ids));
    }

    private static function retireOrders(PDO $pdo, string $column, string $id, string $actor = 'system',
        string $reason = 'حذف اشتراک', bool $allowCreditor = false, array $prelocked = []): void
    {
        ManualLedger::assertWritingAllowed($pdo);
        if (ManualLedger::active($pdo)) {
            $select = $pdo->prepare("SELECT * FROM admin_manual_sale WHERE $column=? AND state<>'deleted'");
            $select->execute([$id]);
            $orders = $select->fetchAll(PDO::FETCH_ASSOC);
            $personIds = [];
            foreach ($orders as &$order) {
                $personId = is_string($order['person_id'] ?? null) ? $order['person_id'] : '';
                if ($personId === '' && $order['subscription_id'] !== null) {
                    $personId = ManualPeople::ownerForSubscription($pdo, (string) $order['subscription_id'], $actor);
                }
                $order['person_id'] = $personId !== '' ? $personId : null;
                if ($personId !== '') {
                    $personIds[] = $personId;
                }
            }
            unset($order);
            $personIds = array_values(array_unique($personIds));
            $locked = array_values(array_unique(array_filter($prelocked, static fn ($value): bool => is_string($value) && $value !== '')));
            sort($personIds, SORT_STRING);
            sort($locked, SORT_STRING);
            if ($personIds !== $locked) {
                throw new InvalidArgumentException('پروندهٔ سفارش‌ها هم‌زمان تغییر کرده است؛ عملیات متوقف شد و دوباره تلاش کنید.');
            }
            foreach ($orders as $order) {
                if ($order['person_id'] !== null) {
                    ManualLedger::reverseOrderForDeleteInTx($pdo, (string) $order['id'], $actor, $reason, $allowCreditor);
                }
            }
        }
        // Keep the original operation IDs so stale bot callbacks cannot recreate a deleted order.
        // The legacy statistics adapter also uses these IDs to exclude the old manual invoice.
        $pdo->prepare("UPDATE admin_manual_sale SET delivery_at=COALESCE(delivery_at, IF(state='delivered', created_at, NULL)),
            state='deleted' WHERE $column=? AND state<>'deleted'")->execute([$id]);
    }

    public static function writePayment(PDO $pdo, string $id, string $admin, int $revision, int $amount, int $now, bool $paid, string $reason,
        ?int $receivedAmount = null, ?bool $fullyPaid = null): void
    {
        self::assertLegacyFinancialOpen($pdo);
        $pdo->prepare('INSERT INTO admin_manual_sale_payment (sale_id, revision, actor_id, occurred_at, action, amount, reason)
            VALUES (?,?,?,?,?,?,?)')->execute([$id, $revision, $admin, $now, $paid ? 'received' : 'reversed', $paid ? $amount : -$amount, $reason]);
        $paidAt = ($fullyPaid ?? $paid) ? $now : null;
        if ($receivedAmount === null) {
            $pdo->prepare('UPDATE admin_manual_sale SET paid_at=?, payment_revision=? WHERE id=?')->execute([$paidAt, $revision, $id]);
        } else {
            $pdo->prepare('UPDATE admin_manual_sale SET paid_at=?, payment_revision=?, received_amount=? WHERE id=?')
                ->execute([$paidAt, $revision, $receivedAmount, $id]);
        }
    }

    private static function assertLegacyFinancialOpen(PDO $pdo): void
    {
        ManualLedger::assertWritingAllowed($pdo);
        if (ManualLedger::active($pdo)) {
            throw new InvalidArgumentException('پس از مهاجرت به دفتر کل، اصلاح مالی از صفحه‌ها و سرویس دفتر کل انجام می‌شود.');
        }
    }

    public static function history(PDO $pdo, string $id, int $page = 0, bool $withReceipts = false): array
    {
        $offset = self::offset($page);
        $metadata = $withReceipts ? ", r.method, r.reverses_revision, CASE WHEN r.command_key IS NOT NULL AND p.amount>0
            AND NOT EXISTS (SELECT 1 FROM admin_manual_sale_receipt x WHERE x.sale_id=p.sale_id AND x.reverses_revision=p.revision)
            THEN 1 ELSE 0 END AS reversible" : "";
        $join = $withReceipts ? "LEFT JOIN admin_manual_sale_receipt r USING(sale_id,revision)" : "";
        $empty = $withReceipts ? ", NULL, NULL, 0" : "";
        $query = $pdo->prepare("SELECT * FROM (
            SELECT p.revision, p.actor_id, p.occurred_at, p.action, p.amount, p.reason, NULL AS old_amount, NULL AS new_amount $metadata
                FROM admin_manual_sale_payment p $join WHERE p.sale_id=?
            UNION ALL
            SELECT revision, actor_id, occurred_at, 'price', CAST(new_amount AS SIGNED)-CAST(old_amount AS SIGNED), reason, old_amount, new_amount $empty
                FROM admin_manual_sale_price WHERE sale_id=?
            ) events ORDER BY revision DESC LIMIT 9 OFFSET $offset");
        $query->execute([$id, $id]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
