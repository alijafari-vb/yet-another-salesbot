<?php

declare(strict_types=1);

const REL036_SOURCE = __DIR__ . '/../..';
const REL036_CLI = REL036_SOURCE . '/scripts/check-release-config-hygiene.php';
const REL036_PUBLIC = [
    '.env.example', 'config.php', 'vpnbot/Default/config.php', 'docker/phpmyadmin/config.user.inc.php',
    'scripts/tests/fixtures/core-028-quote-schema.sql', 'scripts/tests/fixtures/core-034-journal-schema.sql',
    'scripts/tests/fixtures/rel-025-outbox-schema.sql', 'scripts/tests/fixtures/rel-026-inbox-schema.sql',
    'scripts/tests/fixtures/rel-029-event-flow-schema.sql',
];

function rel036Check(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
}

function rel036Directory(string $path): void
{
    if (!is_dir($path)) {
        rel036Check(mkdir($path, 0700, true), 'Create a synthetic fixture directory');
    }
}

function rel036Write(string $path, string $bytes): void
{
    rel036Directory(dirname($path));
    rel036Check(file_put_contents($path, $bytes) === strlen($bytes), 'Write an owned fixture file');
}

function rel036Public(string $root): void
{
    foreach (REL036_PUBLIC as $relative) {
        rel036Directory(dirname($root . '/' . $relative));
        rel036Check(copy(REL036_SOURCE . '/' . $relative, $root . '/' . $relative), 'Stage a known public test template');
    }
}

function rel036Command(array $arguments, array $ini = []): array
{
    $error = tmpfile();
    rel036Check(is_resource($error), 'Allocate CLI error capture');
    $process = proc_open([PHP_BINARY, ...$ini, REL036_CLI, ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $error], $pipes);
    rel036Check(is_resource($process), 'Start the offline CLI');
    try {
        $raw = stream_get_contents($pipes[1], 16_385);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($process);
        rewind($error);
        $stderr = stream_get_contents($error, 16_385);
        fclose($error);
    }
    rel036Check(is_string($raw) && strlen($raw) <= 16_384 && $stderr === '', 'Bounded stdout and empty stderr');
    foreach (['fixture-canary', 'private-candidate', 'private-parent'] as $private) {
        rel036Check(!str_contains($raw, $private), 'Caller path and fixture markers remain private');
    }
    return [$exit, $raw];
}

function rel036Report(array $arguments, string $status, array $ini = []): array
{
    [$exit, $raw] = rel036Command($arguments, $ini);
    $expectedExit = ['passed' => 0, 'violations_found' => 1, 'input_error' => 2, 'incomplete' => 3][$status];
    $report = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
    rel036Check($exit === $expectedExit && $report['status'] === $status,
        'Expected ' . $status . ', observed ' . $report['status'] . ' (' . $exit . ')');
    rel036Check(array_keys($report) === ['report_version', 'policy_version', 'status', 'counts', 'findings', 'issues']
        && $report['report_version'] === 1 && $report['policy_version'] === 1, 'Fixed versioned output envelope');
    rel036Check(array_keys($report['counts']) === ['entries_seen', 'regular_files', 'directories', 'public_files_verified',
        'violations', 'issues', 'violations_without_details'], 'Fixed report counters');
    foreach ($report['counts'] as $count) {
        rel036Check(is_int($count) && $count >= 0, 'Counts are nonnegative integers');
    }
    foreach ($report['findings'] as $finding) {
        rel036Check(array_keys($finding) === ['rule', 'path', 'count'] && strlen($finding['path']) <= 256, 'Fixed safe finding');
    }
    foreach ($report['issues'] as $issue) {
        rel036Check(array_keys($issue) === ['rule', 'count'], 'Incomplete findings do not disclose paths');
    }
    return $report;
}

function rel036Scan(string $root, string $status, array $ini = []): array
{
    return rel036Report(['--root', $root], $status, $ini);
}

function rel036Issue(array $report, string $code): void
{
    rel036Check(in_array($code, array_column($report['issues'], 'rule'), true), 'Expected fixed issue ' . $code);
}

function rel036Sparse(string $path, int $size): void
{
    $stream = fopen($path, 'wb');
    rel036Check(is_resource($stream), 'Create bounded sparse fixture');
    try {
        rel036Check(ftruncate($stream, $size), 'Set the logical size of a sparse fixture');
    } finally {
        fclose($stream);
    }
}

