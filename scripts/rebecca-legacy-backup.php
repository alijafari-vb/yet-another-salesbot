<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;

/** Reads narrowly scoped SQL dump rows as data. Backup statements never reach a database. */
final class LegacyRebeccaBackup
{
    private const TABLES = ['invoice' => 'id_invoice', 'admin_manual_subscription' => 'id'];
    private const LINE_LIMIT = 8388608;
    private const BYTE_LIMIT = 268435456;

    public static function scan(string $directory, string $schema, array $wanted): array
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            return ['status' => 'backup_unavailable', 'rows' => []];
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        $files->setMaxDepth(2);
        $paths = [];
        foreach ($files as $file) {
            if (!$file->isLink() && $file->isFile() && preg_match('/\.(?:sql(?:\.gz)?|zip)\z/i', $file->getFilename())) {
                $paths[] = $file->getPathname();
                if (count($paths) > 16) {
                    return ['status' => 'backup_file_limit', 'rows' => []];
                }
            }
        }
        sort($paths, SORT_STRING);
        $rows = [];
        $scanned = 0;
        $partial = false;
        $bytes = 0;
        $deadline = hrtime(true) + 35_000_000_000;
        foreach ($paths as $path) {
            if (str_ends_with(strtolower($path), '.zip')) {
                if (!class_exists(ZipArchive::class)) {
                    $partial = true;
                    continue;
                }
                $zip = new ZipArchive();
                if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                    $partial = true;
                    continue;
                }
                try {
                    if ($zip->numFiles > 512) {
                        $partial = true;
                        continue;
                    }
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $name = $zip->getNameIndex($i);
                        if (!is_string($name) || !str_ends_with(strtolower($name), '.sql')) {
                            continue;
                        }
                        $stream = $zip->getStreamIndex($i);
                        self::consume($stream, $schema, $wanted, $rows, $bytes, $deadline, $scanned, $partial);
                    }
                } finally {
                    $zip->close();
                }
            } else {
                $stream = fopen(str_ends_with(strtolower($path), '.gz') ? 'compress.zlib://' . $path : $path, 'rb');
                self::consume($stream, $schema, $wanted, $rows, $bytes, $deadline, $scanned, $partial);
            }
            if ($bytes >= self::BYTE_LIMIT || hrtime(true) > $deadline) {
                $partial = true;
                break;
            }
        }
        return ['status' => $partial ? 'backup_scan_partial' : ($scanned ? 'backup_scanned' : 'backup_sql_not_found'), 'rows' => $rows];
    }

    private static function consume(mixed $stream, string $schema, array $wanted, array &$rows, int &$bytes,
        int $deadline, int &$scanned, bool &$partial): void
    {
        if (!is_resource($stream)) {
            $partial = true;
            return;
        }
        try {
            $scanned += (int) self::readDump($stream, $schema, $wanted, $rows, $bytes, $deadline);
        } catch (RuntimeException) {
            $partial = true;
        } finally {
            fclose($stream);
        }
    }

    private static function readDump($stream, string $schema, array $wanted, array &$rows, int &$bytes, int $deadline): bool
    {
        $columns = [];
        $currentSchema = $schema;
        $create = null;
        $recognized = false;
        while (($line = fgets($stream, self::LINE_LIMIT)) !== false) {
            $bytes += strlen($line);
            if ($bytes >= self::BYTE_LIMIT || hrtime(true) > $deadline || (strlen($line) >= self::LINE_LIMIT - 1
                && !str_ends_with($line, "\n"))) {
                throw new RuntimeException('backup_scan_limit');
            }
            if (preg_match('/^\s*USE\s+`([^`]+)`\s*;/i', $line, $match)) {
                $currentSchema = $match[1];
                $columns = [];
                $create = null;
                continue;
            }
            if ($currentSchema !== $schema) {
                continue;
            }
            if (preg_match('/^\s*(?:\/\*!\d+\s+)?SET\b.*\bNO_BACKSLASH_ESCAPES\b/i', $line)) {
                throw new RuntimeException('backup_sql_mode_unrecognized');
            }
            if (preg_match('/^\s*CREATE TABLE (?:IF NOT EXISTS )?`(invoice|admin_manual_subscription)`\s*\(/i', $line, $match)) {
                $create = strtolower($match[1]);
                $columns[$create] = [];
                continue;
            }
            if ($create !== null) {
                if (preg_match('/^\s+`([a-z0-9_]+)`\s+/i', $line, $match)) {
                    $columns[$create][] = strtolower($match[1]);
                } elseif (str_starts_with(ltrim($line), ')')) {
                    $create = null;
                }
            }
            if (!preg_match('/^\s*INSERT\s+INTO\s+`(invoice|admin_manual_subscription)`\s*(?:\(([^()]*)\))?\s*VALUES\s*/i', $line, $match)) {
                continue;
            }
            $table = strtolower($match[1]);
            if (empty($wanted[$table])) {
                continue;
            }
            preg_match_all('/`([a-z0-9_]+)`/i', $match[2] ?? '', $keys);
            $names = $keys[1] === [] ? ($columns[$table] ?? []) : array_map(strtolower(...), $keys[1]);
            $keyIndex = array_search(self::TABLES[$table], $names, true);
            if ($keyIndex === false) {
                throw new RuntimeException('backup_columns_unavailable');
            }
            $recognized = true;
            foreach (self::tuples($line, strlen($match[0]), count($names)) as $values) {
                $id = $values[$keyIndex];
                if ($id === null || !isset($wanted[$table][$id])) {
                    continue;
                }
                $row = array_intersect_key(array_combine($names, $values), array_flip([
                    'id_invoice', 'id_user', 'username', 'service_location', 'time_sell', 'user_info',
                    'id', 'panel_code', 'panel_name', 'source_invoice', 'created_at', 'provider_id', 'link',
                ]));
                $rows[$table][$id][hash('sha256', serialize($row))] = $row;
                if (count($rows[$table][$id]) > 12) {
                    throw new RuntimeException('backup_row_limit');
                }
            }
        }
        return $recognized;
    }

    private static function tuples(string $line, int $offset, int $columns): Generator
    {
        while (preg_match('/\G\s*\(/A', $line, $open, 0, $offset)) {
            $offset += strlen($open[0]);
            $values = [];
            for ($i = 0; $i < $columns; $i++) {
                if (!preg_match(<<<'REGEX'
~\G\s*('(?:[^'\\]++|\\.|'')*'|NULL|0x[0-9a-f]+|[+-]?\d+(?:\.\d+)?(?:e[+-]?\d+)?)\s*([,)])~is
REGEX, $line, $value, 0, $offset) || $value[2] !== ($i === $columns - 1 ? ')' : ',')) {
                    throw new RuntimeException('backup_tuple_unrecognized');
                }
                $offset += strlen($value[0]);
                $raw = $value[1];
                $values[] = $raw[0] === "'" ? strtr(substr($raw, 1, -1), [
                    "''" => "'", "\\'" => "'", '\\"' => '"', '\\\\' => '\\', '\\n' => "\n", '\\r' => "\r",
                    '\\0' => "\0", '\\b' => "\x08", '\\t' => "\t", '\\Z' => "\x1a",
                ]) : match (true) {
                    strtoupper($raw) === 'NULL' => null,
                    str_starts_with(strtolower($raw), '0x') => hex2bin(substr($raw, 2)) ?: null,
                    default => $raw,
                };
            }
            yield $values;
            if (preg_match('/\G\s*;/A', $line, $end, 0, $offset)) {
                return;
            }
            if (!preg_match('/\G\s*,/A', $line, $comma, 0, $offset)) {
                break;
            }
            $offset += strlen($comma[0]);
        }
        throw new RuntimeException('backup_insert_unrecognized');
    }
}

