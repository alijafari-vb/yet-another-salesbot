<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

/**
 * Shared thin orchestration for web and bot manual sale flows on top of the ledger.
 */
final class ManualSaleService
{
    public static function orderIdFor(string $scope, string $commandKey): string
    {
        $key = ManualLedger::normalizeIdem($commandKey);
        return substr(hash('sha256', $scope . ':' . $key), 0, 16);
    }

    public static function existingSubscription(PDO $pdo, string $panelCode, string $username): ?array
    {
        $statement = $pdo->prepare("SELECT s.id, s.username, s.panel_code, s.panel_name, s.person_id,
            p.display_name AS person_name
            FROM admin_manual_subscription s
            LEFT JOIN admin_manual_person p ON p.id=s.person_id
            WHERE s.panel_code=? AND s.username=? AND EXISTS (SELECT 1 FROM admin_manual_sale m
                WHERE m.subscription_id=s.id AND m.state NOT IN ('failed','deleted'))
            LIMIT 1");
        $statement->execute([$panelCode, $username]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function sale(PDO $pdo, object $provider, string $actor, array $input): array
    {
        $personId = trim((string) ($input['person_id'] ?? ''));
        if (!ManualSales::validId($personId) || ManualPeople::find($pdo, $personId) === null) {
            throw new InvalidArgumentException('پروندهٔ مشتری را انتخاب کنید.');
        }
        $panel = trim((string) ($input['panel'] ?? ''));
        $username = ManualSales::username((string) ($input['username'] ?? ''));
        $volume = (int) ($input['volume'] ?? 0);
        $days = (int) ($input['days'] ?? 0);
        $price = (int) ($input['price'] ?? -1);
        if ($panel === '' || $username === null) {
            throw new InvalidArgumentException('نام اشتراک انگلیسی ۳ تا ۳۲ نویسه‌ای و موقعیت معتبر لازم است.');
        }
        if ($volume < 1 || $volume > 100000 || $days < 1 || $days > 3650 || $price < 0 || $price > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('حجم، مدت یا مبلغ معتبر نیست.');
        }
        $commandKey = ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''));
        $id = self::orderIdFor('sale', $commandKey);
        $existing = ManualSales::find($pdo, $id, includeDeleted: true);
        if ($existing !== null) {
            if ($existing['state'] === 'deleted') {
                throw new InvalidArgumentException('این سفارش قبلاً حذف شده است.');
            }
            return $existing;
        }
        $duplicate = self::existingSubscription($pdo, $panel, $username);
        if ($duplicate !== null) {
            throw new InvalidArgumentException('این نام اشتراک قبلاً ثبت شده است. می‌توانید همین اشتراک را تمدید کنید.');
        }
        $draft = ['id' => $id, 'person_id' => $personId, 'username' => $username, 'panel' => $panel,
            'volume' => $volume, 'days' => $days, 'price' => $price, 'paid' => false, 'command_key' => $commandKey];
        return ManualSaleProvisioning::submit($pdo, $provider, $actor, $draft);
    }

    public static function renew(PDO $pdo, object $provider, string $actor, array $input): array
    {
        $subscriptionId = trim((string) ($input['subscription_id'] ?? ''));
        if (!ManualSales::validId($subscriptionId)) {
            throw new InvalidArgumentException('اشتراک را انتخاب کنید.');
        }
        $subscription = ManualSales::subscription($pdo, $subscriptionId);
        if ($subscription === null) {
            throw new InvalidArgumentException('اشتراک پیدا نشد.');
        }
        $volume = (int) ($input['volume'] ?? 0);
        $days = (int) ($input['days'] ?? 0);
        $price = (int) ($input['price'] ?? -1);
        if ($volume < 1 || $volume > 100000 || $days < 1 || $days > 3650 || $price < 0 || $price > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('حجم، مدت یا مبلغ معتبر نیست.');
        }
        $personId = ManualPeople::ownerForSubscription($pdo, $subscriptionId, $actor);
        $commandKey = ManualLedger::normalizeIdem((string) ($input['command_key'] ?? ''));
        $id = self::orderIdFor('renew', $commandKey);
        $existing = ManualSales::find($pdo, $id, includeDeleted: true);
        if ($existing !== null) {
            if ($existing['state'] === 'deleted') {
                throw new InvalidArgumentException('این سفارش قبلاً حذف شده است.');
            }
            return $existing;
        }
        $draft = ['id' => $id, 'target' => $subscriptionId, 'person_id' => $personId,
            'username' => $subscription['username'], 'volume' => $volume, 'days' => $days,
            'price' => $price, 'paid' => false, 'command_key' => $commandKey];
        return ManualSaleProvisioning::submit($pdo, $provider, $actor, $draft);
    }

    public static function recordPayment(PDO $pdo, string $actor, string $personId, int $amount, string $commandKey,
        ?string $explicitOrderId = null, string $reason = '', ?string $method = null): array
    {
        $idem = 'pay:' . ManualLedger::normalizeIdem($commandKey);
        return ManualLedger::payment($pdo, $personId, $amount, $actor, $idem, $explicitOrderId, $reason, $method);
    }

    public static function reversePayment(PDO $pdo, string $actor, string $paymentId, string $commandKey, string $reason): array
    {
        $idem = 'rev:' . ManualLedger::normalizeIdem($commandKey);
        return ManualLedger::paymentReversal($pdo, $paymentId, $actor, $idem, $reason);
    }

    public static function adjust(PDO $pdo, string $actor, string $personId, string $kind, int $amount,
        string $reason, string $commandKey, bool $allowCreditor = false, ?string $orderId = null): array
    {
        $idem = 'adj:' . ManualLedger::normalizeIdem($commandKey);
        return ManualLedger::adjust($pdo, $personId, $kind, $amount, $reason, $actor, $idem, $orderId, null, $allowCreditor);
    }

    public static function changePrice(PDO $pdo, string $actor, string $orderId, int $newAmount, string $reason,
        string $commandKey, bool $allowCreditor = false): array
    {
        $idem = 'price:' . ManualLedger::normalizeIdem($commandKey);
        return ManualLedger::adjustOrderPrice($pdo, $orderId, $newAmount, $reason, $actor, $idem, $allowCreditor);
    }

    public static function deleteOrder(PDO $pdo, string $orderId, string $actor, string $commandKey,
        string $reason = 'حذف سفارش', bool $allowCreditor = false): array
    {
        if (!ManualSales::validId($orderId)) {
            throw new InvalidArgumentException('سفارش معتبر نیست.');
        }
        ManualLedger::normalizeIdem($commandKey);
        $order = ManualSales::find($pdo, $orderId, includeDeleted: true);
        if ($order === null) {
            throw new InvalidArgumentException('سفارش پیدا نشد.');
        }
        if ($order['state'] === 'deleted') {
            return ['order' => $order, 'reversed' => []];
        }
        if (in_array($order['state'], ['provisioning', 'review'], true)) {
            throw new InvalidArgumentException('ابتدا نتیجهٔ سفارش را از پنل بررسی کنید.');
        }
        $personId = (string) ($order['person_id'] ?? '');
        if ($personId === '' && $order['subscription_id'] !== null) {
            $personId = ManualPeople::ownerForSubscription($pdo, (string) $order['subscription_id'], $actor);
        }
        if ($personId === '' || !ManualSales::validId($personId)) {
            throw new InvalidArgumentException('پروندهٔ سفارش مشخص نیست.');
        }
        return ManualLedger::txLockPersons($pdo, [$personId], static function () use ($pdo, $orderId, $actor, $reason, $order, $allowCreditor): array {
            $statement = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=? FOR UPDATE');
            $statement->execute([$orderId]);
            $current = $statement->fetch(PDO::FETCH_ASSOC);
            if ($current === false) {
                throw new InvalidArgumentException('سفارش پیدا نشد.');
            }
            if ($current['state'] === 'deleted') {
                return ['order' => $current, 'reversed' => []];
            }
            if (in_array($current['state'], ['provisioning', 'review'], true)) {
                throw new InvalidArgumentException('ابتدا نتیجهٔ سفارش را از پنل بررسی کنید.');
            }
            $reversed = ManualLedger::reverseOrderForDeleteInTx($pdo, $orderId, $actor, $reason, $allowCreditor);
            $pdo->prepare("UPDATE admin_manual_sale SET delivery_at=COALESCE(delivery_at, IF(state='delivered', created_at, NULL)),
                state='deleted' WHERE id=?")->execute([$orderId]);
            $statement->execute([$orderId]);
            return ['order' => $statement->fetch(PDO::FETCH_ASSOC), 'reversed' => $reversed];
        });
    }

    public static function searchSubscriptions(PDO $pdo, string $term, int $page = 1, int $perPage = 8): array
    {
        $term = mb_substr(trim($term), 0, 120, 'UTF-8');
        $where = '';
        $params = [];
        if ($term !== '') {
            $escaped = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $normalized = strtr(ManualPeople::normalize($term), ['!' => '!!', '%' => '!%', '_' => '!_']);
            $clauses = ["s.username LIKE ? ESCAPE '!'", "p.display_name LIKE ? ESCAPE '!'", "p.normalized_name LIKE ? ESCAPE '!'"];
            $params = ['%' . $escaped . '%', '%' . $escaped . '%', '%' . $normalized . '%'];
            if (ManualSales::validId($term)) {
                $clauses[] = 's.id=?';
                $params[] = $term;
            }
            $where = 'WHERE (' . implode(' OR ', $clauses) . ')';
        }
        $page = max(1, min(9999, $page));
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;
        $count = $pdo->prepare("SELECT COUNT(*) FROM admin_manual_subscription s
            LEFT JOIN admin_manual_person p ON p.id=s.person_id $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $statement = $pdo->prepare("SELECT s.id, s.username, s.panel_code, s.panel_name, s.person_id,
            p.display_name AS person_name, CAST(COALESCE(l.debt,0) AS SIGNED) AS person_debt
            FROM admin_manual_subscription s
            LEFT JOIN admin_manual_person p ON p.id=s.person_id
            LEFT JOIN (SELECT person_id, SUM(amount) AS debt FROM admin_manual_ledger GROUP BY person_id) l ON l.person_id=s.person_id
            $where ORDER BY s.created_at DESC, s.id DESC LIMIT $perPage OFFSET $offset");
        $statement->execute($params);
        return ['items' => $statement->fetchAll(PDO::FETCH_ASSOC), 'page' => $page,
            'more' => $offset + $perPage < $total, 'total' => $total];
    }

    public static function deleteSubscription(PDO $pdo, string $subscriptionId, ?object $provider, string $actor,
        string $reason = 'حذف اشتراک', bool $allowCreditor = false): void
    {
        ManualSaleProvisioning::deleteSubscription($pdo, $subscriptionId, $provider, $actor, $reason, $allowCreditor);
    }
}
