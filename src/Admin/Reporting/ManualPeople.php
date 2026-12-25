<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * People directory, Persian normalization, duplicate-name warnings and ownership transfers.
 * Names are intentionally not unique: selection is always by person_id.
 */
final class ManualPeople
{
    public static function normalize(string $value): string
    {
        $value = trim($value);
        if (!mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        $value = strtr($value, [
            'ي' => 'ی', 'ى' => 'ی', 'ئ' => 'ی', 'ې' => 'ی', 'ۍ' => 'ی',
            'ك' => 'ک', 'ګ' => 'گ', 'ڪ' => 'ک',
            'ة' => 'ه', 'ۀ' => 'ه',
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'آ', 'ٱ' => 'ا',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            "\u{200C}" => ' ', "\u{200D}" => ' ', "\u{200E}" => '', "\u{200F}" => '',
            "\u{0640}" => '', "\u{064B}" => '', "\u{064C}" => '', "\u{064D}" => '',
            "\u{064E}" => '', "\u{064F}" => '', "\u{0650}" => '', "\u{0651}" => '',
            "\u{0652}" => '', "\u{0670}" => '', "\u{0643}" => 'ک',
        ]);
        $value = preg_replace('/[\x{0300}-\x{036F}\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return mb_strtolower(trim($value), 'UTF-8');
    }

    public static function validateName(string $name, int $max = 120): string
    {
        $name = trim($name);
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > $max
            || preg_match('/[\x00-\x1F\x7F]/', $name) || str_contains($name, '://')) {
            throw new InvalidArgumentException('نام را تا ۱۲۰ نویسه و بدون لینک وارد کنید.');
        }
        return $name;
    }

    public static function similar(PDO $pdo, string $name, int $limit = 5): array
    {
        $normalized = self::normalize($name);
        if ($normalized === '') {
            return [];
        }
        $escaped = strtr($normalized, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $statement = $pdo->prepare("SELECT id, display_name, normalized_name FROM admin_manual_person
            WHERE normalized_name=? OR normalized_name LIKE ? ESCAPE '!' OR ? LIKE CONCAT('%', normalized_name, '%')
            ORDER BY (normalized_name=?) DESC, display_name ASC, id ASC LIMIT " . max(1, min(20, $limit)));
        $like = '%' . $escaped . '%';
        $statement->execute([$normalized, $like, $normalized, $normalized]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function create(PDO $pdo, string $name, string $actor, ?string $createKey = null, bool $needsNaming = false, string $note = ''): array
    {
        $name = self::validateName($name);
        $normalized = self::normalize($name);
        if ($normalized === '') {
            throw new InvalidArgumentException('نام پرونده معتبر نیست.');
        }
        $actor = trim($actor);
        if ($actor === '' || mb_strlen($actor) > 32) {
            throw new InvalidArgumentException('ثبت‌کنندهٔ معتبر لازم است.');
        }
        $key = $createKey === null || trim($createKey) === '' ? null : ManualLedger::normalizeIdem($createKey);
        $note = trim($note);
        if ($note !== '') {
            $note = self::validateName($note, 250);
        }
        if ($key !== null) {
            $existing = self::byCreateKey($pdo, $key);
            if ($existing !== null) {
                return $existing;
            }
        }
        $id = bin2hex(random_bytes(8));
        $now = time();
        try {
            $pdo->prepare('INSERT INTO admin_manual_person (id,display_name,normalized_name,note,needs_naming,create_key,created_at)
                VALUES (?,?,?,?,?,?,?)')->execute([$id, $name, $normalized, $note, $needsNaming ? 1 : 0, $key, $now]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '23000' && $key !== null) {
                $existing = self::byCreateKey($pdo, $key);
                if ($existing !== null) {
                    return $existing;
                }
            }
            throw $error;
        }
        return self::find($pdo, $id) ?? throw new InvalidArgumentException('ایجاد پرونده کامل نشد.');
    }

    public static function byCreateKey(PDO $pdo, string $key): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM admin_manual_person WHERE create_key=?');
        $statement->execute([$key]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function find(PDO $pdo, string $id): ?array
    {
        if (!ManualSales::validId($id)) {
            return null;
        }
        $statement = $pdo->prepare('SELECT * FROM admin_manual_person WHERE id=?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function rename(PDO $pdo, string $id, string $name, string $actor): array
    {
        $name = self::validateName($name);
        $normalized = self::normalize($name);
        if ($normalized === '') {
            throw new InvalidArgumentException('نام پرونده معتبر نیست.');
        }
        Store::tx($pdo, static function () use ($pdo, $id, $name, $normalized): void {
            $person = ManualLedger::lockPerson($pdo, $id);
            $pdo->prepare('UPDATE admin_manual_person SET display_name=?, normalized_name=?, needs_naming=0 WHERE id=?')
                ->execute([$name, $normalized, $person['id']]);
        });
        return self::find($pdo, $id) ?? throw new InvalidArgumentException('پرونده پیدا نشد.');
    }

    public static function directory(PDO $pdo, string $term = '', string $filter = 'all', string $sort = 'name',
        int $page = 1, int $perPage = 8): array
    {
        $term = mb_substr(trim($term), 0, 120, 'UTF-8');
        $normalized = self::normalize($term);
        $where = [];
        $params = [];
        if ($term !== '') {
            $escapedRaw = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $escapedNorm = strtr($normalized, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $clauses = ["p.display_name LIKE ? ESCAPE '!'", "p.normalized_name LIKE ? ESCAPE '!'"];
            $params[] = '%' . $escapedRaw . '%';
            $params[] = '%' . $escapedNorm . '%';
            if (ManualSales::validId($term)) {
                $clauses[] = 'p.id=?';
                $params[] = $term;
            }
            $where[] = '(' . implode(' OR ', $clauses) . ')';
        }
        if ($filter === 'debtors') {
            $where[] = 'COALESCE(l.debt,0) > 0';
        } elseif ($filter === 'creditors') {
            $where[] = 'COALESCE(l.debt,0) < 0';
        } elseif ($filter === 'settled') {
            $where[] = 'COALESCE(l.debt,0) = 0';
        }
        $base = "FROM admin_manual_person p
            LEFT JOIN (SELECT person_id, SUM(amount) AS debt FROM admin_manual_ledger GROUP BY person_id) l ON l.person_id=p.id
            LEFT JOIN (SELECT person_id, COUNT(*) AS subscriptions FROM admin_manual_subscription
                WHERE person_id IS NOT NULL GROUP BY person_id) s ON s.person_id=p.id"
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where));
        $order = match ($sort) {
            'name_desc' => 'p.display_name DESC, p.id DESC',
            'debt' => 'COALESCE(l.debt,0) DESC, p.display_name ASC, p.id ASC',
            'debt_asc' => 'COALESCE(l.debt,0) ASC, p.display_name ASC, p.id ASC',
            'subscriptions' => 'COALESCE(s.subscriptions,0) DESC, p.display_name ASC, p.id ASC',
            'subscriptions_asc' => 'COALESCE(s.subscriptions,0) ASC, p.display_name ASC, p.id ASC',
            default => 'p.display_name ASC, p.id ASC',
        };
        $page = max(1, min(9999, $page));
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $count = $pdo->prepare("SELECT COUNT(*) $base");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $statement = $pdo->prepare("SELECT p.id, p.display_name, p.normalized_name, p.note, p.needs_naming, p.created_at,
            CAST(COALESCE(l.debt,0) AS SIGNED) AS debt, CAST(COALESCE(s.subscriptions,0) AS SIGNED) AS subscriptions
            $base ORDER BY $order LIMIT $perPage OFFSET $offset");
        $statement->execute($params);
        $items = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['debt'] = (int) $item['debt'];
            $item['subscriptions'] = (int) $item['subscriptions'];
            $item['creditor'] = $item['debt'] < 0;
        }
        unset($item);
        return ['items' => $items, 'page' => $page, 'more' => $offset + $perPage < $total, 'total' => $total];
    }

    public static function person(PDO $pdo, string $id): ?array
    {
        $person = self::find($pdo, $id);
        if ($person === null) {
            return null;
        }
        $person['debt'] = ManualLedger::balance($pdo, $id);
        $person['creditor'] = $person['debt'] < 0;
        $statement = $pdo->prepare('SELECT COUNT(*) FROM admin_manual_subscription WHERE person_id=?');
        $statement->execute([$id]);
        $person['subscriptions_count'] = (int) $statement->fetchColumn();
        return $person;
    }

    public static function subscriptions(PDO $pdo, string $personId): array
    {
        $statement = $pdo->prepare("SELECT s.id,s.username,s.panel_code,s.panel_name,s.provider_id,s.snapshot,s.created_at
            FROM admin_manual_subscription s WHERE s.person_id=? ORDER BY s.created_at DESC, s.id DESC");
        $statement->execute([$personId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function orders(PDO $pdo, string $personId, int $page = 1, int $size = 8): array
    {
        $page = max(1, min(9999, $page));
        $size = max(1, min(50, $size));
        $offset = ($page - 1) * $size;
        $count = $pdo->prepare('SELECT COUNT(*) FROM admin_manual_sale WHERE person_id=?');
        $count->execute([$personId]);
        $total = (int) $count->fetchColumn();
        $statement = $pdo->prepare("SELECT m.*, s.username AS subscription_username FROM admin_manual_sale m
            LEFT JOIN admin_manual_subscription s ON s.id=m.subscription_id
            WHERE m.person_id=? AND m.state<>'deleted'
            ORDER BY m.created_at DESC, m.id DESC LIMIT $size OFFSET $offset");
        $statement->execute([$personId]);
        $items = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($items as &$item) {
            $item['ledger_status'] = ManualLedger::orderStatus($pdo, $item);
            $item['status_label'] = ManualLedger::orderStatusLabel($item['ledger_status']);
            $item['remaining'] = ManualLedger::orderRemaining($pdo, (string) $item['id']);
            $item['allocated'] = ManualLedger::orderAllocated($pdo, (string) $item['id']);
        }
        unset($item);
        return ['items' => $items, 'page' => $page, 'more' => $offset + $size < $total, 'total' => $total];
    }

    public static function openOrders(PDO $pdo, string $personId): array
    {
        $statement = $pdo->prepare("SELECT * FROM admin_manual_sale WHERE person_id=? AND state='delivered'
            ORDER BY COALESCE(delivery_at, created_at) ASC, id ASC");
        $statement->execute([$personId]);
        $orders = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $order) {
            $remaining = ManualLedger::orderRemaining($pdo, (string) $order['id']);
            if ($remaining > 0) {
                $order['remaining'] = $remaining;
                $orders[] = $order;
            }
        }
        return $orders;
    }

    public static function ownerForSubscription(PDO $pdo, string $subscriptionId, string $actor = 'system'): string
    {
        if (!ManualSales::validId($subscriptionId)) {
            throw new InvalidArgumentException('اشتراک معتبر نیست.');
        }
        $statement = $pdo->prepare('SELECT * FROM admin_manual_subscription WHERE id=?');
        $statement->execute([$subscriptionId]);
        $subscription = $statement->fetch(PDO::FETCH_ASSOC);
        if ($subscription === false) {
            throw new InvalidArgumentException('اشتراک پیدا نشد.');
        }
        if (is_string($subscription['person_id'] ?? null) && $subscription['person_id'] !== '') {
            return $subscription['person_id'];
        }
        $link = null;
        if (Db::rxTableColumnPresent($pdo, 'admin_manual_subscription_person', 'person_id')) {
            try {
                $linkQuery = $pdo->prepare('SELECT person_id FROM admin_manual_subscription_person WHERE subscription_id=?');
                $linkQuery->execute([$subscriptionId]);
                $link = $linkQuery->fetchColumn();
            } catch (\Throwable $error) {
                $link = null;
            }
        }
        if (is_string($link) && $link !== '' && self::find($pdo, $link) !== null) {
            $pdo->prepare('UPDATE admin_manual_subscription SET person_id=? WHERE id=?')->execute([$link, $subscriptionId]);
            return $link;
        }
        $key = 'mig:subscription:' . $subscriptionId;
        $person = self::byCreateKey($pdo, $key);
        if ($person === null) {
            $name = 'مشتری بدون نام #' . substr($subscriptionId, 0, 6);
            $person = self::create($pdo, $name, $actor, $key, true, 'پرچم نیازمند نام‌گذاری');
        }
        $pdo->prepare('UPDATE admin_manual_subscription SET person_id=? WHERE id=?')->execute([$person['id'], $subscriptionId]);
        return $person['id'];
    }

    public static function transferSubscription(PDO $pdo, string $subscriptionId, string $toPersonId, string $actor,
        string $reason, string $idemKey): array
    {
        $reason = ManualLedger::validateReason($reason, true);
        $idem = ManualLedger::normalizeIdem($idemKey);
        if (!ManualSales::validId($subscriptionId)) {
            throw new InvalidArgumentException('اشتراک معتبر نیست.');
        }
        if (!ManualSales::validId($toPersonId) || self::find($pdo, $toPersonId) === null) {
            throw new InvalidArgumentException('پروندهٔ مقصد پیدا نشد.');
        }
        $source = $pdo->prepare('SELECT person_id FROM admin_manual_subscription WHERE id=?');
        $source->execute([$subscriptionId]);
        $subscription = $source->fetch(PDO::FETCH_ASSOC);
        if ($subscription === false) {
            throw new InvalidArgumentException('اشتراک پیدا نشد.');
        }
        $hint = is_string($subscription['person_id']) && $subscription['person_id'] !== '' ? $subscription['person_id'] : null;
        $metaKey = 'transfer:' . substr(hash('sha256', $idem), 0, 32);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $lockedIds = array_values(array_unique(array_filter([$hint, $toPersonId], static fn ($id): bool => is_string($id) && $id !== '')));
            try {
                return ManualLedger::txLockPersons($pdo, $lockedIds, static function () use ($pdo, $subscriptionId, $toPersonId, $actor, $reason, $metaKey, $lockedIds, $hint): array {
                    $existing = $pdo->prepare('SELECT meta_value FROM admin_manual_ledger_meta WHERE meta_key=?');
                    $existing->execute([$metaKey]);
                    $value = $existing->fetchColumn();
                    if ($value !== false) {
                        $meta = json_decode((string) $value, true);
                        return ['changed' => false,
                            'previous_person_id' => is_array($meta) ? ($meta['previous_person_id'] ?? null) : $hint,
                            'person_id' => $toPersonId];
                    }
                    $current = $pdo->prepare('SELECT person_id FROM admin_manual_subscription WHERE id=? FOR UPDATE');
                    $current->execute([$subscriptionId]);
                    $row = $current->fetch(PDO::FETCH_ASSOC);
                    if ($row === false) {
                        throw new InvalidArgumentException('اشتراک پیدا نشد.');
                    }
                    $currentFrom = is_string($row['person_id'] ?? null) && $row['person_id'] !== '' ? $row['person_id'] : null;
                    if ($currentFrom !== null && !in_array($currentFrom, $lockedIds, true)) {
                        throw new RuntimeException('transfer_owner_changed');
                    }
                    if ($currentFrom === $toPersonId) {
                        return ['changed' => false, 'previous_person_id' => $currentFrom, 'person_id' => $toPersonId];
                    }
                    $pdo->prepare('UPDATE admin_manual_subscription SET person_id=? WHERE id=?')->execute([$toPersonId, $subscriptionId]);
                    $pdo->prepare('INSERT INTO admin_manual_ledger_meta (meta_key, meta_value) VALUES (?, ?)')
                        ->execute([$metaKey, json_encode(['subscription_id' => $subscriptionId, 'person_id' => $toPersonId,
                            'previous_person_id' => $currentFrom, 'actor_id' => $actor, 'reason' => $reason, 'at' => time()],
                            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                    return ['changed' => true, 'previous_person_id' => $currentFrom, 'person_id' => $toPersonId];
                });
            } catch (RuntimeException $error) {
                if ($error->getMessage() !== 'transfer_owner_changed' || $attempt === 4) {
                    throw $error;
                }
                $fresh = $pdo->prepare('SELECT person_id FROM admin_manual_subscription WHERE id=?');
                $fresh->execute([$subscriptionId]);
                $latest = $fresh->fetchColumn();
                $hint = is_string($latest) && $latest !== '' ? $latest : $hint;
            }
        }
        throw new RuntimeException('transfer_retry_exhausted');
    }

    public static function ensureNormalized(PDO $pdo): int
    {
        $rows = $pdo->query("SELECT id, display_name FROM admin_manual_person WHERE normalized_name=''")->fetchAll(PDO::FETCH_ASSOC);
        $update = $pdo->prepare('UPDATE admin_manual_person SET normalized_name=? WHERE id=? AND normalized_name=\'\'');
        foreach ($rows as $row) {
            $update->execute([self::normalize((string) $row['display_name']), $row['id']]);
        }
        return count($rows);
    }
}
