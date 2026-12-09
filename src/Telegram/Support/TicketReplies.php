<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class TicketReplies
{
    /** Admin messages carry the customer's iduser too. A mixed Tracking has no reliable thread boundary. */
    public static function ownedThread(PDO $pdo, string $tracking, string $owner, bool $lock = false): ?array
    {
        if ($tracking === '' || $owner === '') {
            return null;
        }
        $query = $pdo->prepare('SELECT id, iduser, idsupport, name_departman, status, result
            FROM support_message WHERE Tracking = ? ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute([$tracking]);
        $messages = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            if ((string) $row['iduser'] !== $owner) {
                $query->closeCursor();
                return null;
            }
            $messages[(int) $row['id']] = $row;
        }
        if ($messages === []) {
            return null;
        }
        return ['root' => reset($messages), 'latest' => end($messages), 'messages' => $messages];
    }

    public static function record(PDO $pdo, string $tracking, string $owner, string $body, int $replyTo = 0, ?int $expectedRoot = null): string
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tracking, $owner, $body, $replyTo, $expectedRoot): string {
            $thread = self::ownedThread($pdo, $tracking, $owner, true);
            if ($thread === null || ($expectedRoot !== null && (int) $thread['root']['id'] !== $expectedRoot)
                || ($replyTo > 0 && !isset($thread['messages'][$replyTo]))) {
                return 'missing';
            }
            if ($thread['latest']['status'] === 'close') {
                return 'closed';
            }

            $ticket = $thread['root'];
            if ($replyTo > 0) {
                $insert = $pdo->prepare("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,time,status,reply_to_id)
                    VALUES (?,?,?,?,?,'user',?,'Customerresponse',?)");
                $insert->execute([$tracking, $ticket['idsupport'], $owner, $ticket['name_departman'], $body, date('Y/m/d H:i:s'), $replyTo]);
            } else {
                $insert = $pdo->prepare("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,time,status)
                    VALUES (?,?,?,?,?,'user',?,'Customerresponse')");
                $insert->execute([$tracking, $ticket['idsupport'], $owner, $ticket['name_departman'], $body, date('Y/m/d H:i:s')]);
            }
            self::updateStatus($pdo, $tracking, $owner, $thread, 'Customerresponse');
            return 'recorded';
        });
    }

    public static function close(PDO $pdo, string $tracking, string $owner): ?array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tracking, $owner): ?array {
            $thread = self::ownedThread($pdo, $tracking, $owner, true);
            if ($thread === null) {
                return null;
            }
            self::updateStatus($pdo, $tracking, $owner, $thread, 'close');
            return $thread['root'];
        });
    }

    private static function updateStatus(PDO $pdo, string $tracking, string $owner, array $thread, string $status): void
    {
        $pdo->prepare('UPDATE support_message SET status = ?
            WHERE Tracking = ? AND BINARY iduser = ? AND id BETWEEN ? AND ?')
            ->execute([$status, $tracking, $owner, $thread['root']['id'], $thread['latest']['id']]);
    }
}
