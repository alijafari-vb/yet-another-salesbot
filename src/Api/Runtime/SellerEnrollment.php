<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\SellerMembership;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

/** A draft grants no live checkout or admin permissions. */
final class SellerEnrollment
{
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS seller_application (
                id BINARY(16) PRIMARY KEY, account_id BINARY(16) NOT NULL UNIQUE,
                source_id BIGINT UNSIGNED NOT NULL, terms_version VARCHAR(32) NOT NULL,
                sample_toman BIGINT UNSIGNED NOT NULL, accepted_at DATETIME(6) NOT NULL,
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS seller_shop_draft (
                application_id BINARY(16) PRIMARY KEY, brand VARCHAR(48) NOT NULL DEFAULT '',
                revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
                FOREIGN KEY (application_id) REFERENCES seller_application(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS seller_draft_member (
                application_id BINARY(16) NOT NULL, account_id BINARY(16) NOT NULL,
                revoked_at DATETIME(6) NULL, PRIMARY KEY (application_id, account_id),
                FOREIGN KEY (application_id) REFERENCES seller_shop_draft(application_id),
                FOREIGN KEY (account_id) REFERENCES storefront_account(id)
            ) ENGINE=InnoDB",
            ...SellerReview::schema(),
            ...SellerSetup::schema(),
            SellerPublication::schema(),
            "CREATE TABLE IF NOT EXISTS seller_brand_history (
                application_id BINARY(16) PRIMARY KEY,
                visible_revision BIGINT UNSIGNED NOT NULL, previous_revision BIGINT UNSIGNED NOT NULL,
                generation BINARY(16) NOT NULL,
                FOREIGN KEY (application_id, visible_revision) REFERENCES seller_trial(application_id, revision),
                FOREIGN KEY (application_id, previous_revision) REFERENCES seller_trial(application_id, revision)
            ) ENGINE=InnoDB",
        ];
    }

    public static function policy(string $origin, string $channel, int $seller): ?array
    {
        $manual = getenv('YASB_MANUAL_SELLER', true);
        $config = json_decode($manual ?: (getenv('YASB_FREE_SELLER_AUTO', true) ?: '{}'), true);
        if (($config['origin'] ?? null) !== $origin || ($config['channel'] ?? null) !== $channel
            || ($config['seller'] ?? null) !== $seller || !is_int($config['wholesaleToman'] ?? null)
            || $config['wholesaleToman'] < 1 || $config['wholesaleToman'] > 1000000000) {
            return null;
        }
        if ($manual) {
            $fee = $config['feeToman'] ?? null;
            if (!is_int($fee) || $fee < 0 || $fee > 1000000000) return null;
            $bridge = [];
            if (array_key_exists('faoximaBotId', $config)) {
                if (!is_string($config['faoximaBotId']) || !preg_match('/^[1-9][0-9]{0,15}$/D', $config['faoximaBotId'])) return null;
                $bridge = ['agentScope' => [$seller, $channel, $config['faoximaBotId']]];
            }
            return $bridge + ['source' => $seller, 'terms' => 'manual-v1', 'sample' => $config['wholesaleToman'],
                'manual' => true, 'fee' => $fee];
        }
        return ['source' => $seller, 'terms' => 'free-prepaid-v1', 'sample' => $config['wholesaleToman']];
    }

