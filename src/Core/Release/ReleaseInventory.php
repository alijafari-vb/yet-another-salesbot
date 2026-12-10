<?php

declare(strict_types=1);

namespace Faoxima\Core\Release;

use JsonException;
use RuntimeException;

final class ReleaseInventory
{
    private const FORMAT = 'yasb-release-inventory';
    private const SCHEMA = 1;
    private const SOURCES = ['src' => ['php'], 'app/assets' => ['js', 'css']];
    private const MAX_MANIFEST_BYTES = 2_097_152;
    private const MAX_FILES = 4096;
    private const MAX_VISITED = 16_384;
    private const MAX_FILE_BYTES = 16_777_216;
    private const MAX_TOTAL_BYTES = 268_435_456;
    private const MAX_DEPTH = 16;
    private const DIRECTORY = 0040000;
    private const FILE = 0100000;

    /** @param array<string, array{size: int, sha256: string}> $files */
    private function __construct(
        public readonly string $release,
        public readonly array $files,
        public readonly int $totalBytes,
    ) {
    }

    public static function build(string $directory, string $release): self
    {
        self::validateRelease($release);
        [$root, $rootState] = self::localPath($directory, self::DIRECTORY);

        $files = [];
        $visited = $total = 0;
        foreach (self::SOURCES as $source => $extensions) {
            // Walk each component before opening it, including app in app/assets.
            $path = $root;
            foreach (explode('/', $source) as $component) {
                $path .= '/' . $component;
                $stat = self::state($path);
                if ($stat === false || self::type($stat) !== self::DIRECTORY) {
                    continue 2;
                }
            }
            self::scan($root, $source, $extensions, $files, $visited, $total);
        }
        if (!self::sameState($rootState, self::state($root))) {
            throw new RuntimeException('The release tree changed during inventory. Retry with a stable copy.');
        }
        if ($files === []) {
            throw new RuntimeException('The tree contains no allowlisted source files.');
        }
        ksort($files, SORT_STRING);
        return new self($release, $files, $total);
    }