function rel036Policy(string $work): void
{
    $candidate = $work . '/private-candidate';
    rel036Public($candidate);
    rel036Write("$candidate/src/Cron/Backup/Code.php", '<?php // synthetic');
    rel036Write("$candidate/app/assets/help document.txt", 'synthetic public document');
    $good = rel036Scan($candidate, 'passed');
    rel036Check($good['counts']['public_files_verified'] === count(REL036_PUBLIC)
        && $good['counts']['regular_files'] === count(REL036_PUBLIC) + 2, 'Exact public template/schema exceptions and backup source path');
    $envPath = "$candidate/.env.example";
    $env = file_get_contents($envPath);
    $outside = "$work/replacement.bin";
    $keys = "$work/fixture-hooks.php";
    $replacement = str_replace('change_me_db_password', 'fixture-canary-value!', $env);
    rel036Check(strlen($replacement) === strlen($env) && $replacement !== $env, 'Same-length synthetic placeholder mutation');
    rel036Write($envPath, $replacement);
    $mismatch = rel036Scan($candidate, 'violations_found');
    rel036Check($mismatch['findings'] === [['rule' => 'public_template_mismatch', 'path' => '.env.example', 'count' => 1]],
        'Same-size mutation rejected without content or digest');
    rel036Write($envPath, str_replace("\n", "\r\n", $env));
    rel036Scan($candidate, 'violations_found');
    rel036Write($envPath, $env);
    $schema = "$candidate/scripts/tests/fixtures/core-028-quote-schema.sql";
    $sql = file_get_contents($schema);
    rel036Write($schema, $sql . "\n");
    $schemaReport = rel036Scan($candidate, 'violations_found');
    rel036Check($schemaReport['findings'][0]['rule'] === 'public_schema_mismatch', 'Changed public SQL fixture refused');
    rel036Write($schema, $sql);

    // Independent fault injection exercises native metadata checks and detects any out-of-policy content read.
    rel036Write($keys, <<<'HOOK'
<?php
namespace Faoxima\Core\Release;
function fopen(string $name, string $mode) {
    $fixture = dirname(__FILE__);
    $root = $fixture . '/private-candidate/';
    $target = $root . '.env.example';
    if ($name === $target && is_file($fixture . '/replacement.bin')) {
        rename($fixture . '/replacement.bin', $target);
    }
    $public = ['.env.example', 'config.php', 'vpnbot/Default/config.php', 'docker/phpmyadmin/config.user.inc.php',
        'scripts/tests/fixtures/core-028-quote-schema.sql', 'scripts/tests/fixtures/core-034-journal-schema.sql',
        'scripts/tests/fixtures/rel-025-outbox-schema.sql', 'scripts/tests/fixtures/rel-026-inbox-schema.sql',
        'scripts/tests/fixtures/rel-029-event-flow-schema.sql'];
    if (!str_starts_with($name, $root) || !in_array(substr($name, strlen($root)), $public, true)) {
        throw new \RuntimeException('Unexpected file content access');
    }
    return \fopen($name, $mode);
}
function hash_update_stream($hash, $source, $length = -1) {
    $count = \hash_update_stream($hash, $source, $length);
    $fixture = dirname(__FILE__);
    if (str_ends_with(stream_get_meta_data($source)['uri'], '/.env.example') && is_file($fixture . '/insert-during-check')) {
        $root = $fixture . '/private-candidate';
        $mtime = filemtime($root);
        file_put_contents($root . '/.env.local', 'fixture-canary');
        touch($root, $mtime + 10);
    }
    return $count;
}
HOOK);
    $inject = ['-d', "auto_prepend_file=$keys"];
    rel036Write($outside, $env);
    rel036Issue(rel036Scan($candidate, 'incomplete', $inject), 'path_changed');
    rel036Scan($candidate, 'passed', $inject);
    $marker = "$work/insert-during-check";
    rel036Write($marker, '');
    rel036Issue(rel036Scan($candidate, 'incomplete', $inject), 'path_changed');
    unlink($marker);
    rel036Scan($candidate, 'violations_found', $inject);
    unlink("$candidate/.env.local");
    rel036Scan($candidate, 'passed', $inject);
    rel036Issue(rel036Scan($candidate, 'incomplete', ['-d', 'disable_functions=hash_update_stream']), 'inspection_unavailable');

    foreach ([
        'src/Cron/Backup/.env', 'docker/.env.fixture-canary', 'private-parent/local.env', 'private-parent/fixture-canary.PEM',
        'private-parent/fixture-canary.JSON.zip', 'private-parent/fixture-canary.sqlite3-wal', 'private-parent/backup-42-deadbeef.zip',
        'private-parent/config.php', 'private-parent/.env.example', 'users.json', 'backups/fixture-canary.sql', '.git/config',
    ] as $relative) {
        rel036Write("$candidate/$relative", 'fixture-canary');
    }
    $blocked = rel036Scan($candidate, 'violations_found', $inject);
    rel036Check($blocked['counts']['public_files_verified'] === count(REL036_PUBLIC) && $blocked['counts']['violations'] === 12,
        'Known local configurations, keys, data, and archives are reported by name');
    $paths = array_column($blocked['findings'], 'path');
    foreach (['src/[redacted]/[redacted]/.env', 'docker/.env.[redacted]', '[redacted]/[redacted].pem',
        '[redacted]/[redacted].zip', '[redacted]/[redacted].sqlite3-wal', '[redacted]/backup-[redacted].zip',
        '[redacted]/config.php', 'users.json', 'backups', '.git'] as $path) {
        rel036Check(in_array($path, $paths, true), 'Expected bounded redacted finding');
    }
    rel036Check(file_get_contents("$candidate/private-parent/fixture-canary.PEM") === 'fixture-canary'
        && file_get_contents($envPath) === $env && file_get_contents($schema) === $sql, 'Checker leaves fixture bytes intact');

    $reportRoot = $work . '/report-limit';
    foreach (['app', 'assets', 'config', 'cron', 'cronbot', 'data', 'docker', 'fixtures', 'installer',
        'panel', 'php', 'phpmyadmin', 'scripts', 'src', 'storage', 'tests'] as $part) {
        rel036Write("$reportRoot/$part/.env", 'fixture-canary');
        rel036Write("$reportRoot/$part/.env.local", 'fixture-canary');
    }
    $summary = rel036Scan($reportRoot, 'violations_found');
    rel036Check(count($summary['findings']) === 24 && $summary['counts']['violations'] === 32
        && $summary['counts']['violations_without_details'] === 8 && rel036Scan($reportRoot, 'violations_found') === $summary,
        'Deterministic capped findings and complete counts');
}