/** Backup evidence is projected in memory and rechecked with the same live ownership guard. */
function legacyReviewBackup(PDO $pdo, string $schema, string $directory, array $cases): array
{
    $wanted = [];
    foreach ($cases as [, $kind, $row]) {
        $invoice = $kind === Claims::INVOICE;
        $wanted[$invoice ? 'invoice' : 'admin_manual_subscription'][$row[$invoice ? 'id_invoice' : 'id']] = true;
    }
    try {
        $backup = $cases === [] ? ['status' => 'no_blocked_ownership_cases', 'rows' => []]
            : LegacyRebeccaBackup::scan($directory, $schema, $wanted);
    } catch (Throwable) {
        $backup = ['status' => 'backup_scan_failed', 'rows' => []];
    }
    $groups = [];
    $deadline = hrtime(true) + 60_000_000_000;
    foreach ($cases as [$claims, $kind, $row, $reason]) {
        $invoice = $kind === Claims::INVOICE;
        $id = (string) $row[$invoice ? 'id_invoice' : 'id'];
        $history = $backup['rows'][$invoice ? 'invoice' : 'admin_manual_subscription'][$id] ?? [];
        try {
            $evidence = legacyBackupIssuance($pdo, $kind, $row);
        } catch (Throwable) {
            $evidence = ['issuance_lookup_unavailable'];
        }
        try {
            $evidence = [...$evidence, ...$claims->legacyAuditOwnership($kind, $row, $reason, $deadline)];
        } catch (Throwable) {
            $evidence[] = 'provider_diagnostic_unavailable';
        }
        try {
            $evidence[] = legacyBackupDisposition($claims, $kind, $row, $reason, $history, $backup['status'], $deadline);
        } catch (Throwable) {
            $evidence[] = 'ownership_recheck_unavailable';
        }
        $code = $reason . '|' . implode('|', $evidence);
        $groups[$code] ??= ['reason' => $reason, 'evidence' => $evidence, 'count' => 0];
        $groups[$code]['count']++;
    }
    ksort($groups);
    return ['snapshot' => $backup['status'], 'cases' => count($cases), 'findings' => array_values($groups)];
}

