<?php

declare(strict_types=1);

namespace Faoxima\Cron\Backup;

use JsonException;
use RuntimeException;

final class BackupArtifactManifest
{
    private const FORMAT = 'faoxima-backup-artifact';
    private const VERSION = 1;

    /** @var array{size: int, sha256: string} */
    public readonly array $archive;

    /** @var array<string, array{size: int, sha256: string}|null> */
    public readonly array $entries;

    public function __construct(array $archive, array $entries)
    {
        $this->archive = self::digest($archive);
        if ($this->archive['size'] === 0) {
            throw new RuntimeException('Backup artifact archive must not be empty');
        }

        $normalized = [];
        foreach ($entries as $name => $entry) {
            $directory = str_ends_with((string) $name, '/');
            $path = $directory ? substr((string) $name, 0, -1) : (string) $name;
            if (str_contains($path, '\\') || str_contains($path, ':')
                || preg_match('//u', $path) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
                || array_intersect(['', '.', '..'], explode('/', $path)) !== []) {
                throw new RuntimeException('Backup artifact entry name is invalid');
            }
            if ($directory !== ($entry === null)) {
                throw new RuntimeException('Backup artifact entry type is invalid');
            }
            $normalized[$name] = $directory ? null : self::digest($entry);
        }
        if (($normalized['backup.sql']['size'] ?? 0) === 0) {
            throw new RuntimeException('Backup artifact manifest has no usable SQL entry');
        }
        ksort($normalized, SORT_STRING);
        $this->entries = $normalized;
    }

    public function toJson(): string
    {
        try {
            return json_encode([
                'format' => self::FORMAT,
                'version' => self::VERSION,
                'archive' => $this->archive,
                'entries' => $this->entries,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $error) {
            throw new RuntimeException('Backup artifact manifest cannot be encoded', 0, $error);
        }
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('Backup artifact manifest is invalid JSON', 0, $error);
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['version'] ?? null) !== self::VERSION
            || !is_array($data['archive'] ?? null) || !is_array($data['entries'] ?? null)) {
            throw new RuntimeException('Backup artifact manifest format or version is invalid');
        }
        $manifest = new self($data['archive'], $data['entries']);
        // This rejects duplicate and unknown fields and makes the signed bytes unambiguous.
        if ($manifest->toJson() !== $json) {
            throw new RuntimeException('Backup artifact manifest is not canonical');
        }
        return $manifest;
    }

    /** Explicit verification used by the isolated signed rehearsal. Inputs are raw Ed25519 bytes. */
    public function verifyDetachedSignature(string $signature, string $publicKey): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('Backup artifact signature verification requires Sodium');
        }
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !sodium_crypto_sign_verify_detached($signature, $this->toJson(), $publicKey)) {
            throw new RuntimeException('Backup artifact signature is invalid');
        }
    }

    private static function digest(mixed $value): array
    {
        if (!is_array($value) || count($value) !== 2 || !is_int($value['size'] ?? null) || $value['size'] < 0
            || !is_string($value['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $value['sha256']) !== 1) {
            throw new RuntimeException('Backup artifact digest is invalid');
        }
        return ['size' => $value['size'], 'sha256' => $value['sha256']];
    }
}