function rel036Boundaries(string $work): void
{
    $paths = $work . '/paths';
    rel036Directory($paths);
    rel036Issue(rel036Scan($paths, 'incomplete'), 'empty_candidate');
    rel036Issue(rel036Scan("$paths/missing", 'incomplete'), 'root_unavailable');
    rel036Write("$paths/visible", '');
    $outside = "$work/nonpublic-fixture";
    rel036Write("$outside/fixture-canary", 'fixture-canary');
    rel036Directory("$outside/nested");
    rel036Check(symlink($outside, "$work/root-link") && symlink($outside, "$paths/fixture-canary-dir")
        && symlink("$outside/fixture-canary", "$paths/fixture-canary-file")
        && link("$outside/fixture-canary", "$paths/fixture-canary-hardlink"), 'Prepare directory link, file link and hard link fixtures');
    rel036Issue(rel036Scan("$work/root-link", 'incomplete'), 'root_unavailable');
    rel036Issue(rel036Scan("$work/root-link/nested", 'incomplete'), 'root_unavailable');
    rel036Issue(rel036Scan($paths, 'incomplete'), 'unsupported_entry');
    foreach (['fixture-canary-dir', 'fixture-canary-file', 'fixture-canary-hardlink'] as $leaf) {
        unlink($paths . '/' . $leaf);
    }
    $socket = stream_socket_server('unix://' . "$paths/fixture-canary-socket");
    rel036Check(is_resource($socket), 'Create a local Unix socket fixture');
    try {
        rel036Issue(rel036Scan($paths, 'incomplete'), 'unsupported_entry');
    } finally {
        fclose($socket);
        unlink("$paths/fixture-canary-socket");
    }
    rel036Write("$paths/.env", 'fixture-canary');
    rel036Write("$paths/fixture-canary-unreadable", 'fixture-canary');
    chmod("$paths/fixture-canary-unreadable", 0000);
    $unreadable = rel036Scan($paths, 'incomplete');
    rel036Issue($unreadable, 'entry_unreadable');
    rel036Check($unreadable['counts']['violations'] === 1, 'An incomplete scan can also show earlier known violations');
    chmod("$paths/fixture-canary-unreadable", 0400);
    unlink("$paths/.env");
    rel036Scan($paths, 'passed');

    rel036Write("$paths/Invalid\nfixture-canary", 'fixture-canary');
    rel036Issue(rel036Scan($paths, 'incomplete'), 'ambiguous_name');
    unlink("$paths/Invalid\nfixture-canary");
    rel036Write("$paths/Fixture.txt", '');
    rel036Write("$paths/fixture.txt", '');
    rel036Issue(rel036Scan($paths, 'incomplete'), 'ambiguous_name');
    unlink("$paths/fixture.txt");
    rel036Directory("$paths/.env.example");
    rel036Issue(rel036Scan($paths, 'incomplete'), 'template_type_mismatch');
    rmdir("$paths/.env.example");

    $nested = $paths . str_repeat('/d', 15);
    rel036Write("$nested/at-depth-limit", '');
    $long = $paths . '/' . str_repeat('a', 120) . '/' . str_repeat('b', 120);
    rel036Write($long . '/' . str_repeat('c', 14), '');
    rel036Scan($paths, 'passed');
    rel036Write($long . '/' . str_repeat('f', 15), '');
    rel036Issue(rel036Scan($paths, 'incomplete'), 'path_limit');
    unlink($long . '/' . str_repeat('f', 15));
    rel036Write("$nested/after/too-deep", '');
    rel036Issue(rel036Scan($paths, 'incomplete'), 'path_limit');

    $limits = $work . '/limits';
    rel036Directory($limits);
    for ($index = 0; $index < 16; ++$index) {
        rel036Sparse("$limits/$index", 16_777_216);
    }
    rel036Scan($limits, 'passed');
    rel036Sparse("$limits/0", 16_777_217);
    rel036Issue(rel036Scan($limits, 'incomplete'), 'size_limit');
    rel036Sparse("$limits/0", 16_777_216);
    rel036Write("$limits/extra", 'x');
    rel036Issue(rel036Scan($limits, 'incomplete'), 'size_limit');

    $many = $work . '/many';
    rel036Directory($many);
    for ($index = 0; $index < 4_096; ++$index) {
        touch(sprintf('%s/f%04d', $many, $index));
    }
    rel036Check(rel036Scan($many, 'passed')['counts']['regular_files'] === 4_096, 'Exact file count boundary');
    touch("$many/f4096");
    rel036Issue(rel036Scan($many, 'incomplete'), 'file_limit');
    unlink("$many/f4096");
    for ($index = 0; $index < 4_096; ++$index) {
        mkdir(sprintf('%s/d%04d', $many, $index), 0700);
    }
    rel036Check(rel036Scan($many, 'passed')['counts']['entries_seen'] === 8_192, 'Exact entry count boundary');
    mkdir("$many/d4096", 0700);
    rel036Issue(rel036Scan($many, 'incomplete'), 'entry_limit');
}

