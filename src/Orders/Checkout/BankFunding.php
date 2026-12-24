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
    public const AGENCY_WEB = 'web/agencyFund';
    public const FUND_OWNER = 'owner/fundStatus';
    public const FUND_WEB = 'web/fundStatus';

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
            "CREATE TABLE IF NOT EXISTS checkout_bank_funding_part (
                funding_id BINARY(16) NOT NULL,
                payment_id VARBINARY(128) NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL,
                verified_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (funding_id,payment_id),
                FOREIGN KEY (funding_id) REFERENCES checkout_bank_funding(id)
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
        array $destination, array $input, int $balance, int $maximum, int $now, ?string $requestedRoute = null): array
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
        $route = $requestedRoute ?? ($purpose === 'wallet' ? self::WALLET : self::AGENCY);

        // Lock both tables so a prior wallet balance read cannot conceal a newly verified part.
        $read = $db->prepare("SELECT f.*,LOWER(HEX(f.id)) AS public_id FROM checkout_bank_funding f
            LEFT JOIN checkout_bank_funding_part p ON p.funding_id=f.id
            WHERE f.tenant_id=? AND f.purpose=? AND f.beneficiary=? AND f.state='pending'
            AND (f.receipt IS NOT NULL OR p.funding_id IS NOT NULL)
            ORDER BY f.expires_at,f.id LIMIT 1 FOR UPDATE");
        $read->execute($scope);
        $held = $read->fetch(PDO::FETCH_ASSOC);
        if ($held) {
            if ($input['phase'] === 'read' || ($input['phase'] === 'commit'
                && $held['public_id'] === $input['token'] && bin2hex($held['request_id']) === $input['reference']
                && $held['requester'] === $requester)) {
                $received = array_sum(self::partAmounts($db,$held['public_id']));
                return self::model($route,$held,$destination,$balance,$maximum,$now,$received);
            }
            throw new DomainException('A bank receipt is awaiting review');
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

    /** Read-only funding status and recent history for the owner's agency account. */
    public static function agencyHistory(PDO $db, int $tenant, string $beneficiary, int $limit = 20): array
    {
        $limit = max(1, min($limit, 50));
        $read = $db->prepare("SELECT LOWER(HEX(f.id)) AS public_id, f.amount_toman, f.state, f.receipt,
            f.expires_at, f.destination_id,
            COALESCE((SELECT SUM(p.amount_toman) FROM checkout_bank_funding_part p WHERE p.funding_id=f.id),0) AS received_toman
            FROM checkout_bank_funding f WHERE f.tenant_id=? AND f.purpose='agency' AND f.beneficiary=?
            ORDER BY f.expires_at DESC, f.id DESC LIMIT " . $limit);
        $read->execute([$tenant, $beneficiary]);
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['public_id'], 'amountToman' => (int) $row['amount_toman'],
            'state' => (string) $row['state'], 'held' => $row['receipt'] !== null,
            'expiresAt' => (int) $row['expires_at'], 'receivedToman' => (int) $row['received_toman'],
            'destinationId' => (string) $row['destination_id'],
        ], $read->fetchAll(PDO::FETCH_ASSOC));
    }

    public static function status(string $state, bool $held, int $expiresAt, int $received, int $now): string
    {
        return match (true) {
            $state === 'paid' => 'paid',
            $received > 0 => 'partial_review',
            $held => 'late_review',
            $expiresAt <= $now => 'expired',
            default => 'pending',
        };
    }

    private static function sameDestination(array $row, array $destination): bool
    {
        return $row['destination_id'] === $destination['destinationId']
            && $row['card'] === $destination['card'] && $row['holder'] === $destination['holder'];
    }

    public static function lateQueue(PDO $db, int $tenant, ?string $after): array
    {
        $read = $db->prepare("SELECT LOWER(HEX(id)) AS fundingId,purpose,amount_toman AS amountToman,
            destination_id AS destinationId,receipt AS paymentId,expires_at AS expiresAt,
            (SELECT SUM(amount_toman) FROM checkout_bank_funding_part p WHERE p.funding_id=f.id) AS partsToman
            FROM checkout_bank_funding f WHERE tenant_id=? AND state='pending'
            AND (receipt IS NOT NULL OR EXISTS (SELECT 1 FROM checkout_bank_funding_part p WHERE p.funding_id=f.id))"
            . ($after === null ? '' : ' AND id>UNHEX(?)') . ' ORDER BY id LIMIT 101');
        $read->execute($after === null ? [$tenant] : [$tenant,$after]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > 100;
        $rows = array_slice($rows,0,100);
        return ['items'=>$rows,'next'=>$more ? $rows[99]['fundingId'] : null];
    }

    /** The verifier can hold a late receipt. Only the operator's separate action can post it. */
    public static function verify(PDO $db, int $tenant, string $id, string $receipt, string $destination, int $amount, int $now,
        bool $resolveLate = false, bool $part = false): string
    {
        if (!self::receiptValid($receipt) || !preg_match('/\A[a-f0-9]{32}\z/', $id) || $amount <= 0 || ($resolveLate && $part)) {
            throw new DomainException('Invalid bank receipt');
        }
        for ($attempt=1;;++$attempt) {
            try {
                return Store::tx($db, static function () use ($db,$tenant,$id,$receipt,$destination,$amount,$now,$resolveLate,$part): string {
                    if (!self::claim($db,$tenant,$receipt,'funding',$id)) {
                        throw new DomainException('Receipt belongs to another operation');
                    }
                    $old = $db->prepare('SELECT 1 FROM checkout_seller_payment WHERE tenant_id=? AND payment_id=? FOR UPDATE');
                    $old->execute([$tenant,$receipt]);
                    if ($old->fetchColumn()) {
                        throw new DomainException('Receipt already paid an invoice');
                    }
                    $row = self::find($db,'id=UNHEX(?) AND tenant_id=?',[$id,$tenant]);
                    if (!$row || $row['destination_id'] !== $destination) {
                        throw new DomainException('Receipt does not match the funding request');
                    }
                    $parts = self::partAmounts($db,$id);
                    if ($part) {
                        if (isset($parts[$receipt])) {
                            if ($amount !== (int)$parts[$receipt]) throw new DomainException('Receipt amount changed');
                            return $row['state'] === 'paid' ? 'replayed' : 'held';
                        }
                        $remaining = (int)$row['amount_toman'] - array_sum($parts);
                        $count = count($parts);
                        if ($row['state'] !== 'pending' || $row['receipt'] !== null || $remaining <= 0
                            || $amount >= (int)$row['amount_toman'] || $amount > $remaining
                            || $count >= 32 || ($count === 31 && $amount !== $remaining)) {
                            throw new DomainException('Part does not fit the pending funding request');
                        }
                        $db->prepare('INSERT INTO checkout_bank_funding_part
                            (funding_id,payment_id,amount_toman,verified_at) VALUES (UNHEX(?),?,?,?)')
                            ->execute([$id,$receipt,$amount,$now]);
                        return 'held';
                    }
                    if ($parts || (int)$row['amount_toman'] !== $amount) {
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
                    self::post($db,$row,$amount,$receipt,$receipt,$now);
                    return 'recorded';
                });
            } catch (PDOException $error) {
                if ($attempt >= 3 || $db->inTransaction() || !in_array($error->errorInfo[1] ?? null,[1020,1213],true)) {
                    throw $error;
                }
            }
        }
    }

    /** Inspect verified bank references in the operator CLI, never in the customer's workspace. */
    public static function inspectParts(PDO $db, int $tenant, string $id): array
    {
        $read = $db->prepare('SELECT p.payment_id AS paymentId,p.amount_toman AS amountToman,p.verified_at AS verifiedAt
            FROM checkout_bank_funding_part p JOIN checkout_bank_funding f ON f.id=p.funding_id
            WHERE f.tenant_id=? AND p.funding_id=UNHEX(?) ORDER BY p.verified_at,p.payment_id');
        $read->execute([$tenant,$id]);
        return $read->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Caller holds the request row, which serializes verification with review and posting. */
    private static function partAmounts(PDO $db, string $id): array
    {
        $read = $db->prepare('SELECT payment_id,amount_toman FROM checkout_bank_funding_part WHERE funding_id=UNHEX(?) FOR UPDATE');
        $read->execute([$id]);
        return $read->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    public static function settleParts(PDO $db, int $tenant, string $id, int $amount, int $now): string
    {
        return Store::tx($db, static function () use ($db,$tenant,$id,$amount,$now): string {
            $row = self::find($db,'id=UNHEX(?) AND tenant_id=?',[$id,$tenant]);
            if (!$row || !in_array($row['state'],['pending','paid'],true) || $row['receipt'] !== null
                || $amount <= 0 || (int)$row['amount_toman'] !== $amount) {
                throw new DomainException('Funding amount or status does not match');
            }
            $parts = self::partAmounts($db,$id);
            if (count($parts) < 2 || array_sum($parts) !== $amount) {
                throw new DomainException('Verified parts do not add up to the exact funding amount');
            }
            if ($row['state'] === 'paid') return 'replayed';
            // Use a separate ledger namespace. Individual bank references remain reserved in the shared claim table.
            self::post($db,$row,$amount,'split:'.$id,null,$now);
            return 'recorded';
        });
    }

    private static function post(PDO $db, array $row, int $amount, string $reference, ?string $receipt, int $now): void
    {
        if ($row['purpose'] === 'wallet') {
            CustomerWallet::verifiedTopUp($db,(int)$row['tenant_id'],$row['beneficiary'],$reference,$amount);
        } else {
            SellerCredit::recordVerifiedAdvance($db,(int)$row['beneficiary'],'agency:'.$reference,$amount,$now);
        }
        $db->prepare("UPDATE checkout_bank_funding SET state='paid',receipt=? WHERE id=UNHEX(?)")
            ->execute([$receipt,$row['public_id']]);
    }

    private static function model(string $route, ?array $row, array $destination, int $balance, int $maximum, int $now,
        int $received = 0): array
    {
        $wallet = $route === self::WALLET;
        $key = $wallet ? 'sum' : 'wAmount';
        $states = $wallet ? [] : ['n25'=>['hidden'=>true],'n35'=>['hidden'=>true],'n12'=>['hidden'=>true]];
        $model = ['layout'=>'v32','route'=>$route];
        $canCreate = $maximum > 0;
        if ($row && $row['state'] !== 'review') {
            $status = match (true) {
                $row['state'] === 'paid' => 'paid',
                $received > 0 => 'partial_review',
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
                'partial_review'=>'از مبلغ این درخواست، '.self::amount($received).' تومان برای بررسی ثبت شد. تا نتیجهٔ بررسی دوباره واریز نکنید.',
            };
            if (in_array($status,['pending','late_review','partial_review'],true)) $canCreate = false;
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
