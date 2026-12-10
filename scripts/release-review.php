<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\ReleaseComparison;
use Faoxima\Core\Release\ReleaseInventory;
use Faoxima\Core\Release\ReleaseReviewReport;
use Faoxima\Cron\Backup\BackupArtifactReport;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

const RELEASE_REVIEW_REPORT_LIMIT = 16384;
const RELEASE_REVIEW_VERIFIER_SECONDS = 30;

function releaseReviewHelp(): string
{
    return <<<'HELP'
Review local release and backup evidence before manual release decisions.

Usage:
  php scripts/release-review.php --baseline FILE.json --candidate FILE.json
      --expect-baseline SHA256 --expect-candidate SHA256
      [--archive FILE --manifest FILE [--signature FILE --public-key FILE]]
      [--backup-evidence FILE.json] [--json]

Expected digests identify the exact canonical REL-016 inventories.
The backup ZIP and manifest are verified again with the local REL-015 tool.
Signature mode requires a raw Ed25519 signature and its public key.
An optional saved REL-015 JSON report must match the fresh result exactly.
With a saved report alone, backup evidence remains unverified.

Exit codes: 0 bound references and signature checks completed, manual review
required. 1 missing or unverified evidence, including unsigned backups.
2 invalid options or release inventory input. Use --json for automation.

HELP;
}

function releaseReviewOptions(array $args): array
{
    $required = ['--baseline', '--candidate', '--expect-baseline', '--expect-candidate'];
    $allowed = [...$required, '--archive', '--manifest', '--signature', '--public-key', '--backup-evidence', '--json'];
    $options = [];
    for ($i = 0; $i < count($args); $i++) {
        $name = $args[$i];
        if (!in_array($name, $allowed, true) || array_key_exists($name, $options)) {
            throw new RuntimeException('Unknown or repeated option. Run with --help for usage.');
        }
        if ($name === '--json') {
            $options[$name] = true;
            continue;
        }
        $value = $args[++$i] ?? '';
        if ($value === '' || str_starts_with($value, '--')) {
            throw new RuntimeException('A required option is missing its value. Run with --help for usage.');
        }
        $options[$name] = $value;
    }
    if (array_diff($required, array_keys($options)) !== []) {
        throw new RuntimeException('Supply both inventories and their expected SHA-256 references.');
    }
    foreach (['--expect-baseline', '--expect-candidate'] as $option) {
        if (preg_match('/\A[0-9a-f]{64}\z/', $options[$option]) !== 1) {
            throw new RuntimeException('Expected inventory references must be lowercase SHA-256 digests.');
        }
    }
    if (isset($options['--signature']) !== isset($options['--public-key'])) {
        throw new RuntimeException('Supply --signature and --public-key together.');
    }
    return $options;
}

function readSavedBackupEvidence(string $path): ?string
{
    if (!str_ends_with($path, '.json') || str_contains($path, '://')) {
        return null;
    }
    clearstatcache(true, $path);
    $stat = @lstat($path);
    if ($stat === false || ($stat['mode'] & 0170000) !== 0100000
        || $stat['size'] < 1 || $stat['size'] > RELEASE_REVIEW_REPORT_LIMIT) {
        return null;
    }
    $stream = @fopen($path, 'rb');
    if ($stream === false) {
        return null;
    }
    try {
        $opened = fstat($stream);
        if ($opened === false || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']) {
            return null;
        }
        $data = @stream_get_contents($stream, RELEASE_REVIEW_REPORT_LIMIT + 1);
        return is_string($data) && strlen($data) === $stat['size'] && feof($stream) ? $data : null;
    } finally {
        fclose($stream);
    }
}