function rel036Benchmark(string $work): void
{
    $candidate = "$work/benchmark";
    rel036Public($candidate);
    $payload = str_repeat('synthetic file. ', 256);
    foreach (['src', 'app/assets', 'vendor', 'docker'] as $branch) {
        for ($group = 0; $group < 8; ++$group) {
            for ($file = 0; $file < 64; ++$file) {
                rel036Write("$candidate/$branch/group$group/file$file.txt", $payload);
            }
        }
    }
    $samples = [];
    for ($run = 0; $run < 12; ++$run) {
        $start = hrtime(true);
        $report = rel036Scan($candidate, 'passed');
        rel036Check($report['counts']['regular_files'] === 2_057 && $report['counts']['public_files_verified'] === 9,
            'Benchmark is a complete policy pass');
        if ($run > 0) {
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
    }
    sort($samples, SORT_NUMERIC);
    printf("2,057 files, ~8 MiB logical size, 11 samples: end-to-end CLI median/p95 %.2f/%.2f ms.\n", $samples[5], $samples[10]);
}

if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($argv[1] ?? '', ['', '--benchmark'], true)) {
    exit(2);
}
$work = realpath(sys_get_temp_dir()) . '/rel-036-' . bin2hex(random_bytes(6));
rel036Directory($work);
$start = hrtime(true);
try {
    [$exit, $help] = rel036Command(['--help']);
    rel036Check($exit === 0 && str_contains($help, '--root DIRECTORY'), 'Public CLI help');
    foreach ([[], ['--root'], ['--root', '/'], ['--root', $work . '/..'], ['--root', 'file://' . $work],
        ['--root', "fixture-canary\nbad"], ['--root', str_repeat('a', 1025)], ['--root', $work, '--root', $work]] as $args) {
        rel036Report($args, 'input_error');
    }
    rel036Policy($work);
    rel036Boundaries($work);
    printf("REL-036 PHP %s: policy, redaction, limits, replacement detection and retry passed (%.3f s).\n",
        PHP_VERSION, (hrtime(true) - $start) / 1e9);
    if (($argv[1] ?? '') === '--benchmark') {
        rel036Benchmark($work);
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($work);
}