function legacyBackupIssuance(PDO $pdo, string $kind, array $row): array
{
    $issued = [];
    if ($kind === Claims::INVOICE) {
        $id = $row['id_invoice'];
        $owner = $row['id_user'];
        $checks = [
            'invoice_sales_history' => ['SELECT 1 FROM invoice_sales_history WHERE BINARY id_invoice=? AND BINARY id_user=? LIMIT 1', [$id, $owner]],
            'sale_ledger' => ['SELECT 1 FROM sale_ledger WHERE BINARY id_invoice=? AND BINARY id_user=? LIMIT 1', [$id, $owner]],
            'wallet_delivery_record' => ["SELECT 1 FROM service_other WHERE BINARY value=? AND BINARY id_user=?
                AND type='wallet_purchase_effect' AND username='delivery' AND status='sent' LIMIT 1", [$id, $owner]],
            'linked_manual_delivery' => ["SELECT 1 FROM admin_manual_sale s JOIN admin_manual_subscription x ON x.id=s.subscription_id
                WHERE BINARY x.source_invoice=? AND s.state='delivered' LIMIT 1", [$id]],
            'payment_fulfillment_record' => ["SELECT 1 FROM payment_fulfillment f JOIN Payment_report p ON p.id=f.payment_report_id
                WHERE BINARY p.id_user=? AND f.state='completed'
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(f.result_state), f.result_state, NULL), '$.invoice_id'))=? LIMIT 1",
                [$owner, $id]],
        ];
    } else {
        $checks = ['manual_delivery' => ["SELECT 1 FROM admin_manual_sale WHERE BINARY subscription_id=? AND state='delivered' LIMIT 1", [$row['id']]]];
    }
    foreach ($checks as $code => [$sql, $params]) {
        $query = $pdo->prepare($sql);
        $query->execute($params);
        if ($query->fetchColumn() !== false) {
            $issued[] = $code;
        }
    }
    return $issued === [] ? ['issuance_record_not_found'] : $issued;
}

