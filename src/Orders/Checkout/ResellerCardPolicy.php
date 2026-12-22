<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;

/** Installation-wide ceiling for new manual payments in reseller shops only. */
final class ResellerCardPolicy
{
    public const ROUTE = 'admin/rules';

    public static function schema(): array
    {
        return [
            StorePolicy::schema(),
            "CREATE TABLE IF NOT EXISTS checkout_policy_contact (
                telegram_id BIGINT UNSIGNED PRIMARY KEY, verified_at DATETIME NOT NULL
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS checkout_wallet_only (
                invoice_id BINARY(16) PRIMARY KEY
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS checkout_reseller_card_rule (
                revision BIGINT UNSIGNED PRIMARY KEY, card_mode ENUM('on','off') NOT NULL,
                administrator BIGINT UNSIGNED NOT NULL, request_id BINARY(16) UNIQUE,
                proof BINARY(32), changed_at DATETIME(6) NOT NULL
            ) ENGINE=InnoDB",
            // Revision zero is a permanent lock target even under READ COMMITTED.
            "INSERT IGNORE INTO checkout_reseller_card_rule (revision,card_mode,administrator,changed_at)
                VALUES (0,'on',0,UTC_TIMESTAMP(6))",
            "CREATE TABLE IF NOT EXISTS checkout_reseller_card_review (
                administrator BIGINT UNSIGNED PRIMARY KEY, revision BIGINT UNSIGNED NOT NULL,
                card_mode ENUM('on','off') NOT NULL, proof BINARY(32) NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL
            ) ENGINE=InnoDB",
        ];
    }

    public static function current(PDO $db, bool $write = false): array
    {
        $lock = $write ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
        if (!$db->query('SELECT 1 FROM checkout_reseller_card_rule WHERE revision=0' . $lock)->fetchColumn()) {
            throw new SellerPaymentUnavailable();
        }
        return $db->query('SELECT revision,card_mode,proof FROM checkout_reseller_card_rule
            ORDER BY revision DESC LIMIT 1 LOCK IN SHARE MODE')->fetch(PDO::FETCH_ASSOC);
    }

    private static function administrator(PDO $db, string $actor): bool
    {
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $actor)) return false;
        try {
            $read = $db->prepare("SELECT id_admin,rule FROM admin WHERE id_admin=? LOCK IN SHARE MODE");
            $read->execute([$actor]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            return $row && (string)$row['id_admin'] === $actor && $row['rule'] === 'administrator';
        } catch (PDOException $error) {
            // A standalone shop may not have the main application's admin directory.
            if (in_array($error->getCode(), ['42S02', '42S22'], true)) return false;
            throw $error;
        }
    }

