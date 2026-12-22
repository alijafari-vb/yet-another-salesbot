<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use LogicException;
use PDO;
use PDOException;

/** Funding is authorized by the storefront and posted only by the central bank verifier. */
final class BankFunding
{
    public const WALLET = 'web/charge';
    public const AGENCY = 'owner/agencyFund';

    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS checkout_bank_funding (
                id BINARY(16) PRIMARY KEY,
                tenant_id BIGINT UNSIGNED NOT NULL,
                purpose ENUM('wallet','agency') NOT NULL,
                beneficiary VARBINARY(128) NOT NULL,
                requester VARBINARY(128) NOT NULL,
                request_id BINARY(16) NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL,
                destination_id VARBINARY(64) NOT NULL,
                card VARBINARY(16) NOT NULL,
                holder VARCHAR(80) CHARACTER SET utf8mb4 NOT NULL,
                state ENUM('review','pending','paid') NOT NULL,
                expires_at BIGINT UNSIGNED NOT NULL,
                receipt VARBINARY(128) NULL,
                UNIQUE KEY funding_request (tenant_id,purpose,beneficiary,request_id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS checkout_bank_funding_scope (
                tenant_id BIGINT UNSIGNED NOT NULL,
                purpose ENUM('wallet','agency') NOT NULL,
                beneficiary VARBINARY(128) NOT NULL,
                funding_id BINARY(16) NULL,
                PRIMARY KEY (tenant_id,purpose,beneficiary)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS checkout_bank_receipt_claim (
                tenant_id BIGINT UNSIGNED NOT NULL,
                payment_id VARBINARY(128) NOT NULL,
                purpose ENUM('invoice','funding') NOT NULL,
                object_id BINARY(16) NOT NULL,
                PRIMARY KEY (tenant_id,payment_id)
            ) ENGINE=InnoDB",
        ];
    }

    /** The destination is opt-in and belongs to the configured collection account. */
    public static function destination(string $channel, array $config): ?array
    {
        if (empty($config['paymentSigningKey']) || !empty($config['manualCardOnly'])) {
            return null;
        }
        $dest = json_decode(getenv('FAOXIMA_BANK_FUNDING', true) ?: '{}', true);
        if (!is_array($dest) || ($dest['channel'] ?? null) !== $channel
            || !is_string($dest['destinationId'] ?? null) || !preg_match('/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $dest['destinationId'])
            || !is_string($dest['card'] ?? null) || !is_string($dest['holder'] ?? null)
            || !is_int($dest['maxToman'] ?? null) || $dest['maxToman'] < 1 || $dest['maxToman'] > 1_000_000_000) {
            return null;
        }
        try {
            $dest['holder'] = SellerTransfer::validate($dest['card'], $dest['holder']);
            return $dest;
        } catch (DomainException) {
            return null;
        }
    }

    public static function receiptValid(string $receipt): bool
    {
        // Keep internal wallet, receipt-chat and Forapp references in their existing namespaces.
        return preg_match('/\Abank:[a-z0-9][a-z0-9._-]{0,108}\z/', $receipt) === 1;
    }

    /** Shared with the signed invoice verifier so one receipt can fund at most one object. */
    public static function claim(PDO $db, int $tenant, string $receipt, string $purpose, string $id): bool
    {
        if (!$db->inTransaction()) {
            throw new LogicException('A bank receipt claim requires a transaction');
        }
        $db->prepare('INSERT INTO checkout_bank_receipt_claim VALUES (?,?,?,UNHEX(?))
            ON DUPLICATE KEY UPDATE payment_id=payment_id')->execute([$tenant, $receipt, $purpose, $id]);
        $read = $db->prepare('SELECT purpose, LOWER(HEX(object_id)) AS object_id FROM checkout_bank_receipt_claim
            WHERE tenant_id=? AND payment_id=? FOR UPDATE');
        $read->execute([$tenant, $receipt]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        return $row['purpose'] === $purpose && $row['object_id'] === $id;
    }

    private static function find(PDO $db, string $predicate, array $params): ?array
    {
        $read = $db->prepare("SELECT *,LOWER(HEX(id)) AS public_id FROM checkout_bank_funding WHERE $predicate FOR UPDATE");
        $read->execute($params);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Caller authorizes the beneficiary inside the transaction before invoking this method. */
    public static function workspace(PDO $db, int $tenant, string $purpose, string $beneficiary, string $requester,
        array $destination, array $input, int $balance, int $maximum, int $now): array
    {
        if (!$db->inTransaction()) {
            throw new LogicException('A funding workspace requires a transaction');
        }
        $scope = [$tenant,$purpose,$beneficiary];
        $db->prepare('INSERT INTO checkout_bank_funding_scope VALUES (?,?,?,NULL) ON DUPLICATE KEY UPDATE tenant_id=tenant_id')
            ->execute($scope);
        $lock = $db->prepare('SELECT LOWER(HEX(funding_id)) FROM checkout_bank_funding_scope
            WHERE tenant_id=? AND purpose=? AND beneficiary=? FOR UPDATE');
        $lock->execute($scope);
        $activeId = $lock->fetchColumn();
        $row = $activeId ? self::find($db, 'id=UNHEX(?)', [$activeId]) : null;
        $maximum = min($maximum, $destination['maxToman']);
        $route = $purpose === 'wallet' ? self::WALLET : self::AGENCY;

        $held = self::find($db, "tenant_id=? AND purpose=? AND beneficiary=? AND state='pending' AND receipt IS NOT NULL
            ORDER BY expires_at,id LIMIT 1", $scope);
        if ($held) {
            if ($input['phase'] === 'read' || ($input['phase'] === 'commit'
                && $held['public_id'] === $input['token'] && bin2hex($held['request_id']) === $input['reference']
                && $held['requester'] === $requester)) {
                return self::model($route,$held,$destination,$balance,$maximum,$now);
            }
            throw new DomainException('A late receipt is awaiting review');
        }

        if ($input['phase'] === 'review') {
            $amount = $input['amount'];
            $reference = $input['reference'];
            if ($amount > $maximum || ($row && $row['state'] === 'pending' && (int) $row['expires_at'] > $now)) {
                throw new DomainException('Funding amount unavailable or an active request already exists');
            }
            $prior = self::find($db, 'tenant_id=? AND purpose=? AND beneficiary=? AND request_id=UNHEX(?)',
                [...$scope,$reference]);
            if ($prior) {
                if ($prior['public_id'] !== $activeId || $prior['state'] !== 'review'
                    || $prior['requester'] !== $requester || (int) $prior['amount_toman'] !== $amount
                    || (int) $prior['expires_at'] <= $now || !self::sameDestination($prior,$destination)) {
                    throw new DomainException('Funding review changed or expired');
                }
                $id = $prior['public_id'];
            } else {
                $id = bin2hex(random_bytes(16));
                $db->prepare("INSERT INTO checkout_bank_funding
                    (id,tenant_id,purpose,beneficiary,requester,request_id,amount_toman,destination_id,card,holder,state,expires_at)
                    VALUES (UNHEX(?),?,?,?,?,UNHEX(?),?,?,?,?,'review',?)")->execute([
                        $id,...$scope,$requester,$reference,$amount,$destination['destinationId'],$destination['card'],
                        $destination['holder'],$now+300,
                    ]);
                $db->prepare('UPDATE checkout_bank_funding_scope SET funding_id=UNHEX(?) WHERE tenant_id=? AND purpose=? AND beneficiary=?')
                    ->execute([$id,...$scope]);
            }
            return ['route'=>$route,'token'=>$id,'summary'=>[
                ['label'=>'مقصد','value'=>$destination['holder'].' · کارت منتهی به '.substr($destination['card'],-4)],
                ['label'=>'مبلغ','value'=>self::amount($amount).' تومان'],
                ['label'=>'اثر وصول','value'=>$purpose === 'wallet' ? 'افزایش موجودی کیف پول' : 'افزایش پیش‌پرداخت نمایندگی'],
            ]];
        }

        if ($input['phase'] === 'commit') {
            if (!$row || $row['public_id'] !== $input['token'] || bin2hex($row['request_id']) !== $input['reference']
                || $row['requester'] !== $requester) {
                throw new DomainException('Funding review changed');
            }
            if ($row['state'] === 'review') {
                if (!self::sameDestination($row,$destination) || (int) $row['expires_at'] <= $now
                    || (int) $row['amount_toman'] > $maximum) {
                    throw new DomainException('Funding review changed or expired');
                }
                $row['state'] = 'pending';
                $row['expires_at'] = $now+1800;
                $db->prepare("UPDATE checkout_bank_funding SET state='pending',expires_at=? WHERE id=UNHEX(?)")
                    ->execute([$row['expires_at'],$row['public_id']]);
            }
        }
        return self::model($route,$row,$destination,$balance,$maximum,$now);
    }

    private static function sameDestination(array $row, array $destination): bool
    {
        return $row['destination_id'] === $destination['destinationId']
            && $row['card'] === $destination['card'] && $row['holder'] === $destination['holder'];
    }

    public static function lateQueue(PDO $db, int $tenant, ?string $after): array
    {
        $read = $db->prepare("SELECT LOWER(HEX(id)) AS fundingId,purpose,amount_toman AS amountToman,
            destination_id AS destinationId,receipt AS paymentId,expires_at AS expiresAt
            FROM checkout_bank_funding WHERE tenant_id=? AND state='pending' AND receipt IS NOT NULL"
            . ($after === null ? '' : ' AND id>UNHEX(?)') . ' ORDER BY id LIMIT 101');
        $read->execute($after === null ? [$tenant] : [$tenant,$after]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > 100;
        $rows = array_slice($rows,0,100);
        return ['items'=>$rows,'next'=>$more ? $rows[99]['fundingId'] : null];
    }

    /** The verifier can hold a late receipt. Only the operator's separate action can post it. */
    public static function verify(PDO $db, int $tenant, string $id, string $receipt, string $destination, int $amount, int $now,
        bool $resolveLate = false): string
    {
        if (!self::receiptValid($receipt) || !preg_match('/\A[a-f0-9]{32}\z/', $id) || $amount <= 0) {
            throw new DomainException('Invalid bank receipt');
        }
        for ($attempt=1;;++$attempt) {
            try {
                return Store::tx($db, static function () use ($db,$tenant,$id,$receipt,$destination,$amount,$now,$resolveLate): string {
                    if (!self::claim($db,$tenant,$receipt,'funding',$id)) {
                        throw new DomainException('Receipt belongs to another operation');
                    }
                    $old = $db->prepare('SELECT 1 FROM checkout_seller_payment WHERE tenant_id=? AND payment_id=? FOR UPDATE');
                    $old->execute([$tenant,$receipt]);
                    if ($old->fetchColumn()) {
                        throw new DomainException('Receipt already paid an invoice');
                    }
                    $row = self::find($db,'id=UNHEX(?) AND tenant_id=?',[$id,$tenant]);
                    if (!$row || $row['destination_id'] !== $destination || (int)$row['amount_toman'] !== $amount) {
                        throw new DomainException('Receipt does not match the funding request');
                    }
                    if ($row['state'] === 'paid' && $row['receipt'] === $receipt) {
                        return 'replayed';
                    }
                    if ($row['state'] !== 'pending' || ($row['receipt'] !== null && $row['receipt'] !== $receipt)) {
                        throw new DomainException('Funding request is closed or has another receipt');
                    }
                    // A non-null receipt on a pending request is reserved for manual review.
                    $held = $row['receipt'] !== null;
                    if ($resolveLate && !$held) {
                        throw new DomainException('No held receipt to resolve');
                    }
                    if (!$resolveLate && ($held || (int)$row['expires_at'] <= $now)) {
                        if (!$held) {
                            $db->prepare("UPDATE checkout_bank_funding SET receipt=? WHERE id=UNHEX(?)")
                                ->execute([$receipt,$id]);
                        }
                        return 'held';
                    }
                    if ($row['purpose'] === 'wallet') {
                        CustomerWallet::verifiedTopUp($db,$tenant,$row['beneficiary'],$receipt,$amount);
                    } else {
                        SellerCredit::recordVerifiedAdvance($db,(int)$row['beneficiary'],'agency:'.$receipt,$amount,$now);
                    }
                    $db->prepare("UPDATE checkout_bank_funding SET state='paid',receipt=? WHERE id=UNHEX(?)")
                        ->execute([$receipt,$id]);
                    return 'recorded';
                });
            } catch (PDOException $error) {
                if ($attempt >= 3 || $db->inTransaction() || !in_array($error->errorInfo[1] ?? null,[1020,1213],true)) {
                    throw $error;
                }
            }
        }
    }

    private static function model(string $route, ?array $row, array $destination, int $balance, int $maximum, int $now): array
    {
        $wallet = $route === self::WALLET;
        $key = $wallet ? 'sum' : 'wAmount';
        $states = $wallet ? [] : ['n25'=>['hidden'=>true],'n35'=>['hidden'=>true],'n12'=>['hidden'=>true]];
        $model = ['layout'=>'v32','route'=>$route];
        $canCreate = $maximum > 0;
        if ($row && $row['state'] !== 'review') {
            $status = match (true) {
                $row['state'] === 'paid' => 'paid',
                $row['receipt'] !== null => 'late_review',
                (int)$row['expires_at'] <= $now => 'expired',
                default => 'pending',
            };
            $model['funding'] = ['id'=>$row['public_id'],'status'=>$status,'amountToman'=>(int)$row['amount_toman'],
                'expiresAt'=>(int)$row['expires_at'],'destination'=>$row['destination_id']];
            $model['message'] = match ($status) {
                'paid'=>'وصول تأیید شد و مبلغ به حساب این درخواست اضافه شد.',
                'expired'=>'مهلت این درخواست تمام شد. اگر پرداخت کرده‌اید، با همین شناسه پیگیری کنید.',
                'pending'=>'در انتظار تأیید وصول بانکی',
                'late_review'=>'وصول پس از مهلت به صف بررسی مرکز رسید. دوباره واریز نکنید.',
            };
            if (in_array($status,['pending','late_review'],true)) $canCreate = false;
            if ($status === 'pending') {
                $model['funding'] += ['card'=>$row['card'],'holder'=>$row['holder']];
            }
        }
        $actions = [];
        if ($canCreate) {
            $actions[$wallet?'n22':'n57'] = ['kind'=>'review'];
            if (!$wallet) $actions['n30'] = ['kind'=>'method','id'=>'manual'];
        }
        $presets = array_values(array_filter([50_000,100_000,500_000],static fn (int $a): bool => $a <= $maximum));
        $values = [];
        foreach ($presets as $i=>$amount) {
            $values['t'.(($wallet?3:4)+$i)] = self::amount($amount);
            if ($canCreate) $actions['n'.(($wallet?18:19)+$i)] = ['kind'=>'preset','values'=>[$key=>$amount]];
        }
        if ($wallet) {
            $values += ['t1'=>'کیف پول','t2'=>self::amount($balance).' تومان','t6'=>'پس از تأیید وصول',
                't7'=>self::amount($maximum).' تومان سقف شارژ','t8'=>$destination['holder']];
        } else {
            $values += ['t1'=>'اعتبار نمایندگی','t3'=>self::amount($balance).' تومان',
                't9'=>'کارت‌به‌کارت (تأیید دستی)','t10'=>'تأیید وصول توسط مرکز','t13'=>$destination['holder'],
                't14'=>self::amount($maximum).' تومان','t15'=>'مبلغ خالص','t16'=>'طبق درخواست',
                't17'=>'پس از تأیید وصول','t18'=>'بازبینی شارژ'];
        }
        return $model + ['values'=>$values,'actions'=>$actions,'states'=>$states,'inputs'=>[
            $key=>['integer'=>true,'min'=>1,'max'=>$maximum,'required'=>true,'disabled'=>!$canCreate],
        ]];
    }

    private static function amount(int $number): string
    {
        return strtr(number_format($number,0,'','٬'), ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    }
}
