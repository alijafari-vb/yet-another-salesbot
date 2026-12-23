<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use Throwable;

final class SellerCampaigns
{
    private const BATCH_SIZE = 20;
    private const COOLDOWN = 86400;

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_campaign_consent (
                tenant_id BIGINT UNSIGNED NOT NULL,
                bot_id VARBINARY(32) NOT NULL,
                chat_id BIGINT UNSIGNED NOT NULL,
                subscribed TINYINT(1) NOT NULL DEFAULT 0,
                revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
                last_attempt_at BIGINT UNSIGNED NULL,
                PRIMARY KEY (tenant_id, bot_id, chat_id),
                KEY idx_campaign_consent_audience (tenant_id, bot_id, subscribed, chat_id)
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_campaign (
                tenant_id BIGINT UNSIGNED NOT NULL,
                bot_id VARBINARY(32) NOT NULL,
                campaign_ref VARBINARY(64) NOT NULL,
                message TEXT NOT NULL,
                audience_limit INT UNSIGNED NOT NULL,
                starts_at BIGINT UNSIGNED NOT NULL,
                ends_at BIGINT UNSIGNED NOT NULL,
                stopped_at BIGINT UNSIGNED NULL,
                PRIMARY KEY (tenant_id, bot_id, campaign_ref)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            "CREATE TABLE IF NOT EXISTS checkout_campaign_member (
                tenant_id BIGINT UNSIGNED NOT NULL,
                bot_id VARBINARY(32) NOT NULL,
                campaign_ref VARBINARY(64) NOT NULL,
                chat_id BIGINT UNSIGNED NOT NULL,
                consent_revision BIGINT UNSIGNED NOT NULL,
                state ENUM('control','pending','sending','sent','review','opted_out','capped','closed') NOT NULL,
                PRIMARY KEY (tenant_id, bot_id, campaign_ref, chat_id),
                KEY idx_campaign_pending (tenant_id, bot_id, campaign_ref, state, chat_id),
                CONSTRAINT fk_checkout_campaign_member FOREIGN KEY (tenant_id, bot_id, campaign_ref)
                    REFERENCES checkout_campaign(tenant_id, bot_id, campaign_ref)
            ) ENGINE=InnoDB",
        ];
    }

    public static function preference(PDO $pdo, int $seller, string $bot, int $chat): array
    {
        $row = self::consent($pdo, [$seller, $bot, $chat]);
        return ['subscribed' => (bool) ($row['subscribed'] ?? false), 'revision' => (int) ($row['revision'] ?? 0)];
    }

    public static function setPreference(PDO $pdo, int $seller, string $bot, int $chat, bool $subscribe, int $revision): array
    {
        $scope = [$seller, $bot, $chat];
        return Store::tx($pdo, static function (PDO $pdo) use ($scope, $subscribe, $revision): array {
            $pdo->prepare('INSERT INTO checkout_campaign_consent (tenant_id,bot_id,chat_id) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE chat_id=chat_id')->execute($scope);
            $saved = self::consent($pdo, $scope, true);
            $current = (bool) $saved['subscribed'];
            $generation = (int) $saved['revision'];
            if ($current !== $subscribe) {
                if ($revision !== $generation) {
                    throw new DomainException('stale_campaign_preference');
                }
                $pdo->prepare('UPDATE checkout_campaign_consent SET subscribed=?, revision=revision+1
                    WHERE tenant_id=? AND bot_id=? AND chat_id=?')->execute([(int) $subscribe, ...$scope]);
                $generation++;
            }
            return ['subscribed' => $subscribe, 'revision' => $generation];
        });
    }

    public static function preview(PDO $pdo, int $seller, string $bot, string $reference, int $limit): array
    {
        $size = count(self::audience($pdo, $seller, $bot, $reference, $limit));
        return ['audience' => $size, 'treatment' => intdiv($size + 1, 2), 'control' => intdiv($size, 2)];
    }

    public static function create(PDO $pdo, int $seller, string $bot, string $reference, int $limit,
        string $message, int $start, int $end): string
    {
        if ($start <= 0 || $end <= $start || $message === '' || strlen($message) > 4000 || !mb_check_encoding($message, 'UTF-8')) {
            throw new InvalidArgumentException('invalid_campaign');
        }
        $scope = [$seller, $bot, $reference];
        return Store::tx($pdo, static function (PDO $pdo) use ($scope, $limit, $message, $start, $end): string {
            $insert = $pdo->prepare('INSERT INTO checkout_campaign (tenant_id,bot_id,campaign_ref,message,audience_limit,starts_at,ends_at)
                VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE campaign_ref=campaign_ref');
            $insert->execute([...$scope, $message, $limit, $start, $end]);
            $saved = self::campaign($pdo, $scope, true);
            if ($saved['message'] !== $message || (int) $saved['audience_limit'] !== $limit
                || (int) $saved['starts_at'] !== $start || (int) $saved['ends_at'] !== $end) {
                throw new DomainException('campaign_reference_conflict');
            }
            $exists = $pdo->prepare('SELECT 1 FROM checkout_campaign_member WHERE tenant_id=? AND bot_id=? AND campaign_ref=? LIMIT 1');
            $exists->execute($scope);
            if ($exists->fetchColumn() !== false) {
                return 'replayed';
            }
            if ($end <= time()) {
                throw new InvalidArgumentException('campaign_ended');
            }
            [$seller, $bot, $reference] = $scope;
            $audience = self::audience($pdo, $seller, $bot, $reference, $limit);
            if (count($audience) < 2) {
                throw new DomainException('campaign_needs_two_members');
            }
            $write = $pdo->prepare('INSERT INTO checkout_campaign_member (tenant_id,bot_id,campaign_ref,chat_id,consent_revision,state)
                VALUES (?,?,?,?,?,?)');
            foreach ($audience as $index => $member) {
                $write->execute([...$scope, $member['chat_id'], $member['revision'], $index % 2 === 0 ? 'pending' : 'control']);
            }
            return 'created';
        });
    }

    public static function stop(PDO $pdo, int $seller, string $bot, string $reference): void
    {
        $pdo->prepare('UPDATE checkout_campaign SET stopped_at=COALESCE(stopped_at,?) WHERE tenant_id=? AND bot_id=? AND campaign_ref=?')
            ->execute([time(), $seller, $bot, $reference]);
    }

    public static function dispatch(PDO $pdo, int $seller, string $bot, string $reference, callable $send): void
    {
        $scope = [$seller, $bot, $reference];
        for ($count = 0; $count < self::BATCH_SIZE; $count++) {
            $member = self::claim($pdo, $scope);
            if ($member === null) {
                return;
            }
            if ($member['claimed']) {
                self::sendClaimed($pdo, $scope, $member, $send);
            }
        }
    }

    public static function report(PDO $pdo, int $seller, string $bot, string $reference): array
    {
        $scope = [$seller, $bot, $reference];
        $campaign = self::campaign($pdo, $scope);
        $now = time();
        $state = match (true) {
            $campaign['stopped_at'] !== null => 'stopped',
            (int) $campaign['starts_at'] > $now => 'scheduled',
            (int) $campaign['ends_at'] <= $now => 'expired',
            default => 'open',
        };
        $read = $pdo->prepare("SELECT m.state, COUNT(*) AS members, SUM(EXISTS (
                SELECT 1 FROM checkout_seller_payment p
                JOIN checkout_seller_invoice i ON i.id=p.invoice_id
                JOIN checkout_draft d ON d.id=i.draft_id AND d.tenant_id=p.tenant_id AND d.final_price=p.amount_toman
                WHERE p.tenant_id=m.tenant_id AND d.customer_id=CAST(m.chat_id AS CHAR)
                    AND p.received_at >= ? AND p.received_at < ?
            )) AS purchases FROM checkout_campaign_member m WHERE m.tenant_id=? AND m.bot_id=? AND m.campaign_ref=?
            GROUP BY m.state");
        $read->execute([(int) $campaign['starts_at'], min((int) $campaign['ends_at'], $now), ...$scope]);
        $groups = ['control' => ['assigned' => 0, 'paidCustomers' => 0], 'treatment' => ['assigned' => 0, 'paidCustomers' => 0]];
        $statuses = array_fill_keys(['pending', 'sending', 'sent', 'review', 'opted_out', 'capped', 'closed'], 0);
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $group = $row['state'] === 'control' ? 'control' : 'treatment';
            $groups[$group]['assigned'] += (int) $row['members'];
            $groups[$group]['paidCustomers'] += (int) $row['purchases'];
            if ($group === 'treatment') {
                $statuses[$row['state']] = (int) $row['members'];
            }
        }
        return ['reference' => $reference, 'state' => $state, 'startsAt' => (int) $campaign['starts_at'],
            'endsAt' => (int) $campaign['ends_at'], 'groups' => $groups, 'delivery' => $statuses];
    }

    private static function audience(PDO $pdo, int $seller, string $bot, string $reference, int $limit): array
    {
        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\z/', $reference) || $limit < 2 || $limit > 10000) {
            throw new InvalidArgumentException('invalid_campaign_audience');
        }
        $read = $pdo->prepare("SELECT chat_id,revision FROM checkout_campaign_consent
            WHERE tenant_id=? AND bot_id=? AND subscribed=1
            ORDER BY SHA2(CONCAT(tenant_id, ':', bot_id, ':', ?, ':', chat_id),256), chat_id LIMIT $limit");
        $read->execute([$seller, $bot, $reference]);
        return $read->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function campaign(PDO $pdo, array $scope, bool $lock = false): array
    {
        $read = $pdo->prepare('SELECT message,audience_limit,starts_at,ends_at,stopped_at FROM checkout_campaign
            WHERE tenant_id=? AND bot_id=? AND campaign_ref=?' . ($lock ? ' FOR UPDATE' : ''));
        $read->execute($scope);
        return $read->fetch(PDO::FETCH_ASSOC) ?: throw new DomainException('campaign_not_found');
    }

    private static function consent(PDO $pdo, array $scope, bool $lock = false): ?array
    {
        $read = $pdo->prepare('SELECT subscribed,revision,last_attempt_at FROM checkout_campaign_consent
            WHERE tenant_id=? AND bot_id=? AND chat_id=?' . ($lock ? ' FOR UPDATE' : ''));
        $read->execute($scope);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function canSend(array $campaign, int $now): bool
    {
        return $campaign['stopped_at'] === null && $now >= (int) $campaign['starts_at'] && $now < (int) $campaign['ends_at'];
    }

    private static function hasConsent(?array $consent, array $member): bool
    {
        return (bool) ($consent['subscribed'] ?? false) && (int) $consent['revision'] === (int) $member['consent_revision'];
    }

    private static function claim(PDO $pdo, array $scope): ?array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($scope): ?array {
            $campaign = self::campaign($pdo, $scope, true);
            $now = time();
            if (!self::canSend($campaign, $now)) {
                return null;
            }
            $read = $pdo->prepare("SELECT chat_id,consent_revision FROM checkout_campaign_member
                WHERE tenant_id=? AND bot_id=? AND campaign_ref=? AND state='pending' ORDER BY chat_id LIMIT 1 FOR UPDATE");
            $read->execute($scope);
            $member = $read->fetch(PDO::FETCH_ASSOC);
            if ($member === false) {
                return null;
            }
            $chatScope = [$scope[0], $scope[1], $member['chat_id']];
            $consent = self::consent($pdo, $chatScope, true);
            $state = match (true) {
                !self::hasConsent($consent, $member) => 'opted_out',
                (int) $consent['last_attempt_at'] > $now - self::COOLDOWN => 'capped',
                default => 'sending',
            };
            if ($state === 'sending') {
                $pdo->prepare('UPDATE checkout_campaign_consent SET last_attempt_at=? WHERE tenant_id=? AND bot_id=? AND chat_id=?')
                    ->execute([$now, ...$chatScope]);
            }
            self::updateMember($pdo, $scope, $member['chat_id'], $state);
            return $member + ['claimed' => $state === 'sending'];
        });
    }

    private static function sendClaimed(PDO $pdo, array $scope, array $member, callable $send): void
    {
        Store::tx($pdo, static function (PDO $pdo) use ($scope, $member, $send): void {
            $campaign = self::campaign($pdo, $scope, true);
            $consent = self::consent($pdo, [$scope[0], $scope[1], $member['chat_id']], true);
            if (!self::hasConsent($consent, $member)) {
                $state = 'opted_out';
            } elseif (!self::canSend($campaign, time())) {
                $state = 'closed';
            } else {
                // Keep the consent lock through the bounded send. The committed claim survives a lost response or a crash.
                try {
                    $state = $send((int) $member['chat_id'], $campaign['message']) === true ? 'sent' : 'review';
                } catch (Throwable) {
                    $state = 'review';
                }
            }
            self::updateMember($pdo, $scope, $member['chat_id'], $state);
        });
    }

    private static function updateMember(PDO $pdo, array $scope, int|string $chat, string $state): void
    {
        $pdo->prepare('UPDATE checkout_campaign_member SET state=? WHERE tenant_id=? AND bot_id=? AND campaign_ref=? AND chat_id=?')
            ->execute([$state, ...$scope, $chat]);
    }
}
