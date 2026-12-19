<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Support;

use PDO;

final class TicketInbox
{
    public static function forCustomer(PDO $pdo, string $owner, int $limit, int $offset = 0): array
    {
        // Upgraded threads can have different statuses on older messages.
        $query = $pdo->prepare('SELECT page.*, latest.status FROM (
            SELECT Tracking, name_departman, MAX(id) AS last_id, MAX(time) AS last_time, COUNT(*) AS cnt
            FROM support_message WHERE iduser = :owner
            GROUP BY Tracking, name_departman ORDER BY last_id DESC LIMIT :limit OFFSET :offset
        ) page JOIN support_message latest ON latest.id = page.last_id ORDER BY page.last_id DESC');
        $query->bindValue(':owner', $owner, PDO::PARAM_STR);
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }
}
