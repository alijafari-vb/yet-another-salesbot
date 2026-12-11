<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Bounded, read-only policy check for an operator-selected, stable publication tree. */
final class ConfigurationHygiene
{
    private const MAX_ENTRIES = 8_192;
    private const MAX_FILES = 4_096;
    private const MAX_DEPTH = 16;
    private const MAX_RELATIVE_BYTES = 256;
    private const MAX_FILE_BYTES = 16_777_216;
    private const MAX_TREE_BYTES = 268_435_456;
    private const MAX_FINDINGS = 24;
    private const FILE = 0100000;
    private const DIRECTORY = 0040000;

    // Exact audited public files from the SETUP-031 base. Only these files may be opened.
    private const PUBLIC_FILES = [
        '.env.example' => [486, 'f8065156b7c88f600047cf93391fcc77ce25edfd1e3bd72bc5936ac38361875e'],
        'config.php' => [12043, '6793240cc90a38636aeaaab84007640d2a3cea80a40ae6d89dc9d26e6d787994'],
        'vpnbot/Default/config.php' => [34, '770d95dad8cb60e94368e9c635b8e5f7440d6de6936c9aa565e0ec707fa45e7f'],
        'docker/phpmyadmin/config.user.inc.php' => [139, 'c2a4dc6c378c779f6ccc1b7e434278343c80e2033e010d738f02971fecd5d0c4'],
        'scripts/tests/fixtures/core-028-quote-schema.sql' => [244, '7d851d1e1ff3ab5acbf8c6519e01c225843773e147db1baaeef74c81c5872725'],
        'scripts/tests/fixtures/core-034-journal-schema.sql' => [240, '741f5ff26c672ec8a3dc6da3962b11e7fab4fba3955f872ff6ee97359b9711ab'],
        'scripts/tests/fixtures/rel-025-outbox-schema.sql' => [727, 'f6dc661a3c9dfc8b873231ac395b0c0276f50cd6fabf09ea2ef2c117c0408f52'],
        'scripts/tests/fixtures/rel-026-inbox-schema.sql' => [757, '2b103cf17642ed0b90ac9f715a74f2d172df75b725b7bd672b8a03cdc910790f'],
        'scripts/tests/fixtures/rel-029-event-flow-schema.sql' => [533, '93f9a29327aa3a233e3d65dcb80bca267946f30aadf2eb49c19e695a3f44fb26'],
    ];

    private const LOCAL_NAMES = [
        '.env' => 'environment_file', '.envrc' => 'environment_file',
        'config.php' => 'local_configuration', 'config.local.php' => 'local_configuration',
        'local.config.php' => 'local_configuration', 'config.inc.php' => 'local_configuration',
        'config.user.inc.php' => 'local_configuration', 'auth.json' => 'local_configuration',
        'docker-compose.override.yml' => 'local_configuration', 'docker-compose.override.yaml' => 'local_configuration',
        'compose.override.yml' => 'local_configuration', 'compose.override.yaml' => 'local_configuration',
        '.netrc' => 'local_configuration', '.npmrc' => 'local_configuration',
        '.my.cnf' => 'local_configuration', '.htpasswd' => 'local_configuration',
        '.aws' => 'local_configuration', 'secrets' => 'local_configuration',
        '.ssh' => 'key_material', 'id_rsa' => 'key_material', 'id_dsa' => 'key_material',
        'id_ecdsa' => 'key_material', 'id_ed25519' => 'key_material',
        'users.json' => 'data_artifact', 'backup.json' => 'data_artifact', 'backup.sig' => 'data_artifact',
        'backup.zip' => 'data_artifact', 'backup.sql' => 'data_artifact',
        'backup' => 'data_artifact', 'backups' => 'data_artifact', 'dumps' => 'data_artifact',
        '.git' => 'repository_metadata',
    ];

    // Keep only public directory labels and rule-owned basename/suffixes in the outward report.
    private const PUBLIC_SEGMENTS = [
        'app', 'assets', 'config', 'cron', 'cronbot', 'data', 'docker', 'fixtures', 'installer',
        'panel', 'php', 'phpmyadmin', 'scripts', 'src', 'storage', 'tests', 'var', 'vendor', 'vpnbot', 'Default',
    ];