    public static function handle(PDO $db, array $account, array $policy, string $action, array $offers): void
    {
        $data = StorefrontAccounts::input(match ($action) {
            'seller-apply' => isset($policy['agentScope']) ? ['password', 'terms', 'fee', 'description']
                : (empty($policy['manual']) ? ['password', 'terms', 'sample'] : ['password', 'terms', 'sample', 'fee']),
            'seller-agent' => ['operation'],
            'seller-register-card' => ['card', 'password'],
            'seller-photo-card', 'seller-reject-card' => ['receipt'],
            'seller-approve-card' => ['receipt', 'amount', 'tracking'],
            'seller-withdraw' => ['reference'],
            'seller-save' => ['brand', 'revision'],
            'seller-setup' => ['brand', 'revision', 'step', 'offer', 'price', 'renewal'],
            'seller-trial' => ['revision', 'slug'],
            'seller-restore' => ['revision', 'generation'],
            'seller-publish' => ['revision', 'slug', 'receipt'],
            default => [],
        }, match ($action) {
            'seller-setup' => ['theme', 'headline', 'guide'],
            'seller-agent' => ['reference', 'source', 'offer', 'quantity', 'title', 'logo', 'proof', 'token'],
            default => [],
        });
        if ($action === 'seller-agent' && !isset($policy['agentScope'])) Response::forbidden();
        $botOps = ['connect', 'bot-rotate', 'bot-suspend', 'bot-restore', 'bot-disconnect'];
        if ($action === 'seller-agent' && in_array($data['operation'] ?? null, $botOps, true)) {
            $owner = MainAgentEnrollment::ownerForBot($db, $account, $policy);
            if ($owner === null) Response::forbidden();
            try {
                $result = \Faoxima\Telegram\Runtime\SellerBotConnection::dispatch($db, $owner, $data);
            } catch (DomainException) {
                Response::fail(409, 'اتصال بات یا توکن را دوباره بررسی کنید.');
            }
            Response::ok(['shop' => $result]);
            return;
        }
        if ($action === 'seller-register-card') {
            StorefrontAccounts::reauthenticate($db, $account, $policy['source'], $data['password']);
        }
        if ($action === 'seller-apply') {
            if (!isset($policy['agentScope']) && ((!empty($policy['manual']) && $data['fee'] !== (string) $policy['fee'])
                || $data['terms'] !== $policy['terms'] || $data['sample'] !== (string) $policy['sample'])) {
                Response::fail(409, 'Review current terms');
            }
            StorefrontAccounts::reauthenticate($db, $account, $policy['source'], $data['password']);
        }
        if (in_array($action, ['seller-save', 'seller-setup'], true) && (!preg_match('/\A[\p{L}\p{N}][\p{L}\p{N}\p{M} .\x{200C}-]{1,47}\z/u', trim($data['brand']))
            || !preg_match('/\A[1-9][0-9]{0,18}\z/', $data['revision']))) {
            Response::badRequest();
        }
        try {
            $authorized = static fn ($params) => self::transact($db, $account, $policy + ['offers' => $offers], $action, $params);
            $result = $action === 'seller-agent' ? \Faoxima\Orders\Checkout\AgentServices::dispatch($db, $data, $authorized)
                : $authorized($data);
        } catch (DomainException) {
            Response::fail(409, 'Reload account');
        }
        Response::ok($result);
    }