    public static function invalidate(PDO $db, string $actor): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $actor)) return;
        try {
            $db->prepare('DELETE FROM checkout_reseller_card_review WHERE administrator=?')->execute([$actor]);
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
        }
    }

    public static function handle(PDO $db, string $actor, string $channel, array $data, array $channels = []): ?array
    {
        if ($channel !== getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)) return null;
        return Store::tx($db, static function () use ($db, $actor, $channel, $data, $channels): ?array {
            if (!self::administrator($db, $actor)) {
                if ($data['phase'] === 'commit') self::invalidate($db, $actor);
                return null;
            }
            $scope = $data['context']['scope'] ?? 'default';
            $shops = [];
            foreach ($channels as $entry) {
                if (empty($entry['manualCardOnly'])) continue;
                $id = 'shop:'.$entry['sellerId'];
                $shops[$id] = ['id'=>$id,'label'=>$entry['brand']['name'] ?? (string)$entry['sellerId']];
            }
            if (!isset($shops[$scope]) && !in_array($scope,['main','default'],true)) return null;
            $shop = isset($shops[$scope]) ? (int)substr($scope,5) : null;
            $brand = $shops[$scope]['label'] ?? ($scope === 'main'
                ? ($channels[$channel]['brand']['name'] ?? 'اصلی') : 'پیش‌فرض نمایندگان');
            $phase = $data['phase'];
            $current = self::current($db, $phase !== 'read');
            $rules = StorePolicy::central($db,$current);
            $settings = $rules[$scope] ?? array_fill_keys(array_keys(StorePolicy::ROWS),'inherit');
            $model = static function (array $row) use ($db,$scope,$brand,$shops,$shop,$channels,$channel): array {
                $rules = StorePolicy::central($db,$row);
                $settings = $rules[$scope] ?? array_fill_keys(array_keys(StorePolicy::ROWS),'inherit');
                $local = $shop ? StorePolicy::local($db,SellerLocalPolicy::latest($db,$shop)) : [];
                $bank = $scope === 'default' || SellerTransfer::card($db,$shop ?? $channels[$channel]['sellerId']) !== null;
                return StorePolicy::model($scope,$brand,(string)$row['revision'],$settings,$rules,$local,$bank,array_values($shops));
            };
            if ($phase === 'read') return $model($current);
            $revision = (string)$current['revision'];
            $request = str_replace('-', '', $data['reference']);
            $token = $phase === 'review' ? bin2hex(random_bytes(24)) : $data['token'];
            $proof = hash('sha256', json_encode([self::ROUTE,$channel,$actor,$scope,$request,$token], JSON_THROW_ON_ERROR), true);
            $db->exec('DELETE FROM checkout_reseller_card_review WHERE expires_at<=UNIX_TIMESTAMP()');
            if ($phase === 'review') {
                if ($revision !== $data['id']) throw new DomainException();
                [$rules[$scope],$delta] = StorePolicy::change($settings,$data['values'],$scope);
                $mode = $rules['default']['card'];
                StorePolicy::stage($db,$proof,$rules);
                $seen = $db->prepare('SELECT 1 FROM checkout_reseller_card_rule WHERE request_id=UNHEX(?)');
                $seen->execute([$request]);
                if ($seen->fetchColumn()) throw new DomainException();
                $db->prepare('DELETE FROM checkout_reseller_card_review WHERE administrator=?')->execute([$actor]);
                $db->prepare('INSERT INTO checkout_reseller_card_review
                    (administrator,revision,card_mode,proof,expires_at) VALUES (?,?,?,?,UNIX_TIMESTAMP()+300)')
                    ->execute([$actor,$revision,$mode,$proof]);
                return ['route'=>self::ROUTE,'token'=>$token,'summary'=>[
                    ['label'=>'محدوده','value'=>$scope === 'main' ? 'فروشگاه اصلی' : $brand],
                    ...$delta,
                    ['label'=>'واریزهای باز','value'=>$scope === 'default' ? self::pending($db,$channels)
                        : SellerTransfer::pending($db,$shop ?? $channels[$channel]['sellerId'])],
                ]];
            }
            if ($current['proof'] !== null && hash_equals($current['proof'], $proof)) {
                return $model($current) + ['message'=>'این تغییر قبلاً ثبت شده است.'];
            }
            $review = $db->prepare('SELECT card_mode FROM checkout_reseller_card_review
                WHERE administrator=? AND revision=? AND proof=? AND expires_at>UNIX_TIMESTAMP() FOR UPDATE');
            $review->execute([$actor,$revision,$proof]);
            $mode = $review->fetchColumn();
            if (!$mode) throw new DomainException();
            StorePolicy::publish($db,$proof);
            $db->prepare('INSERT INTO checkout_reseller_card_rule
                (revision,card_mode,administrator,request_id,proof,changed_at) VALUES (?,?,?,UNHEX(?),?,UTC_TIMESTAMP(6))')
                ->execute([(int)$revision+1,$mode,$actor,$request,$proof]);
            $db->exec('DELETE FROM checkout_reseller_card_review');
            return $model(self::current($db)) + ['message'=>'تغییرات ثبت شد.'];
        });
    }

    private static function pending(PDO $db, array $channels): int
    {
        $shops = [];
        foreach ($channels as $channel) {
            if (!empty($channel['manualCardOnly'])) $shops[$channel['sellerId']] = true;
        }
        if (!$shops) return 0;
        $slots = implode(',', array_fill(0, count($shops), '?'));
        $query = $db->prepare("SELECT COUNT(*) FROM checkout_card_receipt WHERE state='pending' AND tenant_id IN ($slots)");
        $query->execute(array_keys($shops));
        return (int)$query->fetchColumn();
    }
}
