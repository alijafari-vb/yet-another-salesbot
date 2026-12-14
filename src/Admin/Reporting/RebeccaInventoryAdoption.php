<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Services\Panels\Drivers\Rebecca;
use LogicException;
use PDO;
use RuntimeException;

/** Adoption review and the explicitly staged marker. Shared-panel confirmation has no write authority. */
final class RebeccaInventoryAdoption
{
    private const TABLE = 'admin_manual_rebecca_adoption';

    public static function install(PDO $pdo): void
    {
        if ($pdo->inTransaction()) throw new LogicException('inventory_adoption_schema_transaction');
        if ($pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
            subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            panel_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            provider_id VARCHAR(19) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            adopted_at BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_amra_identity (panel_code, provider_id)
        ) ENGINE=InnoDB') === false || self::schema($pdo) !== 'ready') {
            throw new RuntimeException('inventory_adoption_schema_unavailable');
        }
    }

    /** Re-read the selected stable account and local candidates without acquiring write authority. */
    public static function preview(PDO $pdo, string $panelCode, string $id, string $expectedUsername): array
    {
        $current = RebeccaInventory::account($pdo, $panelCode, $id);
        if (!$current['ok']) return $current;
        $account = $current['accounts'][0];
        if ($account['username'] !== $expectedUsername) return ['ok' => false, 'reason' => 'stale_selection'];
        return ['ok' => true, 'account' => $account, 'panel_name' => $current['panel_name'],
            'reason' => $account['classification'] === 'unbound' ? 'exclusive_boundary_unverified' : 'local_evidence_blocks'];
    }

    /** Reuse the legacy query when the optional marker is wholly absent or incompatible. */
    public static function visibilitySql(PDO $pdo): ?string
    {
        if (self::schema($pdo) !== 'ready') return null;
        return "(x.source_invoice IS NULL AND EXISTS (SELECT 1 FROM " . self::TABLE . " adopted
            WHERE adopted.subscription_id=x.id AND BINARY adopted.panel_code=BINARY x.panel_code
                AND BINARY adopted.provider_id=BINARY x.provider_id
                AND adopted.subscription_id REGEXP '^[0-9a-f]{16}$'
                AND adopted.panel_code REGEXP '^[A-Za-z0-9._-]{1,64}$'
                AND adopted.provider_id REGEXP '^[1-9][0-9]{0,18}$'
                AND (CHAR_LENGTH(adopted.provider_id)<19 OR adopted.provider_id<='9223372036854775807')
                AND adopted.actor_id REGEXP '^[A-Za-z0-9][A-Za-z0-9:_.-]{0,31}$'
                AND adopted.adopted_at>0))";
    }

    /** Marker provenance only. A matching marker does not establish a claim or enable adoption. */
    public static function reviewMarkers(PDO $pdo, array $subscriptionIds): array
    {
        $state = self::schema($pdo);
        if ($state !== 'ready' || $subscriptionIds === []) return ['state' => $state, 'markers' => []];
        $marks = implode(',', array_fill(0, count($subscriptionIds), '?'));
        $stmt = $pdo->prepare('SELECT subscription_id, panel_code, provider_id, CAST(adopted_at AS CHAR) AS adopted_at,
            actor_id REGEXP \'^[A-Za-z0-9][A-Za-z0-9:_.-]{0,31}$\' AS has_actor
            FROM ' . self::TABLE . " WHERE subscription_id IN ($marks)");
        if ($stmt === false || !$stmt->execute($subscriptionIds)) throw new RuntimeException('inventory_adoption_marker_read_failed');
        return ['state' => $state, 'markers' => array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'subscription_id')];
    }

    public static function markerMatches(array $row, string $code, string $id): bool
    {
        return $row['panel_code'] === $code && $row['provider_id'] === $id && Rebecca::canonicalUserId($id) === $id
            && (int) $row['has_actor'] === 1 && $row['adopted_at'] !== '0';
    }

    public static function provenance(array $markers, ?string $subscription, string $code, ?string $id): array
    {
        if ($markers['state'] !== 'ready') return ['state' => 'unverified', 'at' => null];
        $row = $markers['markers'][$subscription] ?? null;
        if ($row === null) return ['state' => $subscription === null ? 'unverified' : 'absent', 'at' => null];
        return $id !== null && self::markerMatches($row, $code, $id)
            ? ['state' => 'observed', 'at' => $row['adopted_at']]
            : ['state' => 'conflict', 'at' => null];
    }

    private static function schema(PDO $pdo): string
    {
        $stmt = $pdo->prepare('SELECT t.ENGINE, c.COLUMN_NAME, c.DATA_TYPE, c.CHARACTER_MAXIMUM_LENGTH, c.COLLATION_NAME,
            c.IS_NULLABLE, c.COLUMN_TYPE FROM information_schema.TABLES t
            LEFT JOIN information_schema.COLUMNS c USING (TABLE_SCHEMA, TABLE_NAME)
            WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=? LIMIT 6');
        if ($stmt === false || !$stmt->execute([self::TABLE])) return 'incompatible';
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) return 'absent';

        $columns = [
            'subscription_id' => ['char', 16],
            'panel_code' => ['varchar', 64],
            'provider_id' => ['varchar', 19],
            'actor_id' => ['varchar', 32],
        ];
        if (count($rows) !== count($columns) + 1) return 'incompatible';
        foreach ($rows as $row) {
            if ($row['ENGINE'] !== 'InnoDB' || $row['IS_NULLABLE'] !== 'NO') return 'incompatible';
            if ($row['COLUMN_NAME'] === 'adopted_at') {
                if ($row['DATA_TYPE'] !== 'bigint' || !str_contains($row['COLUMN_TYPE'], 'unsigned')) return 'incompatible';
                continue;
            }
            if (($columns[$row['COLUMN_NAME']] ?? null) !== [$row['DATA_TYPE'], (int) $row['CHARACTER_MAXIMUM_LENGTH']]
                || $row['COLLATION_NAME'] !== 'ascii_bin') return 'incompatible';
        }

        $stmt = $pdo->prepare('SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME, SEQ_IN_INDEX');
        if ($stmt === false || !$stmt->execute([self::TABLE])) return 'incompatible';
        $unique = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $index) {
            if ($index['SUB_PART'] === null) $unique[$index['INDEX_NAME']][(int) $index['SEQ_IN_INDEX']] = $index['COLUMN_NAME'];
        }
        return ($unique['PRIMARY'] ?? null) === [1 => 'subscription_id']
            && in_array([1 => 'panel_code', 2 => 'provider_id'], $unique, true) ? 'ready' : 'incompatible';
    }
}
