<?php

declare(strict_types=1);

namespace Faoxima\Support;

use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Orders\Checkout\SellerMembership;
use PDO;

final class StorefrontTickets
{
    /** A null customer denotes a support operator authenticated for this seller. */
    public function __construct(private PDO $pdo, private int $seller, private ?string $customer, private ?string $linked = null,
        private ?string $operator = null)
    {
    }

    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS storefront_ticket (
                tenant_id BIGINT UNSIGNED NOT NULL,
                id VARBINARY(32) NOT NULL,
                customer_id VARBINARY(80) NOT NULL,
                subject VARCHAR(160) NOT NULL,
                closed TINYINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id, id),
                KEY idx_storefront_ticket_customer (tenant_id, customer_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS storefront_ticket_message (
                position BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                tenant_id BIGINT UNSIGNED NOT NULL,
                ticket_id VARBINARY(32) NOT NULL,
                id VARBINARY(32) NOT NULL,
                author ENUM('customer','seller') NOT NULL,
                body TEXT NOT NULL,
                attachment_type VARCHAR(32) NULL,
                attachment MEDIUMBLOB NULL,
                UNIQUE KEY uq_storefront_message (tenant_id, ticket_id, id),
                KEY idx_storefront_message_thread (tenant_id, ticket_id, position),
                CONSTRAINT fk_storefront_message_ticket FOREIGN KEY (tenant_id, ticket_id)
                    REFERENCES storefront_ticket (tenant_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ];
    }

    public function listing(string $after, int $size = 50): array
    {
        if ($size < 1 || $size > 50) throw new \InvalidArgumentException('Invalid ticket page size');
        [$scope, $params] = $this->scope();
        $rows = $this->query("SELECT id, subject, closed FROM storefront_ticket
            WHERE $scope AND id > ? ORDER BY id LIMIT " . ($size + 1), [...$params, $after])->fetchAll(PDO::FETCH_ASSOC);
        $items = array_slice($rows, 0, $size);
        return ['items' => array_map(self::view(...), $items), 'next' => count($rows) > $size ? $items[$size - 1]['id'] : null];
    }

    public function thread(string $id, string $after, bool $newestFirst = false): ?array
    {
        $ticket = $this->ticket($id);
        if ($ticket === null) {
            return null;
        }
        $params = [$this->seller, $id];
        $cursor = '';
        if ($after !== '0') {
            $cursor = $newestFirst ? ' AND position < ?' : ' AND position > ?';
            $params[] = $after;
        }
        $order = $newestFirst ? 'DESC LIMIT 2' : 'ASC LIMIT 51';
        $size = $newestFirst ? 1 : 50;
        $rows = $this->query("SELECT position, id, author, body, attachment_type FROM storefront_ticket_message
            WHERE tenant_id = ? AND ticket_id = ? $cursor ORDER BY position $order", $params)->fetchAll(PDO::FETCH_ASSOC);
        $items = array_slice($rows, 0, $size);
        return self::view($ticket) + ['messages' => array_map(static fn (array $row): array => [
            'id' => $row['id'], 'author' => $row['author'], 'body' => $row['body'],
            'attachmentType' => $row['attachment_type'],
        ], $items), 'next' => count($rows) > $size ? (string) $items[$size - 1]['position'] : null];
    }

    public function attachment(string $id, string $messageId): ?array
    {
        [$scope, $params] = $this->scope('t.');
        $row = $this->query("SELECT m.attachment, m.attachment_type FROM storefront_ticket t
            JOIN storefront_ticket_message m ON m.tenant_id = t.tenant_id AND m.ticket_id = t.id
            WHERE $scope AND t.id = ? AND m.id = ? AND m.attachment_type IS NOT NULL",
            [...$params, $id, $messageId])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function create(string $id, string $subject, string $body, ?array $attachment): string
    {
        if ($this->customer === null) {
            return 'missing';
        }
        return Store::tx($this->pdo, function () use ($id, $subject, $body, $attachment): string {
            $this->query('INSERT INTO storefront_ticket (tenant_id, id, customer_id, subject) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE id = id', [$this->seller, $id, $this->customer, $subject]);
            $ticket = $this->ticket($id, true);
            if ($ticket === null || $ticket['subject'] !== $subject) {
                return $ticket === null ? 'missing' : 'conflict';
            }
            return $this->record($id, $id, $body, $attachment, false);
        });
    }

    // A handoff can commit between authenticating the request and writing a reply.
    private function canWrite(): bool
    {
        if ($this->customer !== null) return true;
        $role = SellerMembership::tenant($this->pdo, $this->seller, true)['support'] ?? 'seller';
        return $role === ($this->operator ?? 'seller');
    }

    public function reply(string $id, string $messageId, string $body, ?array $attachment): string
    {
        if ($id === $messageId) {
            return 'conflict';
        }
        return Store::tx($this->pdo, function () use ($id, $messageId, $body, $attachment): string {
            if (!$this->canWrite()) return 'missing';
            $ticket = $this->ticket($id, true);
            return $ticket === null ? 'missing' : $this->record($id, $messageId, $body, $attachment, (bool) $ticket['closed']);
        });
    }

    public function close(string $id): string
    {
        [$scope, $params] = $this->scope();
        return Store::tx($this->pdo, function () use ($id, $scope, $params): string {
            if (!$this->canWrite() || $this->ticket($id, true) === null) {
                return 'missing';
            }
            $this->query("UPDATE storefront_ticket SET closed = 1 WHERE $scope AND id = ?", [...$params, $id]);
            return 'closed';
        });
    }

    private function record(string $id, string $messageId, string $body, ?array $attachment, bool $closed): string
    {
        $author = $this->customer === null ? 'seller' : 'customer';
        $type = $attachment['type'] ?? null;
        $bytes = $attachment['bytes'] ?? null;
        $existing = $this->query('SELECT author, body, attachment_type, attachment FROM storefront_ticket_message
            WHERE tenant_id = ? AND ticket_id = ? AND id = ?', [$this->seller, $id, $messageId])->fetch(PDO::FETCH_ASSOC);
        if ($existing !== false) {
            return $existing === ['author' => $author, 'body' => $body, 'attachment_type' => $type, 'attachment' => $bytes]
                ? 'replayed' : 'conflict';
        }
        if ($closed) {
            return 'conflict';
        }
        $this->query('INSERT INTO storefront_ticket_message
            (tenant_id, ticket_id, id, author, body, attachment_type, attachment) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$this->seller, $id, $messageId, $author, $body, $type, $bytes]);
        return 'recorded';
    }

    private function ticket(string $id, bool $lock = false): ?array
    {
        [$scope, $params] = $this->scope();
        $ticket = $this->query("SELECT id, subject, closed FROM storefront_ticket WHERE $scope AND id = ?" . ($lock ? ' FOR UPDATE' : ''),
            [...$params, $id])->fetch(PDO::FETCH_ASSOC);
        return $ticket === false ? null : $ticket;
    }

    private function scope(string $prefix = ''): array
    {
        return $this->customer === null ? ["{$prefix}tenant_id = ?", [$this->seller]]
            : ["{$prefix}tenant_id = ? AND {$prefix}customer_id IN (?, ?)", [$this->seller, $this->customer, $this->linked ?? $this->customer]];
    }

    private function query(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private static function view(array $row): array
    {
        return ['id' => $row['id'], 'subject' => $row['subject'], 'closed' => (bool) $row['closed']];
    }
}
