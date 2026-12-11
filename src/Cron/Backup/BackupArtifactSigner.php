<?php

declare(strict_types=1);

namespace Faoxima\Cron\Backup;

use InvalidArgumentException;
use RuntimeException;
use SodiumException;
use ZipArchive;

final class BackupArtifactSigner
{
    // Match the admitted offline verifier's acceptance bounds.
    private const MAX_ARCHIVE_BYTES = 536_870_912;
    private const MAX_MANIFEST_BYTES = 1_048_576;
    private const MAX_ENTRIES = 4_096;
    private const MAX_ENTRY_BYTES = 1_073_741_824;

    public static function sign(string $archive, string $manifest, string $expected, string $key, string $output): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $expected) !== 1) {
            throw new InvalidArgumentException('invalid_expected_sha256');
        }
        if (!class_exists(ZipArchive::class) || !method_exists(ZipArchive::class, 'getStreamIndex')
            || !function_exists('sodium_crypto_sign_detached') || !function_exists('sodium_crypto_sign_verify_detached')
            || !function_exists('sodium_crypto_sign_publickey_from_secretkey') || !function_exists('sodium_memzero')
            || !function_exists('flock') || !function_exists('fsync') || !function_exists('link')) {
            throw new RuntimeException('dependency_missing');
        }

        $output = self::localPath($output);
        $directory = dirname($output);
        $directoryId = self::outputDirectoryId($directory);
        if (@lstat($output) !== false) {
            throw new RuntimeException('output_exists');
        }

        $inputs = [];
        $work = null;
        $workId = null;
        try {
            $inputs['manifest'] = self::openInput($manifest, self::MAX_MANIFEST_BYTES);
            $bytes = self::readInput($inputs['manifest']);
            try {
                $inventory = BackupArtifactManifest::fromJson($bytes);
            } catch (RuntimeException) {
                throw new RuntimeException('invalid_manifest');
            }
            self::checkInventory($inventory);
            if (!hash_equals($expected, $inventory->archive['sha256'])) {
                throw new RuntimeException('expected_archive_mismatch');
            }

            $inputs['archive'] = self::openInput($archive, self::MAX_ARCHIVE_BYTES);
            if ($inputs['archive']['state']['size'] !== $inventory->archive['size']) {
                throw new RuntimeException('archive_mismatch');
            }
            $staging = $directory . '/.backup-sign-' . bin2hex(random_bytes(16));
            if (!@mkdir($staging, 0700)) {
                throw new RuntimeException('staging_failed');
            }
            $work = $staging;
            $workId = self::outputDirectoryId($work);
            $snapshot = $work . '/archive.zip';
            self::snapshot($inputs['archive'], $snapshot);
            // BackupRuntime hashes and then reopens a path in ZipArchive. Give it a private copy
            // of the pinned bytes so both reads use the same archive, without relying on path timing.
            try {
                BackupRuntime::verifyArtifact($snapshot, $inventory);
            } catch (RuntimeException) {
                throw new RuntimeException('archive_mismatch');
            }
            if (!@unlink($snapshot)) {
                throw new RuntimeException('staging_failed');
            }

            $inputs['key'] = self::openInput($key, SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, secret: true);
            $signature = self::signManifest($inputs['key'], $inventory, $bytes);
            // A second digest of the pinned source catches even same-length, same-second edits.
            self::verifyCurrentArchive($inputs['archive'], $expected);
            if (!hash_equals($bytes, self::readInput($inputs['manifest']))) {
                throw new RuntimeException('input_changed');
            }

            $pending = $work . '/signature';
            self::writeSignature($pending, $signature);
            foreach ($inputs as $input) {
                self::checkInput($input);
            }
            if (self::directoryId($directory) !== $directoryId || self::directoryId($work) !== $workId) {
                throw new RuntimeException('output_directory_changed');
            }
            // Link publishes the complete file with an atomic no-replace operation on a local filesystem.
            if (!@link($pending, $output)) {
                clearstatcache(true, $output);
                throw new RuntimeException(@lstat($output) === false ? 'publication_failed' : 'output_exists');
            }
        } finally {
            foreach ($inputs as $input) {
                fclose($input['stream']);
            }
            if ($work !== null && $workId !== null && self::directoryId($work) === $workId) {
                @unlink($work . '/archive.zip');
                @unlink($work . '/signature');
                @rmdir($work);
            }
        }
    }

    private static function localPath(string $file): string
    {
        if ($file === '' || strlen($file) > 4096 || str_contains($file, '://')
            || preg_match('/[\x00-\x1f\x7f]/', $file) === 1 || str_ends_with($file, '/')) {
            throw new InvalidArgumentException('invalid_local_path');
        }
        if (!str_starts_with($file, '/')) {
            $cwd = getcwd();
            if ($cwd === false) {
                throw new InvalidArgumentException('invalid_local_path');
            }
            $file = $cwd . '/' . $file;
        }
        $parts = explode('/', $file);
        if (in_array('..', $parts, true) || end($parts) === '.') {
            throw new InvalidArgumentException('invalid_local_path');
        }
        return '/' . implode('/', array_diff($parts, ['', '.']));
    }

    private static function fileState(array|false $stat): ?array
    {
        return $stat === false ? null : array_intersect_key($stat,
            array_flip(['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime']));
    }

    private static function pathState(string $path): ?array
    {
        clearstatcache(true);
        return @realpath($path) === $path ? self::fileState(@lstat($path)) : null;
    }

    private static function outputDirectoryId(string $directory): array
    {
        return self::directoryId($directory) ?? throw new InvalidArgumentException('invalid_output_directory');
    }

    private static function directoryId(string $directory): ?array
    {
        $state = self::pathState($directory);
        if ($state === null || ($state['mode'] & 0170000) !== 0040000 || ($state['mode'] & 0022) !== 0) {
            return null;
        }
        return [$state['dev'], $state['ino'], $state['uid'], $state['mode']];
    }

    private static function openInput(string $file, int $limit, bool $secret = false): array
    {
        $path = self::localPath($file);
        $state = self::pathState($path);
        if ($state === null || ($state['mode'] & 0170000) !== 0100000
            || $state['size'] < 1 || $state['size'] > $limit) {
            throw new InvalidArgumentException('invalid_input_file');
        }
        if ($secret && ($state['size'] !== $limit || !in_array($state['mode'] & 07777, [0400, 0600], true))) {
            throw new InvalidArgumentException('invalid_secret_key_file');
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new InvalidArgumentException('invalid_input_file');
        }
        $input = ['path' => $path, 'stream' => $stream, 'state' => $state];
        try {
            if (!@flock($stream, LOCK_SH | LOCK_NB)) {
                throw new RuntimeException('input_lock_unavailable');
            }
            self::checkInput($input);
        } catch (RuntimeException $error) {
            fclose($stream);
            throw $error;
        }
        return $input;
    }

    private static function checkInput(array $input): void
    {
        if (self::fileState(fstat($input['stream'])) !== $input['state']
            || self::pathState($input['path']) !== $input['state']) {
            throw new RuntimeException('input_changed');
        }
    }

    private static function readInput(array $input): string
    {
        $size = $input['state']['size'];
        $bytes = @rewind($input['stream']) ? @stream_get_contents($input['stream'], $size + 1) : false;
        if ($bytes === false || strlen($bytes) !== $size) {
            throw new RuntimeException('input_changed');
        }
        return $bytes;
    }

    private static function checkInventory(BackupArtifactManifest $inventory): void
    {
        if ($inventory->archive['size'] > self::MAX_ARCHIVE_BYTES || count($inventory->entries) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('limits_exceeded');
        }
        $remaining = self::MAX_ENTRY_BYTES;
        foreach ($inventory->entries as $entry) {
            $remaining -= $entry['size'] ?? 0;
            if ($remaining < 0) {
                throw new InvalidArgumentException('limits_exceeded');
            }
        }
    }

    private static function snapshot(array $input, string $path): void
    {
        $target = @fopen($path, 'xb');
        if ($target === false) {
            throw new RuntimeException('staging_failed');
        }
        try {
            $size = $input['state']['size'];
            if (@stream_copy_to_stream($input['stream'], $target, $size + 1) !== $size || !@fflush($target)) {
                throw new RuntimeException('snapshot_failed');
            }
        } finally {
            fclose($target);
        }
        self::checkInput($input);
    }

    private static function verifyCurrentArchive(array $input, string $expected): void
    {
        $size = $input['state']['size'];
        $hash = hash_init('sha256');
        if (!@rewind($input['stream']) || @hash_update_stream($hash, $input['stream'], $size + 1) !== $size
            || !hash_equals($expected, hash_final($hash))) {
            throw new RuntimeException('input_changed');
        }
    }

    private static function signManifest(array $input, BackupArtifactManifest $manifest, string $bytes): string
    {
        $secret = self::readInput($input);
        try {
            $signature = sodium_crypto_sign_detached($bytes, $secret);
            // This checks the raw secret key encoding. Verification by an operator still uses an independent key.
            $manifest->verifyDetachedSignature($signature, sodium_crypto_sign_publickey_from_secretkey($secret));
            return $signature;
        } catch (SodiumException | RuntimeException) {
            throw new InvalidArgumentException('invalid_secret_key');
        } finally {
            sodium_memzero($secret);
        }
    }

    private static function writeSignature(string $path, string $signature): void
    {
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new RuntimeException('staging_failed');
        }
        try {
            if (!@chmod($path, 0600) || @fwrite($stream, $signature) !== SODIUM_CRYPTO_SIGN_BYTES
                || !@fflush($stream) || !@fsync($stream)) {
                throw new RuntimeException('staging_failed');
            }
        } finally {
            fclose($stream);
        }
    }
}
