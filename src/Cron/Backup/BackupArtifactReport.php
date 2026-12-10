<?php

declare(strict_types=1);

namespace Faoxima\Cron\Backup;

use InvalidArgumentException;

final class BackupArtifactReport
{
    public const VERIFIED = 0;
    public const VERIFICATION_FAILED = 1;
    public const INPUT_ERROR = 2;
    public const DEPENDENCY_MISSING = 3;

    private function __construct(
        public readonly int $exitCode,
        public readonly bool $signed,
        public readonly string $code,
        public readonly string $message,
        public readonly ?array $archive
    ) {
    }

    public static function verified(BackupArtifactManifest $manifest, bool $signed): self
    {
        return new self(self::VERIFIED, $signed, 'verified', 'Archive and manifest integrity verified.', [
            'bytes' => $manifest->archive['size'],
            'sha256' => $manifest->archive['sha256'],
            'entries' => count($manifest->entries),
        ]);
    }

    public static function rejected(int $exitCode, bool $signed, string $code, string $message): self
    {
        if (!in_array($exitCode, [self::VERIFICATION_FAILED, self::INPUT_ERROR, self::DEPENDENCY_MISSING], true)) {
            throw new InvalidArgumentException('Invalid backup artifact failure status.');
        }
        return new self($exitCode, $signed, $code, $message, null);
    }

    public function toArray(): array
    {
        return [
            'report_version' => 1,
            'status' => match ($this->exitCode) {
                self::VERIFIED => 'verified',
                self::VERIFICATION_FAILED => 'verification_failed',
                self::INPUT_ERROR => 'input_error',
                self::DEPENDENCY_MISSING => 'dependency_missing',
            },
            'code' => $this->code,
            'mode' => $this->signed ? 'signed' : 'integrity',
            'integrity' => $this->exitCode === self::VERIFIED ? 'verified' : 'unverified',
            'authenticity' => $this->signed
                ? ($this->exitCode === self::VERIFIED ? 'verified_against_supplied_key' : 'unverified')
                : 'unchecked',
            'message' => $this->message,
            'archive' => $this->archive,
        ];
    }
}
