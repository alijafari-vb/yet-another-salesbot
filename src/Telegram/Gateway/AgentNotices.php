<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Gateway;

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;

/** Main web and Mini App applications only. The native bot notifies its own admins. */
final class AgentNotices
{
    private static function scope(): ?array
    {
        if (getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) !== 'primary') return null;
        $channels = json_decode(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($db ?? null) ?: '{}', true);
        $main = $channels['primary'] ?? null;
        if (!is_int($main['sellerId'] ?? null) || $main['sellerId'] < 1 || !is_string($main['botToken'] ?? null)
            || !preg_match('/^([1-9][0-9]{0,15}):/', $main['botToken'], $bot)
            || array_intersect(['managedOwner', 'registrationOwner', 'publicationSource', 'cardOwner'], array_keys($main))) {
            return null;
        }
        return [$main['sellerId'], $bot[1]];
    }

    private static function testers(): array
    {
        $config = json_decode(getenv('FAOXIMA_STAGING_TELEGRAM_TESTERS', true) ?: '{}', true);
        $ids = $config['primary'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 100) return [];
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,15}$/D', $id) || (int) $id > 9007199254740991) return [];
        }
        return $ids;
    }

    public static function enabled(string $channel, array $peer): bool
    {
        return $channel === 'primary' && ($peer['primaryMiniApp'] ?? false) === true
            && self::scope() !== null && self::testers() !== [];
    }

    /** Called before the application transaction. Never issue DDL during a debit. */
    public static function prepare(PDO $db): void
    {
        if (self::scope() === null || !self::testers()) return;
        try {
            $db->query('SELECT notice_id FROM agent_request_notice LIMIT 0');
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
            $db->exec("CREATE TABLE IF NOT EXISTS agent_request_notice (
                notice_id BINARY(16) PRIMARY KEY, request_token CHAR(20) CHARACTER SET ascii NOT NULL,
                tenant_id BIGINT UNSIGNED NOT NULL, bot_id BIGINT UNSIGNED NOT NULL,
                chat_id BIGINT UNSIGNED NOT NULL, claim BINARY(16) NULL,
                state ENUM('pending','sending','sent','review') NOT NULL DEFAULT 'pending',
                updated_at BIGINT UNSIGNED NOT NULL,
                UNIQUE KEY recipient(request_token,chat_id), KEY queue(tenant_id,bot_id,state,updated_at)
            ) ENGINE=InnoDB");
        }
    }

    private static function recipients(PDO $db, bool $lock = false): array
    {
        $ids = self::testers();
        if (!$ids) return [];
        $slots = implode(',', array_fill(0, count($ids), '?'));
        $read = $db->prepare("SELECT id_admin, rule FROM admin WHERE id_admin IN ($slots)" . ($lock ? ' FOR UPDATE' : ''));
        $read->execute($ids);
        $result = [];
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $admin) {
            $id = (string) $admin['id_admin'];
            if (in_array($id, $ids, true) && WebAccess::allowsRole($admin, ['administrator'], $GLOBALS['adminnumber'] ?? null)) {
                $result[] = $id;
            }
        }
        return $result;
    }

    public static function enqueue(PDO $db, string $token, ?array $webScope): void
    {
        $scope = self::scope();
        if (!$scope || ($webScope !== null && $webScope !== [$scope[0], 'primary', $scope[1]])) return;
        if (!$db->inTransaction()) throw new \LogicException('Agent notice requires the application transaction');
        foreach (self::recipients($db) as $chat) {
            $db->prepare('INSERT INTO agent_request_notice
                (notice_id,request_token,tenant_id,bot_id,chat_id,updated_at) VALUES (UNHEX(?),?,?,?,?,?)')
                ->execute([bin2hex(random_bytes(16)), $token, ...$scope, $chat, time()]);
        }
    }

    private const WAITING = " FROM agent_request_notice n
        JOIN agent_request_finance f ON f.token=n.request_token
        JOIN Requestagent r ON BINARY r.id=BINARY f.user_id AND BINARY r.time=BINARY CAST(f.requested_at AS CHAR)
        WHERE n.tenant_id=? AND n.bot_id=? AND n.state='pending' AND f.outcome='waiting' AND r.status='waiting'";

    public static function pending(PDO $db): array
    {
        $scope = self::scope();
        if (!$scope) return [];
        $ids = self::recipients($db);
        if (!$ids) return [];
        $slots = implode(',', array_fill(0, count($ids), '?'));
        try {
            $q = $db->prepare("SELECT CONCAT('agent:',LOWER(HEX(n.notice_id)))" . self::WAITING .
                " AND n.chat_id IN ($slots) ORDER BY n.updated_at,n.notice_id LIMIT 20");
            $q->execute([...$scope, ...$ids]);
            return $q->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
            return []; // No application has provisioned the queue yet.
        }
    }

    public static function claim(PDO $db, string $id): ?array
    {
        $scope = self::scope();
        if (!$scope) return null;
        return Store::tx($db, static function () use ($db, $scope, $id): ?array {
            $read = $db->prepare('SELECT n.chat_id' . self::WAITING . ' AND n.notice_id=UNHEX(?) FOR UPDATE');
            $read->execute([...$scope, substr($id, 6)]);
            $chat = $read->fetchColumn();
            if (!$chat || !in_array((string) $chat, self::recipients($db, true), true)) return null;
            $claim = bin2hex(random_bytes(16));
            $db->prepare("UPDATE agent_request_notice SET state='sending',claim=UNHEX(?),updated_at=? WHERE notice_id=UNHEX(?)")
                ->execute([$claim, time(), substr($id, 6)]);
            return ['claim' => $claim, 'chatId' => (int) $chat, 'kind' => 'agent'];
        });
    }

    public static function ack(PDO $db, string $id, string $claim, string $outcome): bool
    {
        $scope = self::scope();
        if (!$scope || !in_array($outcome, ['sent', 'review'], true)) return false;
        $q = $db->prepare("UPDATE agent_request_notice SET state=?,claim=NULL,updated_at=?
            WHERE tenant_id=? AND bot_id=? AND notice_id=UNHEX(?) AND state='sending' AND claim=UNHEX(?)");
        $q->execute([$outcome, time(), ...$scope, substr($id, 6), $claim]);
        return $q->rowCount() === 1;
    }
}