    public static function fromFile(string $input): self
    {
        if (!str_ends_with($input, '.json') || !self::allowedSegment(basename($input))) {
            throw new RuntimeException('Supply a local inventory with a plain .json filename.');
        }
        [$path, $stat] = self::localPath($input, self::FILE);
        if ($stat['size'] < 1 || $stat['size'] > self::MAX_MANIFEST_BYTES) {
            throw new RuntimeException('Inventory JSON is empty or exceeds 2 MiB.');
        }
        $json = self::readStable($path, $stat, static fn ($stream) => @stream_get_contents($stream, $stat['size']));
        if (!is_string($json) || strlen($json) !== $stat['size']) {
            throw new RuntimeException('Inventory JSON could not be read completely.');
        }
        return self::fromJson($json);
    }

    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_MANIFEST_BYTES) {
            throw new RuntimeException('Inventory JSON exceeds 2 MiB.');
        }
        try {
            $data = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Inventory JSON is invalid.');
        }
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ($data['schema_version'] ?? null) !== self::SCHEMA
            || !is_string($data['release'] ?? null) || !is_array($data['files'] ?? null)
            || $data['files'] === [] || count($data['files']) > self::MAX_FILES) {
            throw new RuntimeException('Inventory format, version or file count is invalid.');
        }
        self::validateRelease($data['release']);
        $files = [];
        $total = 0;
        foreach ($data['files'] as $path => $file) {
            if (!is_string($path) || !self::allowedSource($path) || !is_array($file)
                || !is_int($file['size'] ?? null) || $file['size'] < 0
                || !is_string($file['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $file['sha256']) !== 1) {
                throw new RuntimeException('Inventory has an invalid or excluded source entry.');
            }
            self::checkSize($file['size'], $total);
            $total += $file['size'];
            $files[$path] = ['size' => $file['size'], 'sha256' => $file['sha256']];
        }
        ksort($files, SORT_STRING);
        $inventory = new self($data['release'], $files, $total);
        // Exact re-encoding rejects duplicate keys, unknown fields and alternate ordering.
        if ($inventory->toJson() !== $json) {
            throw new RuntimeException('Inventory JSON is not canonical. Use the original inventory output.');
        }
        return $inventory;
    }

    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'schema_version' => self::SCHEMA,
            'release' => $this->release,
            'files' => $this->files,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private static function validateRelease(string $release): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/', $release) !== 1) {
            throw new RuntimeException('Supply a release label of 1–64 letters, digits or . _ + - beginning with a letter or digit.');
        }
    }

    private static function allowedSegment(string $segment): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,95}\z/', $segment) === 1
            && preg_match('/(?:^|[._-])(?:cache|config|configuration|env|logs?|storage|uploads?|generated|vendor|node_modules|dist|build|runtime|data|backups?|keys?|tokens?|sessions?|private)(?:$|[._-])|credentials?|secrets?|passwords?/i',
                $segment) !== 1;
    }

    private static function allowedSource(string $path): bool
    {
        if (strlen($path) > 256 || substr_count($path, '/') > self::MAX_DEPTH) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if (!self::allowedSegment($part)) {
                return false;
            }
        }
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        foreach (self::SOURCES as $source => $extensions) {
            if (str_starts_with($path, $source . '/') && in_array($extension, $extensions, true)) {
                return true;
            }
        }
        return false;
    }

    private static function scan(string $root, string $relative, array $extensions, array &$files, int &$visited, int &$total): void
    {
        $directory = $root . '/' . $relative;
        $initial = self::state($directory);
        if ($initial === false || self::type($initial) !== self::DIRECTORY) {
            throw new RuntimeException('An allowlisted source directory changed while scanning.');
        }
        $handle = @opendir($directory);
        if ($handle === false) {
            throw new RuntimeException('An allowlisted source directory could not be opened.');
        }
        try {
            if (!self::sameState($initial, self::state($directory))) {
                throw new RuntimeException('An allowlisted source directory changed while opening it.');
            }
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if (++$visited > self::MAX_VISITED) {
                    throw new RuntimeException('The inventory exceeded its directory traversal limit.');
                }
                if (!self::allowedSegment($name)) {
                    continue;
                }
                $file = $relative . '/' . $name;
                if (strlen($file) > 256 || substr_count($file, '/') > self::MAX_DEPTH) {
                    throw new RuntimeException('An allowlisted source path exceeded the length or depth limit.');
                }
                $path = $root . '/' . $file;
                $stat = self::state($path);
                if ($stat === false) {
                    throw new RuntimeException('A source path changed while scanning.');
                }
                if (self::type($stat) === self::DIRECTORY) {
                    self::scan($root, $file, $extensions, $files, $visited, $total);
                } elseif (self::type($stat) === self::FILE && $stat['nlink'] === 1
                    && in_array(pathinfo($file, PATHINFO_EXTENSION), $extensions, true)) {
                    if (count($files) >= self::MAX_FILES) {
                        throw new RuntimeException('The inventory exceeded its file count limit.');
                    }
                    self::checkSize($stat['size'], $total);
                    $sha256 = self::readStable($path, $stat, static function ($stream) use ($stat): string {
                        $hash = hash_init('sha256');
                        if (@hash_update_stream($hash, $stream, $stat['size']) !== $stat['size']) {
                            throw new RuntimeException('An allowlisted source file could not be hashed completely.');
                        }
                        return hash_final($hash);
                    });
                    $files[$file] = ['size' => $stat['size'], 'sha256' => $sha256];
                    $total += $stat['size'];
                }
            }
        } finally {
            closedir($handle);
        }
        if (!self::sameState($initial, self::state($directory))) {
            throw new RuntimeException('A source directory changed during inventory. Retry with a stable copy.');
        }
    }

    private static function checkSize(int $size, int $total): void
    {
        if ($size > self::MAX_FILE_BYTES || $size > self::MAX_TOTAL_BYTES - $total) {
            throw new RuntimeException('Inventory exceeds 16 MiB per file or 256 MiB in total.');
        }
    }

    private static function localPath(string $input, int $type): array
    {
        if ($input === '' || str_contains($input, '://') || str_contains($input, "\0")) {
            throw new RuntimeException('Supply an explicit local file or directory path.');
        }
        if ($input[0] !== '/') {
            $cwd = getcwd();
            if ($cwd === false) {
                throw new RuntimeException('Use an absolute local path.');
            }
            $input = $cwd . '/' . $input;
        }
        $components = array_values(array_filter(explode('/', $input), static fn ($part) => $part !== '' && $part !== '.'));
        if (in_array('..', $components, true)) {
            throw new RuntimeException('Use a local path without parent traversal.');
        }
        $path = '';
        foreach ($components as $i => $component) {
            $path .= '/' . $component;
            $stat = self::state($path);
            $expected = $i === count($components) - 1 ? $type : self::DIRECTORY;
            if ($stat === false || self::type($stat) !== $expected) {
                throw new RuntimeException('Input must be an existing local file or directory without symbolic links.');
            }
        }
        if ($path === '') {
            throw new RuntimeException('Select a dedicated local file or release tree.');
        }
        return [$path, $stat];
    }

    private static function readStable(string $path, array $expected, callable $read): mixed
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('An input file could not be opened.');
        }
        try {
            if (!self::sameState($expected, fstat($handle)) || !self::sameState($expected, self::state($path))) {
                throw new RuntimeException('An input file changed while opening it.');
            }
            $result = $read($handle);
            if (@fread($handle, 1) !== '' || !feof($handle)
                || !self::sameState($expected, fstat($handle)) || !self::sameState($expected, self::state($path))) {
                throw new RuntimeException('An input file changed while reading it.');
            }
            return $result;
        } finally {
            fclose($handle);
        }
    }

    private static function state(string $path): array|false
    {
        clearstatcache(true, $path);
        return @lstat($path);
    }

    private static function type(array $stat): int
    {
        return $stat['mode'] & 0170000;
    }

    private static function sameState(array $before, array|false $after): bool
    {
        foreach (['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'] as $field) {
            if (($after[$field] ?? null) !== $before[$field]) {
                return false;
            }
        }
        return true;
    }
}
