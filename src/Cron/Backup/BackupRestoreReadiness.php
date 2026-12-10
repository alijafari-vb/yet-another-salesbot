<?php

declare(strict_types=1);

namespace Faoxima\Cron\Backup;

use JsonException;
use RuntimeException;

/** Offline evidence for a manual restore decision. It does not open a database or extract an archive. */
final class BackupRestoreReadiness
{
    private const MANIFEST_BYTES = 1_048_576;
    private const VERIFIER_OUTPUT_BYTES = 16_384;
    private const VERIFIER_NANOSECONDS = 30_000_000_000;

    private function __construct(public readonly int $exitCode, private readonly array $report)
    {
    }

    public function toArray(): array
    {
        return $this->report;
    }

    public static function invalidOptions(): self
    {
        $report = self::emptyReport(null);
        $report['status'] = 'input_error';
        $report['code'] = 'invalid_options';
        $report['next_actions'] = ['Run with --help to see the accepted options.'];
        return new self(2, $report);
    }

    /** @param array{archive?: string, manifest?: string, signature?: string, public_key?: string} $paths */
    public static function inspect(array $paths, ?string $expectedSha256): self
    {
        $validDigest = $expectedSha256 === null || preg_match('/\A[0-9a-f]{64}\z/', $expectedSha256) === 1;
        $report = self::emptyReport($validDigest ? $expectedSha256 : null);
        foreach (array_keys($report['artifacts']) as $name) {
            if (isset($paths[$name])) {
                $report['artifacts'][$name] = self::fileState($paths[$name]);
            }
        }
        if (!$validDigest) {
            $report['status'] = 'input_error';
            $report['code'] = 'invalid_expected_sha256';
            $report['archive_identity']['status'] = 'invalid';
            return new self(2, $report);
        }
        if (in_array('unsafe_or_unreadable', $report['artifacts'], true)) {
            $report['code'] = 'artifact_path_rejected';
            return new self(1, $report);
        }
        if ($report['artifacts']['archive'] !== 'provided' || $report['artifacts']['manifest'] !== 'provided') {
            return new self(1, $report);
        }

        $signed = $report['artifacts']['signature'] === 'provided' && $report['artifacts']['public_key'] === 'provided';
        $report['authenticity'] = $signed ? 'unverified' : 'unchecked';
        // Inventory and verifier must use the same bytes, even if the original manifest path is replaced.
        $bytes = self::readManifest($paths['manifest']);
        if ($bytes === null) {
            $report['code'] = 'manifest_input_rejected';
            return new self(1, $report);
        }
        $snapshot = @tmpfile();
        if ($snapshot === false) {
            $report['code'] = 'manifest_snapshot_unavailable';
            return new self(1, $report);
        }
        try {
            $stat = fstat($snapshot);
            if ($stat === false || ($stat['mode'] & 0077) !== 0 || @fwrite($snapshot, $bytes) !== strlen($bytes) || !@fflush($snapshot)) {
                $report['code'] = 'manifest_snapshot_unavailable';
                return new self(1, $report);
            }
            $command = [PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__, 3) . '/scripts/verify-backup-artifact.php',
                '--json', '--archive', $paths['archive'], '--manifest', stream_get_meta_data($snapshot)['uri']];
            if ($signed) {
                array_push($command, '--signature', $paths['signature'], '--public-key', $paths['public_key']);
            }
            $run = self::runVerifier($command);
        } finally {
            fclose($snapshot);
        }
        if ($run === null || $run['stderr'] !== '') {
            $report['code'] = 'verifier_unavailable_or_incomplete';
            return new self(1, $report);
        }
        try {
            $fresh = json_decode($run['stdout'], true, 6, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $report['code'] = 'verifier_report_invalid';
            return new self(1, $report);
        }
        if ($run['exit'] !== BackupArtifactReport::VERIFIED) {
            $report['code'] = match ($fresh['code'] ?? null) {
                'invalid_file', 'limits_exceeded', 'archive_changed' => 'verifier_input_rejected',
                'invalid_manifest', 'invalid_signature', 'archive_mismatch' => $fresh['code'],
                'archive_dependency_missing', 'signature_dependency_missing' => 'verifier_dependency_missing',
                default => 'verifier_unavailable_or_incomplete',
            };
            $report['integrity'] = 'unverified';
            return new self(1, $report);
        }
        try {
            $manifest = BackupArtifactManifest::fromJson($bytes);
        } catch (RuntimeException) {
            $report['code'] = 'verifier_report_invalid';
            return new self(1, $report);
        }
        if ($fresh !== BackupArtifactReport::verified($manifest, $signed)->toArray()) {
            $report['code'] = 'verifier_report_invalid';
            return new self(1, $report);
        }

        $report['integrity'] = 'verified';
        $report['authenticity'] = $fresh['authenticity'];
        $report['artifacts']['archive'] = $report['artifacts']['manifest'] = 'verified';
        if ($signed) {
            $report['artifacts']['signature'] = $report['artifacts']['public_key'] = 'verified';
        }
        $directories = count(array_keys($manifest->entries, null, true));
        $report['archive'] = $fresh['archive'] + [
            'directories' => $directories,
            'supplementary_files' => count($manifest->entries) - $directories - 1,
        ];
        $report['sql_entry'] = [
            'name' => 'backup.sql',
            'status' => 'verified_entry',
            'bytes' => $manifest->entries['backup.sql']['size'],
            'sha256' => $manifest->entries['backup.sql']['sha256'],
        ];
        $actual = $fresh['archive']['sha256'];
        $report['archive_identity']['observed_sha256'] = $actual;
        if ($expectedSha256 !== null) {
            $report['archive_identity']['status'] = hash_equals($expectedSha256, $actual) ? 'matched' : 'mismatch';
        }
        $report['code'] = match (true) {
            $report['archive_identity']['status'] === 'mismatch' => 'expected_archive_mismatch',
            !$signed => 'signature_evidence_missing',
            $expectedSha256 === null => 'expected_archive_missing',
            default => 'signed_identity_verified',
        };
        if ($report['code'] === 'signed_identity_verified') {
            $report['status'] = 'manual_review_required';
            array_shift($report['next_actions']);
            return new self(0, $report);
        }
        return new self(1, $report);
    }