    private int $entries = 0;
    private int $files = 0;
    private int $directories = 0;
    private int $bytes = 0;
    private int $verified = 0;
    private int $violations = 0;
    private array $states = [];
    private array $findings = [];
    private array $issues = [];

    public static function inspect(string $root): array
    {
        $scan = new self();
        try {
            $root = self::absoluteRoot($root);
        } catch (InvalidArgumentException) {
            return self::failure('input_error', 'invalid_root');
        }
        try {
            $initial = self::rootState($root);
            if ($initial === null) {
                return self::failure('incomplete', 'root_unavailable');
            }
            $scan->visit($root, '', $initial['dev'], 0);
            foreach ($scan->states as $relative => $expected) {
                if (self::kind($expected) === self::DIRECTORY) {
                    continue;
                }
                $path = $root . '/' . $relative;
                if (!self::unchanged($path, $expected)) {
                    $scan->issue('path_changed');
                    continue;
                }
                if (isset(self::PUBLIC_FILES[$relative])) {
                    $scan->verifyPublic($path, $relative, $expected);
                }
            }
            // Directory snapshots detect replacements and additions made during the file checks.
            foreach ($scan->states as $relative => $expected) {
                if ($relative !== '' && self::kind($expected) === self::DIRECTORY
                    && !self::unchanged($root . '/' . $relative, $expected)) {
                    $scan->issue('path_changed');
                }
            }
            if (!self::unchanged($root, $initial)) {
                $scan->issue('path_changed');
            }
            if ($scan->files === 0 && $scan->issues === [] && $scan->violations === 0) {
                $scan->issue('empty_candidate');
            }
        } catch (RuntimeException $error) {
            // Limits abort traversal. They never turn a partial result into a pass.
            $code = $error->getMessage();
            $scan->issue(in_array($code, ['entry_limit', 'file_limit', 'size_limit'], true) ? $code : 'inspection_unavailable');
        } catch (Throwable) {
            $scan->issue('inspection_unavailable');
        }
        return $scan->report();
    }

    /** Fixed shape for errors before the candidate can be inspected. */
    public static function invalidArguments(): array
    {
        return self::failure('input_error', 'invalid_arguments');
    }

    private function visit(string $root, string $relative, int $device, int $depth): void
    {
        $path = $relative === '' ? $root : $root . '/' . $relative;
        $state = self::state($path);
        if ($state === null) {
            $this->issue('path_changed');
            return;
        }
        $kind = self::kind($state);
        if (!in_array($kind, [self::FILE, self::DIRECTORY], true) || $state['dev'] !== $device
            || ($kind === self::FILE && $state['nlink'] !== 1)) {
            $this->issue('unsupported_entry');
            return;
        }
        if (!self::canonical($path)) {
            $this->issue('path_changed');
            return;
        }
        if (($state['mode'] & 0444) === 0 || !is_readable($path)
            || ($kind === self::DIRECTORY && ($state['mode'] & 0111) === 0)) {
            $this->issue('entry_unreadable');
            return;
        }

        $this->states[$relative] = $state;
        if ($kind === self::FILE) {
            if (++$this->files > self::MAX_FILES) {
                throw new RuntimeException('file_limit');
            }
            if ($state['size'] < 0 || $state['size'] > self::MAX_FILE_BYTES || $state['size'] > self::MAX_TREE_BYTES - $this->bytes) {
                throw new RuntimeException('size_limit');
            }
            $this->bytes += $state['size'];
        } elseif ($relative !== '') {
            ++$this->directories;
        }

        if ($relative !== '') {
            if (isset(self::PUBLIC_FILES[$relative])) {
                if ($kind !== self::FILE) {
                    $this->issue('template_type_mismatch');
                }
                return;
            }
            // Backup source is public code. Its children still go through the policy.
            $violation = $relative === 'src/Cron/Backup' && $kind === self::DIRECTORY
                ? null : self::forbiddenName(basename($relative));
            if ($violation !== null) {
                [$rule, $basename] = $violation;
                $this->record($rule, self::redactedPath($relative, $basename));
                return;
            }
        }
        if ($kind !== self::DIRECTORY) {
            return;
        }
        $names = $this->children($path, $state);
        foreach ($names as $name) {
            $child = $relative === '' ? $name : $relative . '/' . $name;
            if ($depth >= self::MAX_DEPTH || strlen($child) > self::MAX_RELATIVE_BYTES) {
                $this->issue('path_limit');
                continue;
            }
            $this->visit($root, $child, $device, $depth + 1);
        }
    }

