<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

/** Owners may restrict only delegated settings within the central ceiling. */
final class SellerLocalPolicy
{
    public const ROUTE = 'owner/localPolicy';

    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS checkout_local_policy (
                tenant_id BIGINT UNSIGNED NOT NULL, revision BIGINT UNSIGNED NOT NULL,
                card_mode ENUM('inherit','off') NOT NULL, actor VARBINARY(64) NOT NULL,
                request_id BINARY(16) NOT NULL, proof BINARY(32) NOT NULL,
                changed_at DATETIME(6) NOT NULL,
                PRIMARY KEY (tenant_id,revision), UNIQUE KEY once_per_shop (tenant_id,request_id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS checkout_local_review (
                tenant_id BIGINT UNSIGNED PRIMARY KEY, revision BIGINT UNSIGNED NOT NULL,
                card_mode ENUM('inherit','off') NOT NULL, proof BINARY(32) NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL, KEY expiry (expires_at)
            ) ENGINE=InnoDB",
        ];
    }

    public static function latest(PDO $db, int $shop): array
    {
        $read = $db->prepare('SELECT revision,card_mode,proof FROM checkout_local_policy
            WHERE tenant_id=? ORDER BY revision DESC LIMIT 1 LOCK IN SHARE MODE');
        $read->execute([$shop]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: ['revision'=>0, 'card_mode'=>'inherit'];
    }

    /** Called only after checking for an existing invoice and inside the issuance transaction. */
    public static function permitNewInvoice(PDO $db, int $shop): void
    {
        // Serialize the first policy write too, including under READ COMMITTED.
        self::lockCard($db,$shop);
        if (self::latest($db, $shop)['card_mode'] !== 'inherit') throw new SellerPaymentUnavailable();
    }

    private static function lockCard(PDO $db, int $shop): bool
    {
        $lock = $db->prepare('SELECT 1 FROM checkout_transfer_card WHERE tenant_id=? FOR UPDATE');
        $lock->execute([$shop]);
        return (bool)$lock->fetchColumn();
    }

    /** Authority comes from the source account and its published shop, never a linked Telegram ID. */
    public static function webAuthority(PDO $db, string $name, int $source, array $channels, array $owner): ?array
    {
        $account = $owner['account'];
        $query = $db->prepare('SELECT p.tenant_id,p.channel,d.brand,m.revision,HEX(a.id) AS application,
                s.revision AS account_revision
            FROM storefront_account s JOIN seller_application a ON a.account_id=s.id
            JOIN seller_shop_draft d ON d.application_id=a.id
            JOIN seller_draft_member u ON u.application_id=a.id AND u.account_id=a.account_id
            JOIN seller_publication p ON p.application_id=a.id
            JOIN seller_membership m ON m.application_id=a.id AND m.tenant_id=p.tenant_id
            WHERE s.id=UNHEX(?) AND a.source_id=? AND u.revoked_at IS NULL AND m.suspended=0
                AND (m.expires_at IS NULL OR m.expires_at>?) FOR UPDATE');
        $query->execute([$account['id'],$source,time()]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['account_revision'] !== $account['revision'] || !StorefrontAccounts::current($db,$account)) return null;
        $slot = $channels[$row['channel']] ?? [];
        $shop = (int)$row['tenant_id'];
        if (($slot['publicationSource'] ?? null) !== $name || ($slot['sellerId'] ?? null) !== $shop
            || empty($slot['manualCardOnly']) || $shop === $source) return null;
        return [$shop, 'web/'.$account['id'], [$owner['view'],$row['application'],$row['revision'],$row['channel']], $row['brand']];
    }

    /** Null denotes missing authority. Stale or invalid mutations raise a conflict. */
    public static function handle(PDO $db, string $name, array $channels, ?array $owner, ?int $telegram, array $data): ?array
    {
        // Two first revisions may lock the same empty index gap. Only replay this database-only unit.
        for ($attempt = 1; ; ++$attempt) {
            try {
                return self::run($db,$name,$channels,$owner,$telegram,$data);
            } catch (\PDOException $error) {
                if ($attempt >= 3 || $db->inTransaction()
                    || !in_array($error->errorInfo[1] ?? null,[1213,1020],true)) throw $error;
                usleep(random_int(1000,10000));
            }
        }
    }

    private static function run(PDO $db, string $name, array $channels, ?array $owner, ?int $telegram, array $data): ?array
    {
        return Store::tx($db, static function () use ($db,$name,$channels,$owner,$telegram,$data): ?array {
            $channel = $channels[$name];
            if ($telegram !== null) {
                try {
                    $scope = TransferDestination::ownerScope($db,$name,$channel,$telegram);
                } catch (DomainException) {
                    return null;
                }
                $shop = $channel['sellerId'];
                $actor = 'tg/'.$telegram;
                $binding = [bin2hex($scope),SellerMembership::tenant($db,$shop,true)['revision'] ?? 0];
                $brand = \Faoxima\Telegram\Runtime\AgentShop::brand($db,$channel,$channel['brand'])['name'];
            } else {
                if (!$owner) return null;
                $authority = self::webAuthority($db,$name,$channel['sellerId'],$channels,$owner);
                if (!$authority) return null;
                [$shop,$actor,$binding,$brand] = $authority;
            }
            // Serialize policy writers on a stable shop record even before revision one.
            if (!self::lockCard($db,$shop) || ($telegram !== null && !SellerTransfer::holder($db,$shop))) return null;

            $current = self::latest($db,$shop);
            $revision = (string)$current['revision'];
            $central = ResellerCardPolicy::current($db);
            $rules = StorePolicy::central($db,$central);
            $scope = 'shop:'.$shop;
            $version = $revision.'.'.$central['revision'];
            $render = static function (array $row) use ($db,$brand,$rules,$telegram,$scope,$central): array {
                $local = StorePolicy::local($db,$row);
                return StorePolicy::model('local',$brand,$row['revision'].'.'.$central['revision'],
                    $local,$rules,$local,true,[],$telegram !== null,$scope);
            };
            $model = $render($current);
            if ($data['phase'] === 'read') return $model;
            $request = str_replace('-','',$data['reference']);
            $token = $data['phase'] === 'review' ? bin2hex(random_bytes(24)) : $data['token'];
            $proof = hash('sha256',json_encode([$shop,$actor,$binding,$request,$token], JSON_THROW_ON_ERROR),true);
            $pendingProof = hash('sha256', $proof . $central['revision'], true);
            if ($data['phase'] === 'review') {
                if ($version !== $data['id']) throw new DomainException();
                [$local,$delta] = StorePolicy::change(StorePolicy::local($db,$current),$data['values'],
                    'local',StorePolicy::ceiling($rules,$scope));
                $mode = $local['card'];
                StorePolicy::stage($db,$proof,$local);
                $seen = $db->prepare('SELECT 1 FROM checkout_local_policy WHERE tenant_id=? AND request_id=UNHEX(?)');
                $seen->execute([$shop,$request]);
                if ($seen->fetchColumn()) throw new DomainException();
                $db->prepare('INSERT INTO checkout_local_review (tenant_id,revision,card_mode,proof,expires_at)
                    VALUES (?,?,?,?,UNIX_TIMESTAMP()+300) ON DUPLICATE KEY UPDATE revision=VALUES(revision),
                    card_mode=VALUES(card_mode),proof=VALUES(proof),expires_at=VALUES(expires_at)')
                    ->execute([$shop,$revision,$mode,$pendingProof]);
                return ['route'=>self::ROUTE,'token'=>$token,'summary'=>[
                    ['label'=>'محدوده','value'=>$brand.' · اختیار محلی'],
                    ...$delta,
                    ['label'=>'واریزهای باز','value'=>SellerTransfer::pending($db,$shop)],
                ]];
            }

            if (isset($current['proof']) && hash_equals($current['proof'],$proof)) {
                return $model + ['message'=>'این تغییر قبلاً ثبت شده است.'];
            }
            $review = $db->prepare('SELECT card_mode FROM checkout_local_review
                WHERE tenant_id=? AND revision=? AND proof=? AND expires_at>? FOR UPDATE');
            $review->execute([$shop,$revision,$pendingProof,time()]);
            $mode = $review->fetchColumn();
            if (!$mode) throw new DomainException();
            StorePolicy::publish($db,$proof);
            $db->prepare('INSERT INTO checkout_local_policy
                (tenant_id,revision,card_mode,actor,request_id,proof,changed_at)
                VALUES (?,?,?,?,UNHEX(?),?,UTC_TIMESTAMP(6))')
                ->execute([$shop,(int)$revision+1,$mode,$actor,$request,$proof]);
            $db->prepare('DELETE FROM checkout_local_review WHERE tenant_id=?')->execute([$shop]);
            return $render(self::latest($db,$shop)) + ['message'=>'تغییرات ثبت شد.'];
        });
    }
}
