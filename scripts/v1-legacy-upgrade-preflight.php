<?php

declare(strict_types=1);

namespace Faoxima\Release\LegacyV1;

use Faoxima\Core\Release\PackagingPreflight;
use RuntimeException;

const OLD_REVISION = '982cf2369627f01ce38d8914611f33ec9371f25e';
const V1_REVISION = 'bf846aee3ce87fd4f40954c5b61754ccbd712c7b';
// Digest of the sorted runtime path, size, executable bit and SHA-256 tuples.
const OLD_MANIFEST = 'f1ed9984b5d1955860c13060d17075e4ec2285602c426736f94a113dd317d1c1';
const V1_MANIFEST = '13652960f60647e9ab0c18faac340e7282b5dc502188af2e3428aac95626ecec';
const MAX_ENTRIES = 8192;
const MAX_FILE_BYTES = 16 * 1024 * 1024;
const MAX_TOTAL_BYTES = 256 * 1024 * 1024;
const DEVELOPMENT = ['.github', 'docs', 'contracts', 'scripts/tests', 'tools/coordination', 'AGENTS.md', 'README.md'];
const LOCAL = ['.env', 'config.php', 'info.php', 'users.json', 'logs', 'storage', 'vpnbot/Default/config.php',
    'cronbot/users.txt', 'cronbot/users.json', 'cronbot/users.txt.new', 'cronbot/users.txt.tail.tmp',
    'cronbot/users.txt.recover.tmp'];

final class ScanFailure extends RuntimeException {}

function check(bool $condition, string $code): void
{
    if (!$condition) {
        throw new ScanFailure($code);
    }
}

function matchesPath(string $relative, array $prefixes): bool
{
    foreach ($prefixes as $prefix) {
        if ($relative === $prefix || str_starts_with($relative, $prefix . '/')) {
            return true;
        }
    }
    return false;
}

function protectedPath(string $relative): bool
{
    return matchesPath($relative, LOCAL)
        || (str_starts_with($relative, '.env.') && $relative !== '.env.example');
}

function rootPath(string $input): string
{
    check(str_starts_with($input, '/') && !preg_match('/[\x00-\x1f\x7f]/', $input), 'absolute_local_directory_required');
    $path = rtrim($input, '/');
    check($path !== '' && is_dir($path) && realpath($path) === $path, 'canonical_directory_required');
    return $path;
}

/** Compare filesystem identity and content-relevant metadata, excluding atime. */
function sameEntry(array $first, array $second): bool
{
    foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $name) {
        if ($first[$name] !== $second[$name]) {
            return false;
        }
    }
    return true;
}

function fingerprint(string $path, array $before, int &$total): array
{
    check($before['size'] <= MAX_FILE_BYTES && $before['size'] >= 0
        && $before['size'] <= MAX_TOTAL_BYTES - $total, 'byte_budget_exceeded');
    $file = @fopen($path, 'rb');
    check(is_resource($file), 'unreadable_managed_file');
    try {
        $opened = fstat($file);
        check(is_array($opened) && sameEntry($before, $opened), 'unstable_managed_file');
        $context = hash_init('sha256');
        $read = hash_update_stream($context, $file, $before['size'] + 1);
        $after = fstat($file);
        clearstatcache(true, $path);
        $pathState = @lstat($path);
        check($read === $before['size'] && is_array($after) && sameEntry($before, $after)
            && is_array($pathState) && sameEntry($before, $pathState), 'unstable_managed_file');
        $total += $read;
        return [$read, (bool) ($before['mode'] & 0111), hash_final($context)];
    } finally {
        fclose($file);
    }
}

/** Installed scans only read known baseline paths and never emit installed hashes. */
function scan(string $root, ?array $known = null): array
{
    $files = [];
    $unknown = 0;
    $entries = 0;
    $bytes = 0;
    $walk = static function (string $relative, int $depth) use ($root, $known, &$walk, &$files, &$unknown, &$entries, &$bytes): void {
        check($depth <= 16, 'depth_budget_exceeded');
        $directory = $root . ($relative === '' ? '' : '/' . $relative);
        clearstatcache(true, $directory);
        $before = @lstat($directory);
        check(is_array($before) && ($before['mode'] & 0170000) === 0040000
            && realpath($directory) === $directory, 'unsafe_directory');
        $names = @scandir($directory, SCANDIR_SORT_NONE);
        check(is_array($names), 'unreadable_directory');
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            check(++$entries <= MAX_ENTRIES, 'entry_budget_exceeded');
            $entry = $relative === '' ? $name : "$relative/$name";
            check(preg_match('~\A[a-zA-Z0-9._+/@ -]{1,256}\z~D', $entry) === 1, 'unsupported_path');
            if (protectedPath($entry) || matchesPath($entry, DEVELOPMENT)) {
                continue;
            }
            $path = "$root/$entry";
            clearstatcache(true, $path);
            $stat = @lstat($path);
            check(is_array($stat), 'unstable_entry');
            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                $walk($entry, $depth + 1);
                continue;
            }
            check($type === 0100000 && $stat['nlink'] === 1, 'unsupported_file_type');
            if ($known !== null && !isset($known[$entry])) {
                $unknown++;
                continue;
            }
            $files[$entry] = fingerprint($path, $stat, $bytes);
        }
        clearstatcache(true, $directory);
        $after = @lstat($directory);
        check(is_array($after) && sameEntry($before, $after), 'unstable_directory');
    };
    $walk('', 0);
    ksort($files, SORT_STRING);
    return ['files' => $files, 'unclassified' => $unknown, 'bytes' => $bytes,
        'sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))];
}

