<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\ReleaseInventory;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function assertReleaseFixture(bool $condition, string $test): void
{
    if (!$condition) {
        throw new LogicException($test);
    }
}

function writeReleaseFixture(string $path, string $data): void
{
    $parent = dirname($path);
    assertReleaseFixture(is_dir($parent) || mkdir($parent, 0700, true), 'Create a synthetic fixture directory');
    assertReleaseFixture(file_put_contents($path, $data) === strlen($data), 'Write a synthetic release file');
}

function runReleaseCli(string $work, array $args, array $phpOptions = []): array
{
    $stdout = "$work/release.stdout";
    $stderr = "$work/release.stderr";
    $started = hrtime(true);
    $command = array_merge([PHP_BINARY], $phpOptions, [__DIR__ . '/../release-compare.php'], $args);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $work);
    assertReleaseFixture(is_resource($process), 'Start the offline release CLI subprocess');
    $deadline = microtime(true) + 10;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $closeCode = proc_close($process);
            return [
                'status' => $status['exitcode'] >= 0 ? $status['exitcode'] : $closeCode,
                'stdout' => file_get_contents($stdout),
                'stderr' => file_get_contents($stderr),
                'ms' => (hrtime(true) - $started) / 1e6,
            ];
        }
        usleep(1000);
    } while (microtime(true) < $deadline);
    proc_terminate($process, 9);
    proc_close($process);
    throw new LogicException('Release CLI exceeded the fixture deadline');
}

function inventoryFixture(string $work, string $root, string $version): array
{
    $run = runReleaseCli($work, ['inventory', '--root', $root, '--version', $version]);
    assertReleaseFixture($run['status'] === 0 && $run['stderr'] === '', 'Inventory subprocess must succeed: ' . $run['stderr']);
    $inventory = ReleaseInventory::fromJson($run['stdout']);
    assertReleaseFixture($inventory->release === $version, 'Inventory retains the exact release label');
    return [$inventory, $run['ms']];
}

function rejectReleaseFixture(string $work, array $args, string $message, array $phpOptions = []): void
{
    $run = runReleaseCli($work, $args, $phpOptions);
    assertReleaseFixture($run['status'] === 2, 'Invalid input must return 2: ' . $message);
    assertReleaseFixture(!str_contains($run['stdout'] . $run['stderr'], $work)
        && !str_contains($run['stdout'] . $run['stderr'], 'synthetic-credential-marker'), 'Errors must omit local paths and excluded material');
    if (in_array('--json', $args, true)) {
        $error = json_decode($run['stdout'], true, 6, JSON_THROW_ON_ERROR);
        assertReleaseFixture($run['stderr'] === '' && $error['status'] === 'input_error'
            && str_contains($error['message'], $message), 'Unexpected JSON error: ' . $message);
    } else {
        assertReleaseFixture($run['stdout'] === '' && str_contains($run['stderr'], $message), 'Unexpected text error: ' . $message);
    }
}

function sparseReleaseFixture(string $path, int $size): void
{
    $stream = fopen($path, 'xb');
    assertReleaseFixture(is_resource($stream), 'Create sparse fixture');
    try {
        assertReleaseFixture(ftruncate($stream, $size), 'Set the logical length of the sparse fixture');
    } finally {
        fclose($stream);
    }
}

function benchmarkReleaseFixture(string $work): void
{
    for ($i = 0; $i < 1024; $i++) {
        writeReleaseFixture(sprintf('%s/benchmark/src/Group%02d/File%04d.php', $work, intdiv($i, 64), $i), str_repeat(pack('N', $i), 4096));
    }
    [$baseline] = inventoryFixture($work, 'benchmark', 'fixture-1');
    writeReleaseFixture("$work/baseline.json", $baseline->toJson());
    writeReleaseFixture("$work/benchmark/src/Group00/File0000.php", str_repeat('x', 16_384));
    [$candidate] = inventoryFixture($work, 'benchmark', 'fixture-2');
    writeReleaseFixture("$work/candidate.json", $candidate->toJson());

    $build = $compare = [];
    for ($i = 0; $i < 7; $i++) {
        [$again, $build[]] = inventoryFixture($work, 'benchmark', 'fixture-2');
        assertReleaseFixture($again->toJson() === $candidate->toJson(), 'Benchmark must reproduce the tree inventory');
        $run = runReleaseCli($work, ['compare', '--baseline', 'baseline.json', '--candidate', 'candidate.json', '--json']);
        $report = json_decode($run['stdout'], true, 8, JSON_THROW_ON_ERROR);
        assertReleaseFixture($run['status'] === 1 && $run['stderr'] === '' && $report['counts']['changed'] === 1
            && $report['counts']['unchanged'] === 1023, 'Benchmark must detect the same-size change');
        $compare[] = $run['ms'];
    }
    sort($build, SORT_NUMERIC);
    sort($compare, SORT_NUMERIC);
    $rss = getrusage(1)['ru_maxrss'] ?? null;
    printf("REL-016 PHP %s files=%d bytes=%d inventory_median_ms=%.2f compare_median_ms=%.2f peak_child_RSS_KiB=%s (7 each)\n",
        PHP_VERSION, count($candidate->files), $candidate->totalBytes, $build[3], $compare[3],
        PHP_OS_FAMILY === 'Linux' && $rss !== null ? (string) $rss : 'unavailable');
}