    private function children(string $path, array $expected): array
    {
        $stream = @opendir($path);
        if ($stream === false) {
            $this->issue('entry_unreadable');
            return [];
        }
        $names = $folded = [];
        try {
            if (!self::unchanged($path, $expected)) {
                $this->issue('path_changed');
                return [];
            }
            while (($name = @readdir($stream)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (++$this->entries > self::MAX_ENTRIES) {
                    throw new RuntimeException('entry_limit');
                }
                if (preg_match('/\A[A-Za-z0-9 ._+@~-]{1,120}\z/', $name) !== 1
                    || trim($name, ' ') !== $name || str_ends_with($name, '.')) {
                    $this->issue('ambiguous_name');
                    continue;
                }
                $key = strtolower($name);
                if (isset($folded[$key])) {
                    $this->issue('ambiguous_name');
                }
                $folded[$key] = true;
                $names[] = $name;
            }
        } finally {
            closedir($stream);
        }
        if (!self::unchanged($path, $expected)) {
            $this->issue('path_changed');
            return [];
        }
        sort($names, SORT_STRING);
        return $names;
    }

    private function verifyPublic(string $path, string $relative, array $expected): void
    {
        [$bytes, $approved] = self::PUBLIC_FILES[$relative];
        $rule = str_ends_with($relative, '.sql') ? 'public_schema_mismatch' : 'public_template_mismatch';
        if ($expected['size'] !== $bytes) {
            $this->record($rule, $relative);
            return;
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            $this->issue('entry_unreadable');
            return;
        }
        try {
            if (self::metadata(@fstat($stream)) !== $expected || !self::unchanged($path, $expected)) {
                $this->issue('path_changed');
                return;
            }
            // Let the hash extension consume the stream. No candidate bytes enter a PHP string or report.
            $hash = hash_init('sha256');
            $read = @hash_update_stream($hash, $stream, $bytes + 1);
            if (self::metadata(@fstat($stream)) !== $expected || !self::unchanged($path, $expected)) {
                $this->issue('path_changed');
                return;
            }
            if ($read !== $bytes || !feof($stream)) {
                $this->issue('template_read_incomplete');
                return;
            }
            if (hash_equals($approved, hash_final($hash))) {
                ++$this->verified;
            } else {
                $this->record($rule, $relative);
            }
        } finally {
            fclose($stream);
        }
    }

    private static function forbiddenName(string $name): ?array
    {
        $name = strtolower($name);
        if (isset(self::LOCAL_NAMES[$name])) {
            return [self::LOCAL_NAMES[$name], $name];
        }
        if (str_starts_with($name, '.env.')) {
            return ['environment_file', '.env.[redacted]'];
        }
        if (str_ends_with($name, '.env')) {
            return ['environment_file', '[redacted].env'];
        }
        if (preg_match('/\.(?:key|pem|p12|pfx|ppk|jks|keystore)\z/', $name, $match) === 1) {
            return ['key_material', '[redacted]' . $match[0]];
        }
        if (preg_match('/\Abackup-[0-9]+-[a-f0-9]+\.zip\z/', $name) === 1) {
            return ['data_artifact', 'backup-[redacted].zip'];
        }
        if (preg_match('/\.(?:sql(?:\.(?:tmp(?:\.err)?|gz|bz2|xz|zst))?|sqlite3?(?:-(?:wal|shm|journal))?|db[23]?(?:-(?:wal|shm|journal))?|dump|bak|backup|bkp)\z/',
            $name, $match) === 1) {
            return ['data_artifact', '[redacted]' . $match[0]];
        }
        if (preg_match('/\.(?:zip|tar(?:\.(?:gz|bz2|xz|zst))?|tgz|tbz2|txz|7z|rar|gz|bz2|xz|zst)\z/', $name, $match) === 1) {
            return ['opaque_archive', '[redacted]' . $match[0]];
        }
        return null;
    }

    private static function redactedPath(string $relative, string $basename): string
    {
        $segments = explode('/', $relative);
        array_pop($segments);
        foreach ($segments as &$segment) {
            if (!in_array($segment, self::PUBLIC_SEGMENTS, true)) {
                $segment = '[redacted]';
            }
        }
        unset($segment);
        return implode('/', [...$segments, $basename]);
    }

    private function record(string $rule, string $path): void
    {
        ++$this->violations;
        $key = $rule . "\0" . $path;
        if (!isset($this->findings[$key])) {
            $this->findings[$key] = ['rule' => $rule, 'path' => $path, 'count' => 0];
        }
        ++$this->findings[$key]['count'];
    }

    private function issue(string $rule): void
    {
        $this->issues[$rule] = ($this->issues[$rule] ?? 0) + 1;
    }

    private function report(?string $status = null): array
    {
        ksort($this->findings, SORT_STRING);
        ksort($this->issues, SORT_STRING);
        $findings = array_slice(array_values($this->findings), 0, self::MAX_FINDINGS);
        return [
            'report_version' => 1,
            'policy_version' => 1,
            'status' => $status ?? ($this->issues !== [] ? 'incomplete' : ($this->violations > 0 ? 'violations_found' : 'passed')),
            'counts' => [
                'entries_seen' => $this->entries,
                'regular_files' => $this->files,
                'directories' => $this->directories,
                'public_files_verified' => $this->verified,
                'violations' => $this->violations,
                'issues' => array_sum($this->issues),
                'violations_without_details' => $this->violations - array_sum(array_column($findings, 'count')),
            ],
            'findings' => $findings,
            'issues' => array_map(static fn (string $rule, int $count): array => compact('rule', 'count'),
                array_keys($this->issues), array_values($this->issues)),
        ];
    }

    private static function failure(string $status, string $rule): array
    {
        $scan = new self();
        $scan->issue($rule);
        return $scan->report($status);
    }

    private static function absoluteRoot(string $root): string
    {
        if ($root === '' || strlen($root) > 1024 || str_contains($root, '://')
            || preg_match('/[\x00-\x1f\x7f]/', $root) !== 0 || str_contains($root, '\\')) {
            throw new InvalidArgumentException();
        }
        if (!str_starts_with($root, '/')) {
            $cwd = getcwd();
            if ($cwd === false) {
                throw new InvalidArgumentException();
            }
            $root = $cwd . '/' . $root;
        }
        $segments = array_diff(explode('/', $root), ['', '.']);
        if ($segments === [] || in_array('..', $segments, true)) {
            throw new InvalidArgumentException();
        }
        return '/' . implode('/', $segments);
    }

    private static function state(string $path): ?array
    {
        clearstatcache(true);
        return self::metadata(@lstat($path));
    }

    private static function rootState(string $root): ?array
    {
        $prefix = '';
        foreach (explode('/', substr($root, 1)) as $segment) {
            $prefix .= '/' . $segment;
            $state = self::state($prefix);
            if ($state === null || self::kind($state) !== self::DIRECTORY) {
                return null;
            }
        }
        return self::canonical($root) ? $state : null;
    }

    private static function metadata(array|false $stat): ?array
    {
        return $stat === false ? null : array_intersect_key($stat, array_flip(['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime', 'uid', 'gid']));
    }

    private static function kind(array $state): int
    {
        return $state['mode'] & 0170000;
    }

    private static function canonical(string $path): bool
    {
        clearstatcache(true);
        return @realpath($path) === $path;
    }

    private static function unchanged(string $path, array $state): bool
    {
        return self::state($path) === $state && self::canonical($path);
    }
}
