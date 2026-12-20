<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class SellerReview
{
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS seller_application_credit (
                account_id BINARY(16) NOT NULL, source_id BIGINT UNSIGNED NOT NULL,
                balance_toman BIGINT UNSIGNED NOT NULL, PRIMARY KEY(account_id,source_id),
                FOREIGN KEY(account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS seller_review (
                id BINARY(16) PRIMARY KEY, account_id BINARY(16) NOT NULL UNIQUE,
                source_id BIGINT UNSIGNED NOT NULL, terms_version VARCHAR(32) NOT NULL,
                sample_toman BIGINT UNSIGNED NOT NULL, fee_toman BIGINT UNSIGNED NOT NULL,
                state ENUM('pending','approved','rejected','withdrawn') NOT NULL,
                submitted_at DATETIME(6) NOT NULL, decided_at DATETIME(6) NULL,
                reviewer VARCHAR(255) NULL, reason VARCHAR(300) NOT NULL DEFAULT '',
                INDEX(source_id,state,submitted_at), FOREIGN KEY(account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS seller_review_entry (
                review_id BINARY(16) NOT NULL, kind ENUM('debit','refund') NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL, posted_at DATETIME(6) NOT NULL,
                PRIMARY KEY(review_id,kind), FOREIGN KEY(review_id) REFERENCES seller_review(id)
            ) ENGINE=InnoDB",
        ];
    }

    // Always lock the account first, then its review, then the dedicated prepaid credit.
    public static function customer(PDO $db, string $owner, array $policy, string $action, array $data): ?array
    {
        $scope = [$owner, $policy['source']];
        $read = $db->prepare('SELECT HEX(id) AS reference, source_id, fee_toman, state, reason, submitted_at AS submittedAt
            FROM seller_review WHERE account_id=UNHEX(?) FOR UPDATE');
        $read->execute([$owner]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (isset($policy['agentScope']) && (!$row || ($row['state'] !== 'pending' && $action !== 'seller-withdraw'))) {
            return MainAgentEnrollment::process($db, $owner, $policy, $action, $data);
        }
        if (!$row) {
            if (empty($policy['manual'])) {
                return null;
            }
            if ($action === 'seller') {
                $balance = $db->prepare('SELECT balance_toman FROM seller_application_credit WHERE account_id=UNHEX(?) AND source_id=?');
                $balance->execute($scope);
                return ['state' => 'eligible', 'balance' => (int) $balance->fetchColumn()] + $policy;
            }
            if ($action !== 'seller-apply') {
                throw new DomainException();
            }
            $ref = bin2hex(random_bytes(16));
            $db->prepare("INSERT INTO seller_review
                (id,account_id,source_id,terms_version,sample_toman,fee_toman,state,submitted_at)
                VALUES (UNHEX(?),UNHEX(?),?,?,?,?,'pending',UTC_TIMESTAMP(6))")
                ->execute([$ref, $owner, $policy['source'], $policy['terms'], $policy['sample'], $policy['fee']]);
            self::post($db, $ref, $owner, $policy['source'], $policy['fee'], 'debit');
            $read->execute([$owner]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
        }
        if ((int) $row['source_id'] !== $policy['source'] || $row['state'] === 'approved' || $action === 'seller-save') {
            throw new DomainException();
        }
        if ($action === 'seller-withdraw') {
            if ($row['reference'] !== $data['reference'] || !in_array($row['state'], ['pending','withdrawn'], true)) {
                throw new DomainException();
            }
            if ($row['state'] === 'pending') {
                self::post($db, $row['reference'], $owner, $policy['source'], (int) $row['fee_toman'], 'refund');
                $db->prepare("UPDATE seller_review SET state='withdrawn', decided_at=UTC_TIMESTAMP(6) WHERE id=UNHEX(?)")
                    ->execute([$row['reference']]);
                $row['state'] = 'withdrawn';
            }
        }
        return ['state' => $row['state'], 'reference' => $row['reference'], 'submittedAt' => $row['submittedAt'],
            'fee' => (int) $row['fee_toman'], 'reason' => $row['reason']];
    }

    private static function post(PDO $db, string $ref, string $owner, int $source, int $fee, string $kind): void
    {
        if (!$fee) return;
        $update = $db->prepare($kind === 'debit'
            ? 'UPDATE seller_application_credit SET balance_toman=balance_toman-? WHERE account_id=UNHEX(?) AND source_id=? AND balance_toman>=?'
            : 'UPDATE seller_application_credit SET balance_toman=balance_toman+? WHERE account_id=UNHEX(?) AND source_id=?');
        $update->execute($kind === 'debit' ? [$fee, $owner, $source, $fee] : [$fee, $owner, $source]);
        if ($update->rowCount() !== 1) throw new DomainException();
        $db->prepare('INSERT INTO seller_review_entry (review_id,kind,amount_toman,posted_at) VALUES (UNHEX(?),?,?,UTC_TIMESTAMP(6))')
            ->execute([$ref, $kind, $fee]);
    }

    public static function authorized(string $admin): bool
    {
        $names = json_decode(getenv('YASB_SELLER_REVIEWERS', true) ?: '[]', true);
        return $admin !== '' && is_array($names) && array_is_list($names) && in_array($admin, $names, true);
    }

    public static function queue(PDO $db, int $source): array
    {
        $q = $db->prepare("SELECT HEX(r.id) AS reference, a.login_key AS username, r.fee_toman AS fee,
            r.submitted_at AS submittedAt FROM seller_review r JOIN storefront_account a ON a.id=r.account_id
            WHERE r.source_id=? AND r.state='pending' ORDER BY r.submitted_at,r.id LIMIT 50");
        $q->execute([$source]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function decide(PDO $db, int $source, string $ref, string $action, string $reason, string $admin): void
    {
        $reason = trim($reason);
        if (!self::authorized($admin) || !preg_match('/^[A-F0-9]{32}$/D', $ref)
            || !in_array($action, ['approve','reject'], true) || !preg_match('/\A[^\p{C}]{1,300}\z/u', str_replace('‌', ' ', $reason))) {
            throw new DomainException();
        }
        // Resolve only the lock key outside the transaction. Recheck source, owner and state
        // under lock so two reviewers never take a stale snapshot before waiting for the owner.
        $lookup = $db->prepare('SELECT HEX(account_id) FROM seller_review WHERE id=UNHEX(?) AND source_id=?');
        $lookup->execute([$ref, $source]);
        $owner = $lookup->fetchColumn();
        if (!$owner) throw new DomainException();
        Store::tx($db, static function () use ($db, $owner, $source, $ref, $action, $reason, $admin): void {
            $check = $db->prepare('SELECT username FROM admin WHERE username=? LOCK IN SHARE MODE');
            $check->execute([$admin]);
            if ($check->fetchColumn() !== $admin) throw new DomainException();
            $db->prepare('SELECT id FROM storefront_account WHERE id=UNHEX(?) FOR UPDATE')->execute([$owner]);
            $review = $db->prepare('SELECT * FROM seller_review WHERE id=UNHEX(?) AND source_id=? AND account_id=UNHEX(?) FOR UPDATE');
            $review->execute([$ref, $source, $owner]);
            $row = $review->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['state'] !== 'pending') throw new DomainException();
            $approve = $action === 'approve';
            if ($approve) {
                SellerEnrollment::grant($db, $ref, $owner, $source, $row['terms_version'], (int) $row['sample_toman']);
            } else {
                self::post($db, $ref, $owner, $source, (int) $row['fee_toman'], 'refund');
            }
            $db->prepare('UPDATE seller_review SET state=?, reviewer=?, reason=?, decided_at=UTC_TIMESTAMP(6) WHERE id=UNHEX(?)')
                ->execute([$approve ? 'approved' : 'rejected', $admin, $reason, $ref]);
        });
    }
}