$mode = $argv[1] ?? '';
if ($argc > 2 || !in_array($mode, ['', '--demo', '--benchmark'], true)) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-016-release-compare.php [--demo|--benchmark]\n");
    exit(2);
}
$temp = realpath(sys_get_temp_dir());
assertReleaseFixture($temp !== false, 'Resolve the temporary directory');
$work = $temp . '/rel-016 release-' . bin2hex(random_bytes(6));
assertReleaseFixture(mkdir($work, 0700), 'Create a private release fixture directory');

try {
    if ($mode === '--benchmark') {
        benchmarkReleaseFixture($work);
        return;
    }

    $common = [
        'app/assets/css/theme.css' => 'body{}',
        'src/Core/Empty.php' => '',
    ];
    $before = $common + [
        // The verifier treats all fixture payloads as bytes and cannot run them.
        'src/Core/Changed.php' => '<?php nonexistent_rel016_fixture_fn(1);',
        'src/Core/Removed.php' => '<?php /* retired */',
    ];
    $after = $common + [
        'src/Core/Changed.php' => '<?php nonexistent_rel016_fixture_fn(2);',
        'app/assets/v1.3.5/new.js' => 'void 0;',
    ];
    foreach (['current' => $before, 'candidate' => $after] as $tree => $files) {
        foreach (array_reverse($files) as $path => $data) {
            writeReleaseFixture("$work/$tree/$path", $data);
        }
        foreach (['config.php', 'src/.env.php', 'src/Core/Credentials.php', 'src/Core/config/settings.php',
            'src/generated/report.php', 'app/assets/uploads/upload.js', 'src/snapshot.sql', 'vendor/test.php'] as $path) {
            writeReleaseFixture("$work/$tree/$path", 'synthetic-credential-marker');
        }
    }
    writeReleaseFixture("$work/outside/src/Outside.php", 'synthetic-credential-marker');
    assertReleaseFixture(symlink("$work/outside", "$work/shortcut")
        && symlink("$work/outside/src", "$work/current/src/Nested")
        && symlink("$work/outside/src/Outside.php", "$work/current/src/Linked.php"),
        'Create controlled symlink fixtures');
    assertReleaseFixture(link("$work/outside/src/Outside.php", "$work/current/src/HardLinked.php"),
        'Create an owned hard link to an excluded file');
    writeReleaseFixture("$work/ignored/config.php", 'synthetic-credential-marker');
    writeReleaseFixture("$work/ignored/src/config/local.php", 'synthetic-credential-marker');
    writeReleaseFixture("$work/mixed/src/Safe.php", 'safe fixture bytes');
    assertReleaseFixture(symlink("$work/outside", "$work/mixed/app"), 'Create a linked intermediate allowlist component');
    sparseReleaseFixture("$work/current/src/generated/large.php", 16_777_217);
    assertReleaseFixture(chmod("$work/current/src/Core/Changed.php", 0444), 'Read-only source fixture');

    [$baseline] = inventoryFixture($work, './current/', 'v1.2.0');
    [$candidate] = inventoryFixture($work, "$work/candidate", 'v1.3.0+build.1');
    [$again] = inventoryFixture($work, 'current', 'v1.2.0');
    assertReleaseFixture($baseline->toJson() === $again->toJson(), 'Relative and absolute tree inputs yield canonical output');
    foreach ([[$baseline, $before], [$candidate, $after]] as [$inventory, $expected]) {
        ksort($expected, SORT_STRING);
        $expected = array_map(static fn ($data) => ['size' => strlen($data), 'sha256' => hash('sha256', $data)], $expected);
        assertReleaseFixture($inventory->files === $expected, 'Only the allowlisted files appear with exact SHA-256 and length');
        assertReleaseFixture(!str_contains($inventory->toJson(), $work) && !str_contains($inventory->toJson(), 'credential-marker'),
            'Inventory must omit file contents, excluded names and absolute paths');
    }
    [$mixed] = inventoryFixture($work, 'mixed', 'mixed');
    assertReleaseFixture(array_keys($mixed->files) === ['src/Safe.php'], 'An intermediate allowlist symlink is skipped');
    assertReleaseFixture(file_get_contents("$work/current/src/Core/Changed.php") === $before['src/Core/Changed.php']
        && (fileperms("$work/current/src/Core/Changed.php") & 0777) === 0444, 'Inventory must leave source files untouched');

    writeReleaseFixture("$work/baseline.json", $baseline->toJson());
    writeReleaseFixture("$work/candidate.json", $candidate->toJson());
    $compare = ['compare', '--baseline', 'baseline.json', '--candidate'];
    $args = [...$compare, 'candidate.json', '--json'];
    $run = runReleaseCli($work, $args);
    $report = json_decode($run['stdout'], true, 8, JSON_THROW_ON_ERROR);
    assertReleaseFixture($run['status'] === 1 && $run['stderr'] === '' && $report['status'] === 'differences'
        && $report['report_version'] === 1 && $report['release_label_changed']
        && $report['counts'] === ['added' => 1, 'removed' => 1, 'changed' => 1, 'unchanged' => 2], 'Comparison reports all four file groups');
    assertReleaseFixture($report['baseline']['inventory_sha256'] === hash('sha256', $baseline->toJson())
        && $report['candidate']['inventory_sha256'] === hash('sha256', $candidate->toJson()), 'Comparison exposes exact inventory identities');
    assertReleaseFixture($report['files']['changed'][0] === [
        'path' => 'src/Core/Changed.php',
        'before' => $baseline->files['src/Core/Changed.php'],
        'after' => $candidate->files['src/Core/Changed.php'],
    ], 'A same-length file edit retains both hashes and both sizes');
    assertReleaseFixture(count($report['review_checklist']) === 5 && str_contains($report['scope'], 'rollback remain separate'),
        'Report includes ordered review steps and recovery limits');
    assertReleaseFixture(runReleaseCli($work, $args)['stdout'] === $run['stdout'], 'Repeated compare JSON is byte-stable');

    $text = runReleaseCli($work, [...$compare, 'candidate.json']);
    assertReleaseFixture($text['status'] === 1 && $text['stderr'] === '' && str_contains($text['stdout'], 'Review checklist')
        && str_contains($text['stdout'], 'Unchanged (2)') && !str_contains($text['stdout'], $work), 'Text report is complete and avoids local paths');
    $same = runReleaseCli($work, [...$compare, 'baseline.json', '--json']);
    assertReleaseFixture($same['status'] === 0 && json_decode($same['stdout'], true, 8, JSON_THROW_ON_ERROR)['status'] === 'identical', 'Identical comparison exits 0');
    writeReleaseFixture("$work/version-only.json", str_replace('"v1.2.0"', '"v1.2.1"', $baseline->toJson()));
    $versionOnly = runReleaseCli($work, [...$compare, 'version-only.json', '--json']);
    $versionReport = json_decode($versionOnly['stdout'], true, 8, JSON_THROW_ON_ERROR);
    assertReleaseFixture($versionOnly['status'] === 1 && $versionReport['counts']['unchanged'] === 4
        && $versionReport['release_label_changed'], 'Version-only difference is visible without inventing file changes');
    writeReleaseFixture("$work/repeated-label.json", str_replace('"v1.3.0+build.1"', '"v1.2.0"', $candidate->toJson()));
    $sameLabel = runReleaseCli($work, [...$compare, 'repeated-label.json']);
    assertReleaseFixture($sameLabel['status'] === 1 && str_contains($sameLabel['stdout'], 'release labels match but the source files differ'),
        'Matched labels do not conceal changed files');

    $help = runReleaseCli($work, ['--help']);
    assertReleaseFixture($help['status'] === 0 && $help['stderr'] === '' && str_contains($help['stdout'], '4,096 files'), 'Help explains limits');
    foreach ([
        [['prune'], 'Choose inventory or compare'],
        [['inventory', '--root'], 'missing its value'],
        [['inventory', '--root', 'current', '--root', 'candidate', '--version', 'a'], 'Unknown or repeated'],
        [['inventory', '--root', 'current', '--version', '/absolute'], 'release label'],
        [['inventory', '--root', 'missing', '--version', 'a'], 'existing local'],
        [['inventory', '--root', 'https://example.invalid/release', '--version', 'a'], 'explicit local'],
        [['inventory', '--root', 'current/../candidate', '--version', 'a'], 'parent traversal'],
        [['inventory', '--root', 'shortcut/src', '--version', 'a'], 'without symbolic links'],
        [['inventory', '--root', 'ignored', '--version', 'a'], 'no allowlisted'],
        [[...$compare, 'missing.json', '--json'], 'existing local'],
        [[...$compare, 'current/config.php', '--json'], 'plain .json filename'],
    ] as [$bad, $message]) {
        rejectReleaseFixture($work, $bad, $message);
    }
    assertReleaseFixture(symlink("$work/baseline.json", "$work/alias.json"), 'Create a symlink manifest');
    rejectReleaseFixture($work, [...$compare, 'alias.json', '--json'], 'without symbolic links');

    $canonical = $baseline->toJson();
    $examples = [
        [$canonical . "\n", 'not canonical'],
        [str_replace('"schema_version":1', '"schema_version":1,"schema_version":1', $canonical), 'not canonical'],
        [str_replace('"schema_version":1', '"schema_version":2', $canonical), 'format, version'],
        [str_replace('src/Core/Changed.php', '../outside.php', $canonical), 'invalid or excluded'],
        [str_replace('src/Core/Changed.php', 'src/config/settings.php', $canonical), 'invalid or excluded'],
        [str_replace($baseline->files['src/Core/Changed.php']['sha256'], str_repeat('G', 64), $canonical), 'invalid or excluded'],
        ['{', 'JSON is invalid'],
    ];
    foreach ($examples as [$data, $message]) {
        writeReleaseFixture("$work/invalid.json", $data);
        rejectReleaseFixture($work, [...$compare, 'invalid.json', '--json'], $message);
    }
    sparseReleaseFixture("$work/large.json", 2_097_153);
    rejectReleaseFixture($work, [...$compare, 'large.json', '--json'], 'exceeds 2 MiB');
    $oversize = json_decode($canonical, true, 8, JSON_THROW_ON_ERROR);
    $oversize['files'] = [];
    for ($i = 0; $i < 17; $i++) {
        $oversize['files'][sprintf('src/F%02d.php', $i)] = ['size' => 16_777_216, 'sha256' => str_repeat('0', 64)];
    }
    writeReleaseFixture("$work/too-big.json", json_encode($oversize, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    rejectReleaseFixture($work, [...$compare, 'too-big.json', '--json'], '256 MiB in total');
    $many = $oversize;
    $many['files'] = [];
    for ($i = 0; $i < 4097; $i++) {
        $many['files'][sprintf('src/F%04d.php', $i)] = ['size' => 0, 'sha256' => hash('sha256', '')];
    }
    writeReleaseFixture("$work/too-many.json", json_encode($many, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    rejectReleaseFixture($work, [...$compare, 'too-many.json', '--json'], 'file count');
    sparseReleaseFixture("$work/candidate/src/TooLarge.php", 16_777_217);
    rejectReleaseFixture($work, ['inventory', '--root', 'candidate', '--version', 'a'], '16 MiB per file');

    writeReleaseFixture("$work/mutating/src/A.php", 'owned fixture');
    writeReleaseFixture("$work/mutate.php", <<<'PHP'
<?php
namespace Faoxima\Core\Release;
function hash_update_stream($hash, $stream, $length = -1): int
{
    $count = \hash_update_stream($hash, $stream, $length);
    \file_put_contents(\stream_get_meta_data($stream)['uri'], 'x', FILE_APPEND);
    return $count;
}
PHP);
    rejectReleaseFixture($work, ['inventory', '--root', 'mutating', '--version', 'a'], 'changed while reading',
        ['-d', "auto_prepend_file=$work/mutate.php"]);

    if ($mode === '--demo') {
        echo $text['stdout'];
    }
    echo "REL-016 real CLI inventory, comparison, safety, limits and canonical reports passed.\n";
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $child) {
        assertReleaseFixture(!$child->isLink() && $child->isDir() ? rmdir($child->getPathname()) : unlink($child->getPathname()),
            'Remove owned release fixture path');
    }
    assertReleaseFixture(rmdir($work), 'Remove the private release fixture directory');
}
