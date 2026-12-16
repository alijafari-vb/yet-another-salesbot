<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class TicketReplies
{
    public static function find(PDO $pdo, string $tracking): ?array
    {
        return self::root($pdo, $tracking);
    }

    public static function record(PDO $pdo, string $tracking, string $owner, string $body, int $replyTo = 0): string
    {
        return self::recordReply($pdo, $tracking, $owner, $body, $replyTo, false);
    }

    public static function recordStaff(PDO $pdo, string $tracking, string $owner, string $body, int $replyTo = 0): bool
    {
        return self::recordReply($pdo, $tracking, $owner, $body, $replyTo, true) === 'recorded';
    }

    private static function recordReply(PDO $pdo, string $tracking, string $owner, string $body, int $replyTo, bool $staff): string
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tracking, $owner, $body, $replyTo, $staff): string {
            $ticket = self::root($pdo, $tracking, true);
            if (!$ticket || (string) $ticket['iduser'] !== $owner) {
                return 'missing';
            }
            if (!$staff && self::currentStatus($pdo, $tracking, $owner) === 'close') {
                return 'closed';
            }
            if ($replyTo > 0) {
                $check = $pdo->prepare('SELECT 1 FROM support_message WHERE id = ? AND Tracking = ? AND iduser = ?');
                $check->execute([$replyTo, $tracking, $owner]);
                if ($check->fetchColumn() === false) {
                    $replyTo = 0;
                }
            }
            $status = $staff ? 'Answered' : 'Customerresponse';
            $params = [$tracking, $ticket['idsupport'], $owner, $ticket['name_departman'], $body,
                $staff ? 'admin' : 'user', date('Y/m/d H:i:s'), $status];
            $replyColumn = $replyTo > 0 ? ',reply_to_id' : '';
            $replyValue = $replyTo > 0 ? ',?' : '';
            if ($replyTo > 0) {
                $params[] = $replyTo;
            }
            $pdo->prepare("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,time,status$replyColumn)
                VALUES (?,?,?,?,?,?,?,?$replyValue)")->execute($params);
            self::updateStatus($pdo, $tracking, $owner, $status);
            return 'recorded';
        });
    }

    public static function close(PDO $pdo, string $tracking, string $owner): string
    {
        return self::transition($pdo, $tracking, $owner, true);
    }

    public static function reopen(PDO $pdo, string $tracking, string $owner): string
    {
        return self::transition($pdo, $tracking, $owner, false);
    }

    private static function transition(PDO $pdo, string $tracking, string $owner, bool $closing): string
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tracking, $owner, $closing): string {
            $ticket = self::root($pdo, $tracking, true);
            if (!$ticket || (string) $ticket['iduser'] !== $owner) {
                return 'missing';
            }
            if ((self::currentStatus($pdo, $tracking, $owner) === 'close') === $closing) {
                return 'unchanged';
            }
            self::updateStatus($pdo, $tracking, $owner, $closing ? 'close' : 'Answered');
            return 'changed';
        });
    }

    private static function root(PDO $pdo, string $tracking, bool $lock = false): ?array
    {
        // All writers serialize on the same first message before inspecting or changing the thread.
        $query = $pdo->prepare('SELECT iduser, idsupport, name_departman FROM support_message
            WHERE Tracking = ? ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$tracking]);
        return $query->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function currentStatus(PDO $pdo, string $tracking, string $owner): string
    {
        $query = $pdo->prepare('SELECT status FROM support_message WHERE Tracking = ? AND iduser = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $query->execute([$tracking, $owner]);
        return (string) $query->fetchColumn();
    }

    private static function updateStatus(PDO $pdo, string $tracking, string $owner, string $status): void
    {
        $pdo->prepare('UPDATE support_message SET status = ? WHERE Tracking = ? AND iduser = ?')->execute([$status, $tracking, $owner]);
    }
}
