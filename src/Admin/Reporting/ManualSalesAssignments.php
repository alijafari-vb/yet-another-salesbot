<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

final class ManualSalesAssignments
{
    public static function createPerson(PDO $pdo, string $name, string $actor, string $eventId): string
    {
        $name = trim($name);
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException('نام پرونده را تا ۱۲۰ نویسه وارد کنید.');
        }

        return Store::tx($pdo, static function () use ($pdo, $name, $actor, $eventId): string {
            self::assertLegacyAssignmentOpen($pdo);
            $id = bin2hex(random_bytes(8));
            $now = time();
            $pdo->prepare('INSERT INTO admin_manual_person (id,display_name,created_at) VALUES (?,?,?)')->execute([$id, $name, $now]);
            self::event($pdo, $eventId, 'created', $actor, null, null, null, $id, '', $now);
            return $id;
        });
    }

    public static function preview(PDO $pdo, string $kind, string $id, string $person, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > 250
            || str_contains($reason, '://') || preg_match('/[\x00-\x1F\x7F]/', $reason)) {
            throw new InvalidArgumentException('علت انتساب را تا ۲۵۰ نویسه و بدون لینک وارد کنید.');
        }
        $target = self::target($pdo, $kind, $id);
        $customer = self::customer($pdo, $person);
        if ($target['person_id'] === $person) {
            throw new InvalidArgumentException('همین پرونده اکنون به مورد انتخاب‌شده متصل است.');
        }
        if ($kind === 'debtor' && $target['person_id'] !== null) {
            throw new InvalidArgumentException('این سفارش قبلاً بدهکار ثبت‌شده دارد.');
        }

        return ['target' => $target, 'customer' => $customer, 'reason' => $reason];
    }

    public static function target(PDO $pdo, string $kind, string $id, bool $lock = false): array
    {
        if (!ManualSales::validId($id) || !in_array($kind, ['owner', 'debtor'], true)) {
            throw new InvalidArgumentException('شناسهٔ سفارش یا اشتراک معتبر نیست.');
        }

        $query = $kind === 'owner'
            ? 'SELECT s.id AS subscription_id,s.username,s.panel_name,NULL AS order_id,NULL AS amount,
                NULL AS paid_at,NULL AS payment_revision,b.person_id,b.linked_at,b.actor_id,p.display_name AS previous_name
                FROM admin_manual_subscription s LEFT JOIN admin_manual_subscription_person b ON b.subscription_id=s.id
                LEFT JOIN admin_manual_person p ON p.id=b.person_id WHERE s.id=?'
            : "SELECT s.id AS subscription_id,s.username,s.panel_name,m.id AS order_id,CAST(m.amount AS CHAR) AS amount,
                m.paid_at,m.payment_revision,b.person_id,b.linked_at,b.actor_id,p.display_name AS previous_name
                FROM admin_manual_sale m JOIN admin_manual_subscription s ON s.id=m.subscription_id
                LEFT JOIN admin_manual_order_debtor b ON b.order_id=m.id
                LEFT JOIN admin_manual_person p ON p.id=b.person_id
                WHERE m.id=? AND m.state='delivered'";
        $statement = $pdo->prepare($query . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new InvalidArgumentException('اشتراک یا سفارش تحویل‌شده پیدا نشد.');
        }
        $row['kind'] = $kind;
        return $row;
    }

    private static function customer(PDO $pdo, string $person, bool $lock = false): array
    {
        if (!ManualSales::validId($person)) {
            throw new InvalidArgumentException('پروندهٔ معتبر را از نتایج انتخاب کنید.');
        }
        $statement = $pdo->prepare('SELECT id,display_name FROM admin_manual_person WHERE id=?' . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$person]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: throw new InvalidArgumentException('پرونده پیدا نشد.');
    }

    public static function confirm(PDO $pdo, array $preview, string $actor, string $eventId): void
    {
        Store::tx($pdo, static function () use ($pdo, $preview, $actor, $eventId): void {
            self::assertLegacyAssignmentOpen($pdo);
            $reviewed = $preview['target'];
            $kind = $reviewed['kind'];
            $order = $reviewed['order_id'];
            $sub = $reviewed['subscription_id'];
            $current = self::target($pdo, $kind, $order ?? $sub, true);
            $person = $preview['customer']['id'];

            if ($current !== $reviewed || self::customer($pdo, $person, true) !== $preview['customer']
                || $current['person_id'] === $person || ($kind === 'debtor' && $current['person_id'] !== null)) {
                throw new InvalidArgumentException('مورد انتخاب‌شده تغییر کرده است. پیش‌نمایش تازه بگیرید.');
            }

            $now = time();
            if ($kind === 'debtor') {
                $pdo->prepare('INSERT INTO admin_manual_order_debtor (order_id,subscription_id,person_id,actor_id,linked_at)
                    VALUES (?,?,?,?,?)')->execute([$order, $sub, $person, $actor, $now]);
            } elseif ($current['person_id'] === null) {
                $pdo->prepare('INSERT INTO admin_manual_subscription_person (subscription_id,person_id,actor_id,linked_at)
                    VALUES (?,?,?,?)')->execute([$sub, $person, $actor, $now]);
            } else {
                $pdo->prepare('UPDATE admin_manual_subscription_person SET person_id=?,actor_id=?,linked_at=? WHERE subscription_id=?')
                    ->execute([$person, $actor, max($now, (int) $current['linked_at'] + 1), $sub]);
            }
            self::event($pdo, $eventId, $kind, $actor, $sub, $order, $current['person_id'], $person, $preview['reason'], $now);
        });
    }

    public static function history(PDO $pdo, string $person): array
    {
        $statement = $pdo->prepare('SELECT operation, actor_id, reason, occurred_at,
            subscription_id, order_id, previous_person_id, person_id FROM admin_manual_person_event
            WHERE person_id=? ORDER BY occurred_at DESC, id DESC LIMIT 6');
        $statement->execute([$person]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function assertLegacyAssignmentOpen(PDO $pdo): void
    {
        ManualLedger::assertWritingAllowed($pdo);
        if (ManualLedger::active($pdo)) {
            throw new InvalidArgumentException('پس از مهاجرت به دفتر کل، انتساب قدیمی غیرفعال است؛ از پروندهٔ مشتری دفتر کل استفاده کنید.');
        }
    }

    private static function event(PDO $pdo, string $id, string $operation, string $actor, ?string $sub, ?string $order,
        ?string $previous, string $person, string $reason, int $now): void
    {
        $pdo->prepare('INSERT INTO admin_manual_person_event (id,operation,actor_id,subscription_id,order_id,previous_person_id,person_id,reason,occurred_at)
            VALUES (?,?,?,?,?,?,?,?,?)')->execute([$id, $operation, $actor, $sub, $order, $previous, $person, $reason, $now]);
    }
}
