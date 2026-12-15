<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** Read the installer's literal credential assignments without executing application bootstrap. */
function claimInstallationConfig(string $path): array
{
    $source = @file_get_contents($path, false, null, 0, 131073);
    if ($source === false || strlen($source) > 131072) {
        throw new InvalidArgumentException('installation_config_unreadable');
    }
    $required = ['$dbname', '$usernamedb', '$passworddb', '$dbhost'];
    $tokens = array_values(array_filter(token_get_all($source, TOKEN_PARSE), static fn (mixed $token): bool =>
        !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $values = [];
    $depth = 0;
    foreach ($tokens as $position => $token) {
        if ($token === '(' || $token === '{' || $token === '['
            || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($token === ')' || $token === '}' || $token === ']') {
            $depth--;
        }
        if (!is_array($token) || $token[0] !== T_VARIABLE || !in_array($token[1], $required, true)) {
            continue;
        }
        $previous = $tokens[$position - 1] ?? null;
        $next = $tokens[$position + 1] ?? null;
        if ((is_array($next) && in_array($next[1], ['+=', '-=', '*=', '/=', '.=', '%=', '**=', '&=', '|=', '^=', '<<=', '>>=', '??=', '++', '--'], true))
            || (is_array($previous) && in_array($previous[1], ['++', '--', '&'], true))) {
            throw new InvalidArgumentException('installation_config_requires_literal_assignments');
        }
        if ($next !== '=') {
            continue;
        }
        $literal = $tokens[$position + 2] ?? null;
        if ($depth !== 0 || !($previous === ';' || $previous === '}' || ($previous[0] ?? null) === T_OPEN_TAG)
            || isset($values[$token[1]]) || !is_array($literal) || $literal[0] !== T_CONSTANT_ENCAPSED_STRING
            || ($tokens[$position + 3] ?? null) !== ';' || !in_array($literal[1][0], ["'", '"'], true)) {
            throw new InvalidArgumentException('installation_config_requires_literal_assignments');
        }
        $quote = $literal[1][0];
        $encoded = substr($literal[1], 1, -1);
        $escapes = $quote === "'" ? ["\\\\" => "\\", "\\'" => "'"] : ["\\\\" => "\\", '\\"' => '"', '\\$' => '$'];
        $decoded = strtr($encoded, $escapes);
        if (addcslashes($decoded, $quote === "'" ? "\\'" : '\\"$') !== $encoded
            || str_contains($decoded, "\0")) {
            throw new InvalidArgumentException('installation_config_requires_installer_quoting');
        }
        $values[$token[1]] = $decoded;
    }
    if (count($values) !== count($required) || $values['$dbname'] === '' || $values['$usernamedb'] === '') {
        throw new InvalidArgumentException('installation_config_incomplete');
    }
    return $values;
}

function claimMaintenanceExit(array $report, int $code): never
{
    $json = json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    fwrite(STDOUT, $json . PHP_EOL);
    exit($code);
}

/** A single read-only SELECT observes both journals at the same instant without exposing row identifiers. */
function claimMaintenanceObservation(PDO $pdo): array
{
    $claim = RxInstallerSchema::inspectClaims($pdo);
    $lease = RxInstallerSchema::inspectClaimLease($pdo);
    $rename = RxInstallerSchema::inspectRename($pdo);
    $states = [
        RxInstallerSchema::CLAIM_TABLE => ['reserved', 'attempted', 'observed', 'review', 'retiring'],
        RxInstallerSchema::RENAME_TABLE => ['attempted', 'review'],
    ];
    $pending = ['claims' => null, 'renames' => null];
    $queries = [];
    foreach ([RxInstallerSchema::CLAIM_TABLE => ['claims', $claim], RxInstallerSchema::RENAME_TABLE => ['renames', $rename]]
        as $table => [$journal, $schema]) {
        if ($schema['state'] === 'ready') {
            $pending[$journal] = array_fill_keys($states[$table], 0);
            $values = implode("','", $states[$table]);
            $queries[] = "SELECT '$journal' AS journal, CAST(state AS CHAR CHARACTER SET ascii) COLLATE ascii_bin AS state,
                COUNT(*) AS entries FROM $table
                WHERE state IN ('$values') GROUP BY state";
        }
    }
    if ($queries !== []) {
        foreach ($pdo->query(implode(' UNION ALL ', $queries))->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pending[$row['journal']][$row['state']] = (int) $row['entries'];
        }
    }
    return ['claim_schema' => $claim, 'lease_schema' => $lease, 'rename_schema' => $rename, 'pending' => $pending];
}

function claimMaintenance(PDO $pdo, string $schema, bool $apply): array
{
    $legacy = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE BINARY TABLE_SCHEMA = BINARY DATABASE() AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE'
        AND TABLE_NAME IN ('setting','invoice','marzban_panel','admin_manual_subscription')")->fetchColumn();
    if ($legacy !== 4) {
        return ['status' => 'legacy_schema_invalid'];
    }

    $lock = null;
    if ($apply) {
        if ($pdo->inTransaction() || (int) $pdo->query('SELECT @@autocommit AND @@foreign_key_checks')->fetchColumn() !== 1) {
            return ['status' => 'maintenance_session_incompatible'];
        }
        $lock = 'yasb:rebecca-claim-schema:' . substr(hash('sha256', $schema), 0, 38);
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $acquire->execute([$lock]);
        if ((int) $acquire->fetchColumn() !== 1) {
            return ['status' => 'lock_unavailable'];
        }
    }

    try {
        $current = claimMaintenanceObservation($pdo);
        $report = ['format' => 'yasb-rebecca-claim-maintenance-v1', 'mode' => $apply ? 'apply' : 'plan',
            'observation' => 'selected_installation_only'] + $current;
        if ($current['claim_schema']['state'] === 'incompatible' || $current['lease_schema']['state'] !== 'ready'
            || $current['rename_schema']['state'] === 'incompatible') {
            return ['status' => 'incompatible'] + $report;
        }
        if (!$apply || $current['claim_schema']['state'] === 'ready') {
            return ['status' => $apply ? 'unchanged' : 'plan'] + $report;
        }

        $failure = null;
        try {
            RebeccaAccountClaims::install($pdo);
        } catch (RuntimeException $error) {
            $failure = $error instanceof PDOException ? (string) $error->getCode() : '';
        }
        // Verify current metadata even after a failure. A successful CREATE commits independently.
        try {
            $after = claimMaintenanceObservation($pdo);
        } catch (PDOException) {
            $after = null;
        }
        if ($failure !== null) {
            return ['status' => 'ddl_failed', 'ddl_may_have_committed' => true, 'after' => $after,
                'sqlstate' => preg_match('/\A[0-9A-Z]{5}\z/', $failure) ? $failure : null] + $report;
        }
        if (($after['claim_schema']['state'] ?? null) !== 'ready' || $after['lease_schema']['state'] !== 'ready'
            || $after['rename_schema'] !== $current['rename_schema'] || $after['pending']['renames'] !== $current['pending']['renames']) {
            return ['status' => 'verification_failed', 'ddl_may_have_committed' => true, 'after' => $after] + $report;
        }
        return ['status' => 'applied', 'after' => $after] + $report;
    } finally {
        if ($lock !== null) {
            try {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lock]);
            } catch (PDOException) {
                // A disconnected nonpersistent CLI session releases its advisory lock.
            }
        }
    }
}

if (array_slice($argv, 1) === ['--help']) {
    fwrite(STDOUT, "Usage: php scripts/rebecca-claims-maintenance.php --expected-schema=NAME [--apply | --legacy-plan | --legacy-apply=DIGEST]\n"
        . "       php scripts/rebecca-claims-maintenance.php --legacy-audit\n"
        . "       php scripts/rebecca-claims-maintenance.php --legacy-backup-audit=/absolute/private/backup-directory\n"
        . "       php scripts/rebecca-claims-maintenance.php --legacy-manual-delivery-audit[=/absolute/private/backup-directory]\n"
        . "       --legacy-plan and --legacy-apply can use --legacy-hold-file=/absolute/private/continuity.json\n"
        . "Default: read-only plan, including unresolved claim and rename counts.\n"
        . "Apply creates the missing optional Rebecca claim ledger with a compatible installed lease. Pause writers and schema changes first.\n"
        . "Legacy plan reads existing associations and verifies Rebecca by ID. Legacy apply requires a matching plan and paused app, cron and panel writers.\n"
        . "Legacy audit selects the configured database and reports aggregate coverage and blockers without a digest.\n"
        . "Exit codes: 0 plan/applied/unchanged, 2 arguments/config mismatch, 3 incompatible schema, 4 operational error.\n");
    exit(0);
}

$schema = null;
$apply = false;
$arguments = array_slice($argv, 1);
$manualBackup = count($arguments) === 1 && str_starts_with($arguments[0], '--legacy-manual-delivery-audit=/')
    ? substr($arguments[0], strlen('--legacy-manual-delivery-audit=')) : null;
$manualDeliveryAudit = $arguments === ['--legacy-manual-delivery-audit'] || $manualBackup !== null;
$backupDirectory = count($arguments) === 1 && str_starts_with($arguments[0], '--legacy-backup-audit=/')
    ? substr($arguments[0], strlen('--legacy-backup-audit=')) : null;
$audit = $arguments === ['--legacy-audit'] || $backupDirectory !== null || $manualDeliveryAudit;
$legacy = $audit;
$digest = null;
$holdFile = null;
foreach ($audit ? [] : array_slice($argv, 1) as $argument) {
    if (!$apply && !$legacy && $argument === '--apply') {
        $apply = true;
    } elseif (!$apply && !$legacy && $argument === '--legacy-plan') {
        $legacy = true;
    } elseif (!$apply && !$legacy && preg_match('/\A--legacy-apply=([a-f0-9]{64})\z/', $argument, $parts)) {
        $legacy = true;
        $digest = $parts[1];
    } elseif ($schema === null && str_starts_with($argument, '--expected-schema=')) {
        $schema = substr($argument, strlen('--expected-schema='));
    } elseif ($holdFile === null && str_starts_with($argument, '--legacy-hold-file=/')) {
        $holdFile = substr($argument, strlen('--legacy-hold-file='));
    } else {
        claimMaintenanceExit(['status' => 'invalid_arguments'], 2);
    }
}
if ($holdFile !== null && !$legacy) {
    claimMaintenanceExit(['status' => 'invalid_arguments'], 2);
}
if (!$audit && ($schema === null || !preg_match('/\A[A-Za-z0-9_$-]{1,64}\z/', $schema))) {
    claimMaintenanceExit(['status' => 'expected_schema_required'], 2);
}

$root = dirname(__DIR__);
try {
    $config = claimInstallationConfig($root . '/config.php');
    if ($audit) {
        $schema = $config['$dbname'];
        if (!preg_match('/\A[A-Za-z0-9_$-]{1,64}\z/', $schema)) {
            claimMaintenanceExit(['status' => 'expected_schema_required'], 2);
        }
    }
} catch (InvalidArgumentException $error) {
    claimMaintenanceExit(['status' => $error->getMessage()], 2);
} catch (ParseError) {
    claimMaintenanceExit(['status' => 'installation_config_invalid_php'], 2);
}

try {
    if ($config['$dbname'] !== $schema) {
        claimMaintenanceExit(['status' => 'installation_schema_mismatch'], 2);
    }
    $host = $config['$dbhost'] === '' ? 'localhost' : $config['$dbhost'];
    if (!preg_match('/\A[A-Za-z0-9_.:\[\]-]{1,255}\z/', $host)) {
        claimMaintenanceExit(['status' => 'installation_host_invalid'], 2);
    }
    $pdo = new PDO("mysql:host=$host;dbname=$schema;charset=utf8mb4", $config['$usernamedb'], $config['$passworddb'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    unset($config);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $schema) {
        claimMaintenanceExit(['status' => 'connected_schema_mismatch'], 2);
    }
    $pdo->exec('SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5');

    if ($manualDeliveryAudit) {
        require_once $root . '/src/bootstrap.php';
        require_once __DIR__ . '/rebecca-legacy-manual-diagnostic.php';
        if ($manualBackup !== null) {
            require_once __DIR__ . '/rebecca-legacy-backup.php';
        }
        claimMaintenanceExit(legacyManualDeliveryAudit($pdo, $schema, $manualBackup), 0);
    }

    $rxInstallerSchemaOnly = true;
    require $root . '/table.php';
    require_once $root . '/src/bootstrap.php';
    if ($legacy) {
        require_once __DIR__ . '/rebecca-legacy-claims.php';
    }
    if ($backupDirectory !== null) {
        require_once __DIR__ . '/rebecca-legacy-backup.php';
    }
    $holds = [];
    if ($holdFile !== null) {
        require_once __DIR__ . '/rebecca-legacy-holds.php';
        try {
            $holds = legacyReadHolds($holdFile, $schema);
        } catch (InvalidArgumentException $error) {
            claimMaintenanceExit(['status' => $error->getMessage()], 2);
        }
    }
    $report = $legacy ? legacyClaimMigration($pdo, $schema, $digest, $audit, $backupDirectory, $holds) : claimMaintenance($pdo, $schema, $apply);
    if ($audit) {
        $observed = in_array($report['status'], ['ready', 'covered', 'blocked'], true);
        $summary = [
            'migratable' => $observed ? $report['outcomes']['ready'] : null,
            'already_confirmed' => $observed ? $report['outcomes']['confirmed'] : null,
            'historical' => $observed ? $report['outcomes']['historical'] : null,
            'unfunded_drafts' => $observed ? $report['outcomes']['unfunded_drafts'] : null,
            'blocked_reasons' => (object) ($observed ? $report['reasons'] : [$report['status'] => 1]),
        ];
        if ($observed && $report['review'] !== []) {
            ksort($report['review']);
            $summary['review'] = array_values($report['review']);
        }
        if (isset($report['backup_review'])) {
            $summary['backup_review'] = $report['backup_review'];
        }
        claimMaintenanceExit($summary, $observed ? 0 : 3);
    }
    claimMaintenanceExit($report, match ($report['status']) {
        'plan', 'applied', 'unchanged', 'covered', 'staged_applied', 'staged_covered' => 0,
        'ready', 'staged_ready' => 5, // These plans still need to be applied and rechecked.
        'incompatible', 'legacy_schema_invalid', 'blocked', 'plan_changed', 'inventory_limit_exceeded' => 3,
        default => 4,
    });
} catch (Throwable) {
    // Driver errors can contain installation credentials. Keep output diagnostic codes only.
    claimMaintenanceExit(['status' => 'maintenance_failed'], 4);
}