    private static function emptyReport(?string $expectedSha256): array
    {
        return [
            'report_version' => 1,
            'status' => 'needs_evidence',
            'code' => 'archive_or_manifest_missing',
            'integrity' => 'unknown',
            'authenticity' => 'unchecked',
            'artifacts' => array_fill_keys(['archive', 'manifest', 'signature', 'public_key'], 'missing'),
            'archive_identity' => [
                'status' => $expectedSha256 === null ? 'missing' : 'unknown',
                'expected_sha256' => $expectedSha256,
                'observed_sha256' => null,
            ],
            'archive' => null,
            'sql_entry' => ['name' => 'backup.sql', 'status' => 'unknown', 'bytes' => null, 'sha256' => null],
            'restore' => [
                'status' => 'not_attempted',
                'backup_freshness' => 'unknown',
                'schema_compatibility' => 'unknown',
                'data_parity' => 'unknown',
                'extraction_safety' => 'unknown',
                'recovery_objectives' => 'unknown',
            ],
            'next_actions' => [
                'Obtain missing or rejected evidence from trusted sources and resolve any archive identity mismatch.',
                'Confirm backup freshness, archive contents and target engine, application and schema compatibility.',
                'Rehearse separately on an approved isolated target, verify counts, schema and application invariants, and record recovery evidence.',
            ],
        ];
    }

    private static function fileState(string $path): string
    {
        if ($path === '' || str_contains($path, '://') || str_contains($path, "\0")) {
            return 'unsafe_or_unreadable';
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return 'missing';
        }
        return ($stat['mode'] & 0170000) === 0100000 && is_readable($path) ? 'provided' : 'unsafe_or_unreadable';
    }

    private static function readManifest(string $path): ?string
    {
        clearstatcache(true, $path);
        $initial = @lstat($path);
        if ($initial === false || ($initial['mode'] & 0170000) !== 0100000
            || $initial['size'] < 1 || $initial['size'] > self::MANIFEST_BYTES) {
            return null;
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }
        $keys = array_flip(['dev', 'ino', 'mode', 'size', 'mtime', 'ctime']);
        $state = array_intersect_key($initial, $keys);
        try {
            $opened = fstat($stream);
            if ($opened === false || array_intersect_key($opened, $keys) !== $state) {
                return null;
            }
            $bytes = @stream_get_contents($stream, self::MANIFEST_BYTES + 1);
            $final = fstat($stream);
            return is_string($bytes) && strlen($bytes) === $initial['size'] && feof($stream)
                && $final !== false && array_intersect_key($final, $keys) === $state ? $bytes : null;
        } finally {
            fclose($stream);
        }
    }

    private static function runVerifier(array $command): ?array
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) {
                return null;
            }
        }
        $deadline = hrtime(true) + self::VERIFIER_NANOSECONDS;
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $output = [1 => '', 2 => ''];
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
                    $chunk = stream_get_contents($pipe, self::VERIFIER_OUTPUT_BYTES + 1 - strlen($output[$index]));
                    if ($chunk === false) {
                        return null;
                    }
                    $output[$index] .= $chunk;
                    if (strlen($output[$index]) > self::VERIFIER_OUTPUT_BYTES) {
                        return null;
                    }
                }
                if (!$running) {
                    return ['exit' => $status['exitcode'], 'stdout' => $output[1], 'stderr' => $output[2]];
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
}
