<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeopleMigration;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** Read the installer's literal credential assignments without executing application bootstrap. */
function personLedgerInstallationConfig(string $path): array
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

function personLedgerExit(array $report, int $code): never
{
    $json = json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    fwrite(STDOUT, $json . PHP_EOL);
    exit($code);
}

if (array_slice($argv, 1) === ['--help']) {
    fwrite(STDOUT, "Usage: php scripts/manual-sales-people-migrate.php --expected-schema=NAME [--apply [--expect-plan-sha256=SHA256]]\n"
        . "Default: read-only plan. Apply creates only missing person ledger tables.\n"
        . "Review plan_sha256 and supply it on apply to reject drift before DDL. Each snapshot reads the full manual ledger.\n"
        . "Use the installation's static config.php. Pause ledger writers and schema changes before apply.\n"
        . "Exit codes: 0 success, 2 arguments/config mismatch, 3 incompatible schema or plan drift, 4 incomplete/operational error.\n");
    exit(0);
}

$schema = null;
$apply = false;
$expectedPlan = null;
foreach (array_slice($argv, 1) as $argument) {
    if (!$apply && $argument === '--apply') {
        $apply = true;
    } elseif ($schema === null && str_starts_with($argument, '--expected-schema=')) {
        $schema = substr($argument, strlen('--expected-schema='));
    } elseif ($expectedPlan === null && str_starts_with($argument, '--expect-plan-sha256=')) {
        $expectedPlan = substr($argument, strlen('--expect-plan-sha256='));
    } else {
        personLedgerExit(['status' => 'invalid_arguments'], 2);
    }
}
if ($schema === null || !preg_match('/\A[A-Za-z0-9_$-]{1,64}\z/', $schema)) {
    personLedgerExit(['status' => 'expected_schema_required'], 2);
}
if ($expectedPlan !== null && (!$apply || preg_match('/\A[0-9a-f]{64}\z/', $expectedPlan) !== 1)) {
    personLedgerExit(['status' => 'invalid_plan_sha256'], 2);
}

try {
    $config = personLedgerInstallationConfig(dirname(__DIR__) . '/config.php');
} catch (InvalidArgumentException $error) {
    personLedgerExit(['status' => $error->getMessage()], 2);
} catch (ParseError) {
    personLedgerExit(['status' => 'installation_config_invalid_php'], 2);
}
try {
    if ($config['$dbname'] !== $schema) {
        personLedgerExit(['status' => 'installation_schema_mismatch'], 2);
    }
    $host = $config['$dbhost'] === '' ? 'localhost' : $config['$dbhost'];
    if (!preg_match('/\A[A-Za-z0-9_.:\[\]-]{1,255}\z/', $host)) {
        personLedgerExit(['status' => 'installation_host_invalid'], 2);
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
        personLedgerExit(['status' => 'connected_schema_mismatch'], 2);
    }
    $pdo->exec('SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5');
    require_once dirname(__DIR__) . '/src/bootstrap.php';
    $report = ManualSalesPeopleMigration::run($pdo, $apply, $expectedPlan);
    personLedgerExit($report, match ($report['status']) {
        'plan', 'applied', 'unchanged' => 0,
        'incompatible', 'legacy_schema_invalid', 'plan_drift' => 3,
        default => 4,
    });
} catch (Throwable) {
    // Connection and server exceptions can include installation credentials. Keep output diagnostic codes only.
    personLedgerExit(['status' => 'maintenance_failed'], 4);
}
