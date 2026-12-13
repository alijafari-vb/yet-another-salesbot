<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSubscriptionRename;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** Read the installer's literal credential assignments without executing application bootstrap. */
function renameInstallationConfig(string $path): array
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

function renameMaintenanceExit(array $report, int $code): never
{
    $json = json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    fwrite(STDOUT, $json . PHP_EOL);
    exit($code);
}

/** Only counts leave the journal. Resolve individual attempts through admitted operator procedures. */
function renamePendingReview(PDO $pdo): array
{
    $table = RxInstallerSchema::RENAME_TABLE;
    $counts = ['attempted' => 0, 'review' => 0];
    foreach ($pdo->query("SELECT state, COUNT(*) AS operations FROM $table
        WHERE state IN ('attempted','review') GROUP BY state")->fetchAll(PDO::FETCH_KEY_PAIR) as $state => $count) {
        $counts[$state] = (int) $count;
    }
    return ['status' => array_sum($counts) === 0 ? 'none_observed' : 'review_required'] + $counts;
}

function renameMaintenance(PDO $pdo, string $schema, bool $apply): array
{
    $legacy = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE BINARY TABLE_SCHEMA = BINARY DATABASE() AND ENGINE = 'InnoDB' AND TABLE_TYPE = 'BASE TABLE'
        AND TABLE_NAME IN ('admin_manual_subscription','admin_manual_sale','marzban_panel',
            'invoice','service_other','renewal_lock','renewal_operation','queued_renewal')")->fetchColumn();
    if ($legacy !== 8) {
        return ['status' => 'legacy_schema_invalid'];
    }

    $lock = null;
    if ($apply) {
        if ($pdo->inTransaction() || (int) $pdo->query('SELECT @@autocommit AND @@foreign_key_checks')->fetchColumn() !== 1) {
            return ['status' => 'maintenance_session_incompatible'];
        }
        $lock = 'yasb:rename-schema:' . substr(hash('sha256', $schema), 0, 40);
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $acquire->execute([$lock]);
        if ((int) $acquire->fetchColumn() !== 1) {
            return ['status' => 'lock_unavailable'];
        }
    }

    try {
        $rename = RxInstallerSchema::inspectRename($pdo);
        $report = [
            'observation' => 'selected_installation_only',
            'rename_schema' => $rename,
            'pending' => $rename['state'] === 'ready' ? renamePendingReview($pdo) : ['status' => 'unknown'],
        ];
        if ($rename['state'] === 'incompatible') {
            return ['status' => 'incompatible'] + $report;
        }
        if (!$apply || $rename['state'] === 'ready') {
            return ['status' => $apply ? 'unchanged' : 'plan'] + $report;
        }

        try {
            ManualSubscriptionRename::install($pdo);
        } catch (RuntimeException $error) {
            // A CREATE may have committed even if the admitted installer's verification failed.
            $observed = renameSchemaAfterAttempt($pdo);
            $state = $error instanceof PDOException ? (string) $error->getCode() : '';
            return ['status' => 'ddl_failed', 'ddl_may_have_committed' => true, 'rename_schema_after' => $observed,
                'sqlstate' => preg_match('/\A[0-9A-Z]{5}\z/', $state) ? $state : null] + $report;
        }
        $after = renameSchemaAfterAttempt($pdo);
        try {
            $pending = $after['state'] === 'ready' ? renamePendingReview($pdo) : null;
        } catch (PDOException) {
            $pending = null;
        }
        if ($pending === null) {
            return ['status' => 'verification_failed', 'ddl_may_have_committed' => true, 'rename_schema_after' => $after] + $report;
        }
        return ['status' => 'applied', 'rename_schema_after' => $after, 'pending_after' => $pending] + $report;
    } finally {
        if ($lock !== null) {
            try {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lock]);
            } catch (PDOException) {
                // This nonpersistent CLI connection also drops the lock on disconnect.
            }
        }
    }
}

function renameSchemaAfterAttempt(PDO $pdo): array
{
    try {
        return RxInstallerSchema::inspectRename($pdo);
    } catch (PDOException) {
        return ['state' => 'unknown', 'problems' => ['Run a fresh read-only plan to verify the journal.']];
    }
}

if (array_slice($argv, 1) === ['--help']) {
    fwrite(STDOUT, "Usage: php scripts/manual-sales-rename-maintenance.php --expected-schema=NAME [--apply]\n"
        . "Default: read-only plan, including counts of attempted or review operations.\n"
        . "Apply creates the missing optional rename journal. Pause writers and schema changes first.\n"
        . "Exit codes: 0 plan/applied/unchanged, 2 arguments/config mismatch, 3 incompatible schema, 4 operational error.\n");
    exit(0);
}

$schema = null;
$apply = false;
foreach (array_slice($argv, 1) as $argument) {
    if (!$apply && $argument === '--apply') {
        $apply = true;
    } elseif ($schema === null && str_starts_with($argument, '--expected-schema=')) {
        $schema = substr($argument, strlen('--expected-schema='));
    } else {
        renameMaintenanceExit(['status' => 'invalid_arguments'], 2);
    }
}
if ($schema === null || !preg_match('/\A[A-Za-z0-9_$-]{1,64}\z/', $schema)) {
    renameMaintenanceExit(['status' => 'expected_schema_required'], 2);
}

$root = dirname(__DIR__);
try {
    $config = renameInstallationConfig($root . '/config.php');
} catch (InvalidArgumentException $error) {
    renameMaintenanceExit(['status' => $error->getMessage()], 2);
} catch (ParseError) {
    renameMaintenanceExit(['status' => 'installation_config_invalid_php'], 2);
}

try {
    if ($config['$dbname'] !== $schema) {
        renameMaintenanceExit(['status' => 'installation_schema_mismatch'], 2);
    }
    $host = $config['$dbhost'] === '' ? 'localhost' : $config['$dbhost'];
    if (!preg_match('/\A[A-Za-z0-9_.:\[\]-]{1,255}\z/', $host)) {
        renameMaintenanceExit(['status' => 'installation_host_invalid'], 2);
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
        renameMaintenanceExit(['status' => 'connected_schema_mismatch'], 2);
    }
    $pdo->exec('SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5');

    $rxInstallerSchemaOnly = true;
    require $root . '/table.php';
    require_once $root . '/src/bootstrap.php';
    $report = renameMaintenance($pdo, $schema, $apply);
    renameMaintenanceExit($report, match ($report['status']) {
        'plan', 'applied', 'unchanged' => 0,
        'incompatible', 'legacy_schema_invalid' => 3,
        default => 4,
    });
} catch (Throwable) {
    // Driver errors can contain installation credentials. Keep output diagnostic codes only.
    renameMaintenanceExit(['status' => 'maintenance_failed'], 4);
}