    public static function transact(PDO $db, array $account, array $policy, string $action, array $data): array
    {
        if (isset($policy['agentScope']) && $action === 'seller-apply') {
            MainAgentEnrollment::prepare($db);
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return self::attempt($db, $account, $policy, $action, $data);
            } catch (\PDOException $error) {
                // A concurrent Telegram decision can invalidate the MariaDB read snapshot.
                // Recheck identity, role and quote only after the entire transaction rolled back.
                if (!isset($policy['agentScope']) || !in_array($action, ['seller', 'seller-apply', 'seller-agent'], true)
                    || ($error->errorInfo[1] ?? null) !== 1020 || $attempt >= 3 || $db->inTransaction()) {
                    throw $error;
                }
            }
        }
    }

    private static function attempt(PDO $db, array $account, array $policy, string $action, array $data): array
    {
        return Store::tx($db, static function () use ($db, $account, $policy, $action, $data): array {
            $owner = $account['id'];
            $lock = $db->prepare('SELECT revision FROM storefront_account WHERE id=UNHEX(?) FOR UPDATE');
            $lock->execute([$owner]);
            if ((int) $lock->fetchColumn() !== $account['revision'] || !StorefrontAccounts::current($db, $account)) {
                throw new DomainException();
            }
            $query = $db->prepare('SELECT HEX(a.id) AS reference, a.source_id, a.accepted_at, d.brand, d.revision,
                m.account_id IS NOT NULL AND m.revoked_at IS NULL AS active
                FROM seller_application a LEFT JOIN seller_shop_draft d ON d.application_id=a.id
                LEFT JOIN seller_draft_member m ON m.application_id=a.id AND m.account_id=a.account_id
                WHERE a.account_id=UNHEX(?) FOR UPDATE');
            $query->execute([$owner]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (isset($policy['agentScope'])) {
                if (in_array($action, ['seller', 'seller-apply', 'seller-agent'], true)) {
                    $localDraft = $row && $row['active'] && (int) $row['source_id'] === $policy['source'];
                    $main = MainAgentEnrollment::process($db, $owner, $policy, $action, $data, $localDraft);
                    if ($action === 'seller' && $localDraft) {
                        // Only the original local owner can settle existing obligations.
                        $member = SellerMembership::read($db, $row['reference'], true);
                        $main['legacyDraft'] = true;
                        $main['wholesaleBound'] = $member['wholesaleBound'];
                        if ($member['wholesaleBound'] && $member['status'] === 'active') {
                            $pending = $db->prepare("SELECT COUNT(*) FROM checkout_card_receipt r JOIN seller_publication p
                                ON p.tenant_id=r.tenant_id WHERE p.application_id=UNHEX(?) AND r.state='pending'");
                            $pending->execute([$row['reference']]);
                            $main['pendingReceipts'] = (int) $pending->fetchColumn();
                        }
                    }
                    return $main;
                }
                if (!in_array($action, ['seller-withdraw', 'seller-credit', 'seller-inbox-card', 'seller-photo-card',
                    'seller-reject-card', 'seller-approve-card'], true)) throw new DomainException();
            }
            if (in_array($action, ['seller-credit', 'seller-inbox-card', 'seller-photo-card', 'seller-reject-card', 'seller-approve-card', 'seller-register-card'], true)) {
                if (!$row || !$row['active'] || (int) $row['source_id'] !== $policy['source']) {
                    throw new DomainException();
                }
                if ($action === 'seller-credit') {
                    // A wholesale membership may exist before the first shop publication.
                    $bound = $db->prepare('SELECT tenant_id FROM seller_membership
                        WHERE application_id=UNHEX(?) AND tenant_id IS NOT NULL FOR UPDATE');
                    $bound->execute([$row['reference']]);
                    $tenant = $bound->fetchColumn();
                    $credit = $tenant === false ? null : SellerCredit::statement($db, (int) $tenant);
                    if (!$credit || !$credit['reconciled']) throw new DomainException();
                    return ['availableToman' => $credit['availableToman'], 'reservedToman' => $credit['reservedToman'],
                        'outstandingToman' => $credit['outstandingToman'], 'suspended' => $credit['suspended']];
                }
                $destination = $db->prepare('SELECT p.tenant_id FROM seller_publication p
                    JOIN seller_membership m ON m.application_id=p.application_id AND m.tenant_id=p.tenant_id
                    WHERE p.application_id=UNHEX(?)');
                $destination->execute([$row['reference']]);
                $tenant = $destination->fetchColumn();
                if ($tenant === false) throw new DomainException();
                if ($action === 'seller-register-card') {
                    \Faoxima\Orders\Checkout\SellerTransfer::register($db, (int) $tenant, 'web/' . $owner, $data['card']);
                    return ['registered' => true];
                }
                return \Faoxima\Orders\Checkout\SellerTransfer::owner($db, (int) $tenant,
                    'web/' . $owner, explode('-', $action)[1], $data);
            }
            $offers = $policy['offers'] ?? [];
            unset($policy['offers']);
            if (!$row) {
                if (in_array($action, ['seller-setup', 'seller-trial', 'seller-publish', 'seller-restore'], true)) throw new DomainException();
                $review = SellerReview::customer($db, $owner, $policy, $action, $data);
                if ($review !== null) return $review;
            }
            if ($action === 'seller-withdraw') throw new DomainException();
            if (!$row && $action === 'seller-apply') {
                self::grant($db, bin2hex(random_bytes(16)), $owner, $policy['source'], $policy['terms'], $policy['sample']);
                $query->execute([$owner]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
            }
            if (!$row && $action === 'seller') {
                return ['state' => 'eligible'] + $policy;
            }
            if (!$row || (int) $row['source_id'] !== $policy['source'] || !$row['active']) {
                throw new DomainException();
            }
            $membership = SellerMembership::read($db, $row['reference'], true);
            if ($membership['status'] !== 'active' && in_array($action, ['seller-trial', 'seller-publish', 'seller-restore'], true)) {
                throw new DomainException();
            }
            $setup = SellerSetup::process($db, $row, $offers, $action, $data);
            $setup['publishedRevision'] = SellerPublication::update($db, $row, $setup, $action, $data);
            if ($setup['publishedRevision'] !== null) {
                if ($action === 'seller' && $membership['status'] === 'active') {
                    $count = $db->prepare("SELECT COUNT(*) FROM checkout_card_receipt r JOIN seller_publication p
                        ON p.tenant_id=r.tenant_id WHERE p.application_id=UNHEX(?) AND r.state='pending'");
                    $count->execute([$row['reference']]);
                    $setup['pendingReceipts'] = (int) $count->fetchColumn();
                }
                $setup['history'] = SellerPublication::history($db, $row, $action, $data);
            } elseif ($action === 'seller-restore') {
                throw new DomainException();
            }
            return ['state' => 'draft', 'reference' => $row['reference'], 'acceptedAt' => $row['accepted_at'],
                'membership' => $membership, 'setup' => $setup,
                'brand' => $row['brand'], 'revision' => (string) $row['revision']];
        });
    }

    /** Called under the account lock in the same transaction as the decision. */
    public static function grant(PDO $db, string $id, string $owner, int $source, string $terms, int $sample): void
    {
        if (!$db->inTransaction()) throw new DomainException();
        $db->prepare('INSERT INTO seller_application
            (id,account_id,source_id,terms_version,sample_toman,accepted_at)
            VALUES (UNHEX(?),UNHEX(?),?,?,?,UTC_TIMESTAMP(6))')
            ->execute([$id, $owner, $source, $terms, $sample]);
        $db->prepare('INSERT INTO seller_shop_draft (application_id) VALUES (UNHEX(?))')->execute([$id]);
        $db->prepare('INSERT INTO seller_draft_member (application_id,account_id) VALUES (UNHEX(?),UNHEX(?))')
            ->execute([$id, $owner]);
    }
}
