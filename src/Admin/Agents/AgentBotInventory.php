<?php

declare(strict_types=1);

namespace Faoxima\Admin\Agents;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Read-only projection of legacy registration evidence for the installation administrator. */
final class AgentBotInventory
{
    public const PAGE_SIZE = 20;
    private const HANDLE_KEY = 'CAST(LOWER(CONVERT(username USING ascii)) AS BINARY)';
    private const OWNER_KEY = 'CAST(id_user AS BINARY)';

    /** @return array{handle: string, owner: string} */
    public static function filters(array $query): array
    {
        $handle = array_key_exists('handle', $query) ? $query['handle'] : '';
        $owner = array_key_exists('owner', $query) ? $query['owner'] : '';
        if (!is_string($handle) || ($handle !== '' && (strlen($handle) > 33
            || preg_match('/\A@?[A-Za-z0-9_]{5,32}\z/', $handle) !== 1))) {
            throw new InvalidArgumentException('Invalid recorded bot handle filter.');
        }
        if (!is_string($owner) || ($owner !== '' && self::positiveId($owner, 20) === null)) {
            throw new InvalidArgumentException('Invalid recorded owner filter.');
        }

        return ['handle' => strtolower(ltrim($handle, '@')), 'owner' => $owner];
    }

    /** Invalid filters fail before SQL. Native read failures stay distinct from an empty result. */
    public static function page(PDO $pdo, mixed $requestedPage, array $query = []): array
    {
        $filters = self::filters($query);
        $predicates = [];
        $params = [];
        foreach (['handle' => self::HANDLE_KEY, 'owner' => self::OWNER_KEY] as $filter => $key) {
            if ($filters[$filter] !== '') {
                $predicates[] = $key . ' = ?';
                $params[] = $filters[$filter];
            }
        }
        $where = $predicates === [] ? '' : ' WHERE ' . implode(' AND ', $predicates);
        $countSql = 'SELECT COUNT(*) FROM botsaz' . $where;
        if ($where === '') {
            $count = $pdo->query($countSql);
        } else {
            $count = $pdo->prepare($countSql);
            if ($count === false || !$count->execute($params)) {
                throw new RuntimeException('Inventory count failed.');
            }
        }
        $total = $count === false ? false : $count->fetchColumn();
        if ($total === false) {
            throw new RuntimeException('Inventory count failed.');
        }
        $total = (int) $total;
        $pages = max(1, intdiv($total + self::PAGE_SIZE - 1, self::PAGE_SIZE));
        $page = is_string($requestedPage) && preg_match('/\A[0-9]{1,10}\z/', $requestedPage) === 1
            ? min($pages, max(1, (int) $requestedPage)) : 1;
        if ($total === 0) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        }

        $statement = $pdo->prepare('SELECT id, id_user, username, time FROM botsaz' . $where . ' ORDER BY id DESC LIMIT ? OFFSET ?');
        if ($statement === false) {
            throw new RuntimeException('Inventory listing failed.');
        }
        foreach ($params as $index => $value) {
            $statement->bindValue($index + 1, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(count($params) + 1, self::PAGE_SIZE, PDO::PARAM_INT);
        $statement->bindValue(count($params) + 2, ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        if (!$statement->execute()) {
            throw new RuntimeException('Inventory listing failed.');
        }

        $rows = [];
        $handles = [];
        $owners = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $record) {
            $id = self::positiveId($record['id'], 10);
            $owner = self::positiveId($record['id_user'], 20);
            $handle = is_string($record['username']) && preg_match('/\A[A-Za-z0-9_]{5,32}\z/', $record['username']) === 1
                ? $record['username'] : null;
            $rows[] = ['id' => $id, 'owner' => $owner, 'handle' => $handle, 'time' => self::recordedTime($record['time'])];
            if ($handle !== null) {
                $handles[] = strtolower($handle);
            }
            if ($owner !== null) {
                $owners[] = $owner;
            }
        }

        $duplicateHandles = self::duplicates($pdo, self::HANDLE_KEY, $handles);
        $duplicateOwners = self::duplicates($pdo, self::OWNER_KEY, $owners);
        foreach ($rows as &$row) {
            $row['duplicateHandle'] = $row['handle'] !== null && isset($duplicateHandles[':' . strtolower($row['handle'])]);
            $row['duplicateOwner'] = $row['owner'] !== null && isset($duplicateOwners[':' . $row['owner']]);
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    private static function positiveId(mixed $value, int $maxDigits): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && strlen($value) <= $maxDigits && preg_match('/\A[1-9][0-9]*\z/', $value) === 1 ? $value : null;
    }

    private static function recordedTime(mixed $value): ?string
    {
        // The legacy writer stores a wall-clock string without an offset.
        if (!is_string($value) || preg_match('~\A([0-9]{4})/([0-9]{2})/([0-9]{2}) (?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]\z~', $value, $date) !== 1
            || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            return null;
        }

        return $value;
    }

    private static function duplicates(PDO $pdo, string $expression, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $keys = array_values(array_unique($keys, SORT_STRING));
        $params = implode(', ', array_fill(0, count($keys), '?'));
        $statement = $pdo->prepare("SELECT $expression FROM botsaz WHERE $expression IN ($params)
            GROUP BY $expression HAVING COUNT(*) > 1");
        if ($statement === false || !$statement->execute($keys)) {
            throw new RuntimeException('Inventory duplicate evidence failed.');
        }

        return array_fill_keys(array_map(static fn (string $key): string => ':' . $key, $statement->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