/** Run the repository's fixed offline verifier directly, with no shell or commands from input. */
function runReleaseReviewVerifier(array $options): ?array
{
    if (!function_exists('proc_open') || !function_exists('proc_terminate') || !function_exists('proc_get_status')
        || !function_exists('proc_close')) {
        return null;
    }
    $command = [PHP_BINARY, __DIR__ . '/verify-backup-artifact.php', '--json'];
    foreach (['--archive', '--manifest', '--signature', '--public-key'] as $option) {
        if (isset($options[$option])) {
            array_push($command, $option, $options[$option]);
        }
    }
    $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $output = [1 => '', 2 => ''];
    $deadline = hrtime(true) + RELEASE_REVIEW_VERIFIER_SECONDS * 1_000_000_000;
    $running = true;
    try {
        foreach ($pipes as $pipe) {
            if (!stream_set_blocking($pipe, false)) {
                return null;
            }
        }
        do {
            $status = proc_get_status($process);
            $running = $status['running'];
            foreach ($pipes as $index => $pipe) {
                $chunk = stream_get_contents($pipe, RELEASE_REVIEW_REPORT_LIMIT + 1 - strlen($output[$index]));
                if ($chunk === false) {
                    return null;
                }
                $output[$index] .= $chunk;
                if (strlen($output[$index]) > RELEASE_REVIEW_REPORT_LIMIT) {
                    return null;
                }
            }
            if (!$running) {
                return ['exit' => $status['exitcode'], 'json' => $output[1], 'stderr' => $output[2]];
            }
            usleep(1000);
        } while (hrtime(true) < $deadline);
        return null;
    } finally {
        if ($running) {
            proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
}

function releaseReviewBackup(array $options): array
{
    $savedRequested = isset($options['--backup-evidence']);
    $signed = isset($options['--signature']);
    $result = [
        'status' => 'unverified',
        'reason' => 'backup_inputs_incomplete',
        'integrity' => 'unverified',
        'authenticity' => $signed ? 'unverified' : 'unchecked',
        'saved_evidence' => $savedRequested ? 'unverified' : 'not_supplied',
        'archive' => null,
    ];
    if (!isset($options['--archive'], $options['--manifest'])) {
        if (!isset($options['--archive']) && !isset($options['--manifest']) && !$savedRequested && !$signed) {
            $result['status'] = 'missing';
            $result['reason'] = 'backup_not_supplied';
        }
        return $result;
    }
    $saved = $savedRequested ? readSavedBackupEvidence($options['--backup-evidence']) : null;
    if ($savedRequested && $saved === null) {
        $result['reason'] = 'saved_evidence_unreadable';
        return $result;
    }
    $run = runReleaseReviewVerifier($options);
    if ($run === null || $run['stderr'] !== '') {
        $result['reason'] = 'verifier_unavailable_or_incomplete';
        return $result;
    }
    try {
        $fresh = json_decode($run['json'], true, 6, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        $result['reason'] = 'verifier_report_invalid';
        return $result;
    }
    if ($run['exit'] !== BackupArtifactReport::VERIFIED) {
        $result['reason'] = match ($fresh['code'] ?? null) {
            'invalid_file', 'limits_exceeded', 'archive_changed' => 'backup_input_rejected',
            'invalid_manifest', 'archive_mismatch', 'invalid_signature' => $fresh['code'],
            'archive_dependency_missing', 'signature_dependency_missing' => 'verifier_dependency_missing',
            default => 'verifier_unavailable_or_incomplete',
        };
        return $result;
    }
    $archive = $fresh['archive'] ?? null;
    $authenticity = $signed ? 'verified_against_supplied_key' : 'unchecked';
    if (($fresh['report_version'] ?? null) !== 1 || ($fresh['status'] ?? null) !== 'verified'
        || ($fresh['mode'] ?? null) !== ($signed ? 'signed' : 'integrity')
        || ($fresh['integrity'] ?? null) !== 'verified' || ($fresh['authenticity'] ?? null) !== $authenticity
        || !is_int($archive['bytes'] ?? null) || $archive['bytes'] < 1
        || !is_int($archive['entries'] ?? null) || $archive['entries'] < 1
        || !is_string($archive['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $archive['sha256']) !== 1) {
        $result['reason'] = 'verifier_report_invalid';
        return $result;
    }
    // The historical report is only compared with fresh evidence, never used to set a verified state.
    if ($savedRequested && $saved !== $run['json']) {
        $result['reason'] = 'saved_evidence_mismatch';
        return $result;
    }
    return [
        'status' => 'verified',
        'reason' => $signed ? 'signature_checked' : 'integrity_only',
        'integrity' => 'verified',
        'authenticity' => $authenticity,
        'saved_evidence' => $savedRequested ? 'matched_fresh_verification' : 'not_supplied',
        'archive' => ['bytes' => $archive['bytes'], 'entries' => $archive['entries'], 'sha256' => $archive['sha256']],
    ];
}

function printReleaseReview(array $report): void
{
    printf("Release review: %s\n\nSource: %s\n", str_replace('_', ' ', $report['status']), $report['source']['status']);
    foreach ($report['source']['references'] as $side => $reference) {
        printf("  %s %s [%s]\n    expected: %s\n    actual:   %s\n",
            ucfirst($side), $reference['release'], $reference['status'], $reference['expected_sha256'], $reference['inventory_sha256']);
    }
    if ($report['source']['comparison'] !== null) {
        $diff = $report['source']['comparison'];
        printf("  %s: %d added, %d removed, %d changed, %d unchanged\n",
            $diff['status'], $diff['counts']['added'], $diff['counts']['removed'], $diff['counts']['changed'], $diff['counts']['unchanged']);
        echo $diff['same_label_different_sources'] ? "  Review: matching labels describe different source files.\n" : '';
    }
    $backup = $report['backup'];
    printf("\nBackup: %s [%s]\n  Integrity: %s\n  Authenticity: %s\n  Saved evidence: %s\n",
        $backup['status'], $backup['reason'], $backup['integrity'], str_replace('_', ' ', $backup['authenticity']),
        str_replace('_', ' ', $backup['saved_evidence']));
    if ($backup['archive'] !== null) {
        printf("  ZIP: %d bytes, %d entries\n  SHA-256: %s\n", $backup['archive']['bytes'], $backup['archive']['entries'], $backup['archive']['sha256']);
    }
    echo "\nReview checklist\n";
    foreach ($report['gates'] as $index => $gate) {
        printf("  %d. [%s] %s\n", $index + 1, str_replace('_', ' ', $gate['status']), $gate['next']);
    }
}

$args = array_slice($argv, 1);
if ($args === ['--help']) {
    echo releaseReviewHelp();
    exit(0);
}
$json = in_array('--json', $args, true);
try {
    $options = releaseReviewOptions($args);
    $comparison = new ReleaseComparison(
        ReleaseInventory::fromFile($options['--baseline']),
        ReleaseInventory::fromFile($options['--candidate']),
    );
    $report = new ReleaseReviewReport($comparison,
        ['baseline' => $options['--expect-baseline'], 'candidate' => $options['--expect-candidate']], releaseReviewBackup($options));
    if ($json) {
        echo json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        printReleaseReview($report->toArray());
    }
    exit($report->exitCode());
} catch (RuntimeException $error) {
    if ($json) {
        echo json_encode(['report_version' => 1, 'status' => 'input_error', 'message' => $error->getMessage()], JSON_THROW_ON_ERROR) . "\n";
    } else {
        fwrite(STDERR, 'INPUT ERROR: ' . $error->getMessage() . "\n");
    }
    exit(2);
}