function legacyBackupDisposition(Claims $claims, string $kind, array $row, string $reason, array $history,
    string $scanStatus, int $deadline): string
{
    if ($scanStatus !== 'backup_scanned') {
        return 'backup_evidence_incomplete';
    }
    $invoice = $kind === Claims::INVOICE;
    $fields = $invoice
        ? ['id_invoice' => 'id_invoice', 'id_user' => 'id_user', 'username' => 'username',
            'service_location' => 'Service_location', 'time_sell' => 'time_sell']
        : ['id' => 'id', 'panel_code' => 'panel_code', 'panel_name' => 'panel_name', 'username' => 'username',
            'source_invoice' => 'source_invoice', 'created_at' => 'created_at'];
    $candidates = [];
    $matched = false;
    foreach ($history as $past) {
        foreach ($fields as $previous => $current) {
            if (!array_key_exists($previous, $past) || (string) $past[$previous] !== (string) $row[$current]) {
                continue 2;
            }
        }
        $matched = true;
        if ($invoice) {
            // The invoice cache can be a raw URL or a JSON snapshot.
            $raw = $past['user_info'] ?? null;
            $cache = is_string($raw) ? json_decode($raw, true) : null;
            $link = is_array($cache) ? ($cache['subscription_url'] ?? null) : $raw;
            $id = is_array($cache) ? ($cache['panel_user_id'] ?? null) : null;
            if (is_array($cache) && isset($cache['_rebecca_invoice_binding'])) {
                continue;
            }
        } else {
            $link = $past['link'] ?? null;
            $id = $past['provider_id'] ?? null;
        }
        if (!is_string($link) || !\Faoxima\Services\Delivery\ServiceDelivery::rxValidSubscriptionUrl($link)) {
            continue;
        }
        $identity = $invoice ? (json_decode((string) $row['user_info'], true)['panel_user_id'] ?? null) : $row['provider_id'];
        if ($id !== null && $identity !== null && (string) $id !== (string) $identity) {
            return 'backup_provider_id_conflict';
        }
        $candidate = $row;
        if ($invoice) {
            $candidate['user_info'] = json_encode(['username' => $row['username'], 'subscription_url' => $link,
                'panel_user_id' => $id ?? $identity], JSON_THROW_ON_ERROR);
        } else {
            $candidate['link'] = $link;
            $candidate['provider_id'] = $id ?? $identity;
        }
        $candidates[hash('sha256', serialize([$link, (string) ($id ?? $identity)]))] = $candidate;
    }
    if ($candidates === []) {
        return $matched ? 'backup_match_has_no_credential' : ($history === [] ? 'backup_record_not_found' : 'backup_identity_conflict');
    }
    if (count($candidates) !== 1) {
        return 'backup_credential_ambiguous';
    }
    if (hrtime(true) > $deadline) {
        return 'backup_provider_budget_exceeded';
    }
    // A previous credential cannot override a usable current credential.
    if ($reason !== 'historical_credential_missing') {
        return 'backup_credential_found_current_provider_blocker';
    }
    try {
        $result = $claims->legacyMigrationRecord($kind, reset($candidates));
        return $result['state'] === 'ready' ? 'backup_credential_verified_read_only' : 'backup_credential_still_unverified';
    } catch (InvalidArgumentException $error) {
        return match ($error->getMessage()) {
            'provider_account_not_found' => 'backup_account_absent_on_provider',
            'historical_credential_conflict' => 'backup_credential_mismatch',
            default => 'backup_credential_still_unverified',
        };
    }
}