function inspect(string $oldRoot, string $candidateRoot, string $installedRoot): array
{
    [$oldRoot, $candidateRoot, $installedRoot] = array_map(rootPath(...), [$oldRoot, $candidateRoot, $installedRoot]);
    check(count(array_unique([$oldRoot, $candidateRoot, $installedRoot])) === 3, 'separate_copies_required');
    $old = scan($oldRoot);
    $candidate = scan($candidateRoot);
    check(hash_equals(OLD_MANIFEST, $old['sha256']) && hash_equals(V1_MANIFEST, $candidate['sha256']), 'reference_runtime_mismatch');
    foreach (['config.php', 'vpnbot/Default/config.php'] as $template) {
        $path = "$candidateRoot/$template";
        check(is_file($path) && !is_link($path), 'candidate_public_template_required');
    }
    $package = PackagingPreflight::inspect($candidateRoot);
    $installed = scan($installedRoot, $old['files']);
    $missing = [];
    $changed = [];
    $installerAbsent = [];
    foreach ($old['files'] as $path => $file) {
        if (!isset($installed['files'][$path])) {
            if (str_starts_with($path, 'installer/') && !file_exists($installedRoot . '/installer')) {
                $installerAbsent[] = $path;
            } else {
                $missing[] = $path;
            }
        } elseif ($installed['files'][$path] !== $file) {
            $changed[] = $path;
        }
    }
    $affected = array_filter($installed['files'], static fn (array $file, string $path): bool =>
        isset($candidate['files'][$path]) && $file !== $candidate['files'][$path], ARRAY_FILTER_USE_BOTH);
    $blocked = $missing !== [] || $changed !== [] || $installed['unclassified'] !== 0 || $package['status'] !== 'passed';
    return [
        'status' => $blocked ? 'review_required' : 'matched_offline_copy',
        'baseline' => ['revision' => OLD_REVISION, 'runtime_files' => count($old['files']), 'manifest_sha256' => $old['sha256']],
        'candidate' => ['revision' => V1_REVISION, 'runtime_files' => count($candidate['files']),
            'manifest_sha256' => $candidate['sha256'], 'packaging_hygiene' => $package['status'],
            'packaging_violations' => $package['hygiene']['counts']['violations']],
        'local_copy' => ['compared' => count($installed['files']), 'changed_managed_paths' => $changed,
            'missing_managed_paths' => $missing, 'installer_paths_absent' => count($installerAbsent),
            'unclassified_files' => $installed['unclassified']],
        'candidate_changes' => ['updated_present_paths' => count($affected),
            'added_paths' => count(array_diff_key($candidate['files'], $old['files'])),
            'retired_paths' => count(array_diff_key($old['files'], $candidate['files']))],
        'protected' => ['paths' => LOCAL, 'environment_overlays' => '.env.* except .env.example', 'contents' => 'not_read'],
        'release_decision' => 'hold',
    ];
}

if (realpath($argv[0] ?? '') === __FILE__) {
    if (PHP_SAPI !== 'cli') {
        exit(2);
    }
    if ($argc === 2 && $argv[1] === '--help') {
        echo "Usage: php scripts/v1-legacy-upgrade-preflight.php --old-reference /dir --candidate /dir --installed-copy /dir\n";
        exit(0);
    }
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    try {
        check($argc === 7 && $argv[1] === '--old-reference' && $argv[3] === '--candidate' && $argv[5] === '--installed-copy',
            'expected_three_offline_copies');
        require_once dirname(__DIR__) . '/src/bootstrap.php';
        $report = inspect($argv[2], $argv[4], $argv[6]);
        $exit = $report['status'] === 'matched_offline_copy' ? 0 : 1;
    } catch (ScanFailure $error) {
        $report = ['status' => 'rejected', 'code' => $error->getMessage(), 'release_decision' => 'hold'];
        $exit = 2;
    } catch (\Throwable) {
        $report = ['status' => 'rejected', 'code' => 'offline_preflight_failed', 'release_decision' => 'hold'];
        $exit = 2;
    }
    echo json_encode(['format' => 'yasb-v1-legacy-upgrade-preflight-v1'] + $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit($exit);
}
