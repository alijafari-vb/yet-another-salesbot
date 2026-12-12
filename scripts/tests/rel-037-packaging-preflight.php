<?php

declare(strict_types=1);

const REL037_PRE = 'release-packaging-preflight.php';
const REL037_HYGIENE = 'check-release-config-hygiene.php';
const REL037_FIXTURE = 'scripts/tests/fixtures/plat-027-bot-registry-schema.sql';

function rel037Check(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
}

function rel037Write(string $path, string $bytes = ''): void
{
    $parent = dirname($path);
    rel037Check(is_dir($parent) || mkdir($parent, 0700, true), 'Create synthetic staging directory');
    rel037Check(file_put_contents($path, $bytes) === strlen($bytes), 'Create owned fixture file');
}

function rel037Command(string $command, array $arguments, array $ini = []): array
{
    $stderr = tmpfile();
    rel037Check(is_resource($stderr), 'Allocate CLI error capture');
    $process = proc_open([PHP_BINARY, ...$ini, dirname(__DIR__) . '/' . $command, ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderr], $pipes);
    rel037Check(is_resource($process), 'Start actual CLI');
    try {
        $raw = stream_get_contents($pipes[1], 12_289);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($process);
        rewind($stderr);
        $error = stream_get_contents($stderr, 12_289);
        fclose($stderr);
    }
    rel037Check(is_string($raw) && strlen($raw) <= 12_288 && $error === '', 'Bounded stdout and empty stderr');
    foreach (['rel-037-private-', 'fixture-private-marker', 'fixture-private-location'] as $private) {
        rel037Check(!str_contains($raw, $private), 'Reports withhold absolute paths and synthetic private markers');
    }
    return [$exit, $raw];
}

function rel037Parity(array $arguments, int $exitExpected, string $status, array $codes, array $ini = []): array
{
    [$directExit, $rawDirect] = rel037Command(REL037_HYGIENE, $arguments, $ini);
    [$preflightExit, $rawPreflight] = rel037Command(REL037_PRE, $arguments, $ini);
    $report = json_decode($rawPreflight, true, 12, JSON_THROW_ON_ERROR);
    $direct = json_decode($rawDirect, true, 12, JSON_THROW_ON_ERROR);
    rel037Check($directExit === $exitExpected && $preflightExit === $exitExpected && $direct['status'] === $status
        && $report['status'] === $status, 'Same exit and status for ' . $status);
    rel037Check(array_keys($report) === ['report_version', 'status', 'hygiene', 'guidance'] && $report['report_version'] === 1,
        'Fixed packaging evidence envelope');
    rel037Check($report['hygiene'] === $direct
        && json_encode($report['hygiene'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n" === $rawDirect,
        'Embed the complete ordered hygiene result with identical encoding');
    rel037Check(array_column($report['guidance'], 'code') === $codes && count($codes) <= 10,
        'Expected fixed, bounded guidance and order');
    foreach ($report['guidance'] as $item) {
        rel037Check(is_string($item['message']) && strlen($item['message']) <= 256, 'Bound each instruction');
    }
    return $report;
}

function rel037Prepare(string $stage): void
{
    rel037Write("$stage/src/App.php", '<?php // synthetic');
    rel037Write("$stage/app/assets/main.js", '// synthetic');
    $base = dirname(__DIR__, 2);
    foreach (['.env.example', 'scripts/tests/fixtures/rel-025-outbox-schema.sql'] as $public) {
        $parent = dirname("$stage/$public");
        rel037Check(is_dir($parent) || mkdir($parent, 0700, true), 'Create public fixture directory');
        rel037Check(copy("$base/$public", "$stage/$public"), 'Stage exact approved public bytes');
    }
}

function rel037Cases(string $work): void
{
    [$help, $usage] = rel037Command(REL037_PRE, ['--help']);
    rel037Check($help === 0 && str_contains($usage, '--root DIRECTORY'), 'CLI help');
    foreach ([[], ['--root'], ['--root', 'file://' . $work], ['--root', $work . '/..'],
        ['--root', $work, '--exclude', 'users.json']] as $arguments) {
        rel037Parity($arguments, 2, 'input_error', ['select_candidate']);
    }

    $stage = $work . '/stage';
    rel037Prepare($stage);
    $arguments = ['--root', $stage];
    $passed = rel037Parity($arguments, 0, 'passed', ['review_package_policy']);
    rel037Check($passed['hygiene']['counts']['public_files_verified'] === 2, 'Pinned public template and schema still pass');
    rel037Parity(['--root', $work . '/missing'], 3, 'incomplete', ['retry_complete_check']);
    rel037Check(symlink($stage, "$work/stage-link"), 'Create an owned candidate-root symlink');
    $linked = rel037Parity(['--root', "$work/stage-link"], 3, 'incomplete', ['retry_complete_check']);
    rel037Check($linked['hygiene']['issues'][0]['rule'] === 'root_unavailable', 'Inherited symlink-root refusal');
    mkdir($work . '/empty', 0700);
    $empty = rel037Parity(['--root', $work . '/empty'], 3, 'incomplete', ['retry_complete_check']);
    rel037Check($empty['hygiene']['issues'][0]['rule'] === 'empty_candidate', 'Empty tree remains incomplete');
    $unavailable = rel037Parity($arguments, 3, 'incomplete', ['retry_complete_check'], ['-d', 'disable_functions=hash_update_stream']);
    rel037Check($unavailable['hygiene']['issues'][0]['rule'] === 'inspection_unavailable', 'Missing hash capability fails closed');

    // The test permits content reads only for two exact public paths, for either CLI.
    $hook = "$work/config-read-guard.php";
    rel037Write($hook, <<<'HOOK'
<?php
namespace Faoxima\Core\Release;
function fopen(string $name, string $mode) {
    $root = __DIR__ . '/stage/';
    if (!in_array($name, [$root . '.env.example', $root . 'scripts/tests/fixtures/rel-025-outbox-schema.sql'], true)) {
        throw new \RuntimeException('Unexpected file content access');
    }
    return \fopen($name, $mode);
}
HOOK);
    $readerGuard = ['-d', 'auto_prepend_file=' . $hook];
    // Use a stand-in at the admitted development fixture's exact path; no prohibited bytes are staged.
    rel037Write("$stage/" . REL037_FIXTURE, 'fixture-private-marker');
    $codes = ['review_packaging_inputs', 'review_development_sql', 'review_data_artifacts'];
    $fixture = rel037Parity($arguments, 1, 'violations_found', $codes, $readerGuard);
    rel037Check($fixture['hygiene']['findings'] === [
        ['rule' => 'data_artifact', 'path' => 'scripts/tests/fixtures/[redacted].sql', 'count' => 1],
    ] && $fixture['guidance'][1]['reference'] === REL037_FIXTURE
        && str_contains($fixture['guidance'][1]['message'], 'If present'), 'SQL group uses a conditional public reference');

    $other = "$stage/scripts/tests/fixtures/fixture-private-location.sql";
    rel037Check(rename("$stage/" . REL037_FIXTURE, $other), 'Change the synthetic test name within its own staging tree');
    rel037Check(rel037Parity($arguments, 1, 'violations_found', $codes, $readerGuard) === $fixture,
        'Redacted SQL group does not identify a particular file');
    rel037Check(rename($other, "$stage/" . REL037_FIXTURE), 'Restore the named stand-in for the mixed case');
    rel037Write("$stage/users.json", 'fixture-private-marker');
    rel037Write("$stage/.env", 'fixture-private-marker');
    rel037Write("$stage/private.pem", 'fixture-private-marker');
    rel037Write("$stage/staged.tar.gz", 'fixture-private-marker');
    rel037Write("$stage/.git/config", 'fixture-private-marker');

    $codes = ['review_packaging_inputs', 'review_development_sql', 'review_users_file', 'review_runtime_configuration',
        'review_key_custody', 'review_data_artifacts', 'review_nested_archives', 'review_source_export'];
    $blocked = rel037Parity($arguments, 1, 'violations_found', $codes, $readerGuard);
    rel037Check($blocked['hygiene']['counts']['violations'] === 6 && count($blocked['hygiene']['findings']) === 6,
        'All name findings retained alongside operator guidance');
    rel037Check(filesize("$stage/users.json") === strlen('fixture-private-marker')
        && filesize("$stage/" . REL037_FIXTURE) === strlen('fixture-private-marker'), 'Original staged stand-ins remain present');

    $link = "$stage/fixture-private-location";
    rel037Check(symlink($work . '/empty', $link), 'Create owned symbolic link fixture');
    $codes[0] = 'retry_complete_check';
    $mixed = rel037Parity($arguments, 3, 'incomplete', $codes, $readerGuard);
    rel037Check($mixed['hygiene']['findings'] === $blocked['hygiene']['findings']
        && $mixed['hygiene']['issues'][0]['rule'] === 'unsupported_entry', 'An incomplete scan preserves observed violations');
    unlink($link);
    $codes[0] = 'review_packaging_inputs';
    rel037Check(rel037Parity($arguments, 1, 'violations_found', $codes, $readerGuard) === $blocked,
        'Retry after repairing the synthetic directory returns the original violation evidence');

    // Use another fresh candidate for a clean retry. The checker performs no packaging operations.
    $new = "$work/retry";
    rel037Prepare($new);
    rel037Check(rel037Parity(['--root', $new], 0, 'passed', ['review_package_policy']) === $passed, 'Clean staged candidate after remediation');
    rel037Write("$new/docker/config.local.php", 'fixture-private-marker');
    rel037Write("$new/scripts/tests/fixtures/rel-025-outbox-schema.sql", 'fixture-private-marker');
    rel037Parity(['--root', $new], 1, 'violations_found', [
        'review_packaging_inputs', 'review_runtime_configuration', 'review_public_files',
    ]);
}

function rel037Bounds(string $work): void
{
    $stage = "$work/many";
    foreach (['app', 'assets', 'config', 'cron', 'cronbot', 'data', 'docker', 'fixtures'] as $parent) {
        foreach (['sql', 'sqlite', 'db', 'bak'] as $suffix) {
            rel037Write("$stage/$parent/data.$suffix");
        }
    }
    rel037Write("$stage/" . REL037_FIXTURE);
    $report = rel037Parity(['--root', $stage], 1, 'violations_found', [
        'review_packaging_inputs', 'review_data_artifacts', 'review_unlisted_violations',
    ]);
    rel037Check(count($report['hygiene']['findings']) === 24 && $report['hygiene']['counts']['violations'] === 33
        && $report['hygiene']['counts']['violations_without_details'] === 9, 'Preserve capped findings without guessing omitted paths');

    $oversize = "$work/oversize";
    rel037Write("$oversize/fixture");
    $stream = fopen("$oversize/fixture", 'r+b');
    rel037Check(is_resource($stream), 'Create a sparse logical-size fixture');
    try {
        rel037Check(ftruncate($stream, 16_777_217), 'Cross the inherited per-file bound by one byte');
    } finally {
        fclose($stream);
    }
    $report = rel037Parity(['--root', $oversize], 3, 'incomplete', ['retry_complete_check']);
    rel037Check($report['hygiene']['issues'][0]['rule'] === 'size_limit', 'Respect inherited size limit');
}

function rel037Benchmark(string $work): void
{
    $stage = "$work/benchmark";
    rel037Prepare($stage);
    $payload = str_repeat('synthetic file. ', 256);
    foreach (['src', 'app/assets', 'vendor', 'docker'] as $branch) {
        for ($group = 0; $group < 8; ++$group) {
            for ($file = 0; $file < 64; ++$file) {
                rel037Write("$stage/$branch/group$group/file$file.txt", $payload);
            }
        }
    }

    $times = [[], []];
    $commands = [REL037_HYGIENE, REL037_PRE];
    for ($run = 0; $run < 12; ++$run) {
        $reports = [];
        for ($offset = 0; $offset < 2; ++$offset) {
            $index = ($run + $offset) % 2;
            $started = hrtime(true);
            [$exit, $raw] = rel037Command($commands[$index], ['--root', $stage]);
            $elapsed = (hrtime(true) - $started) / 1e6;
            rel037Check($exit === 0, 'Benchmark CLI succeeds');
            $reports[$index] = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
            if ($run > 0) {
                $times[$index][] = $elapsed;
            }
        }
        rel037Check($reports[0] === $reports[1]['hygiene'] && $reports[0]['counts']['regular_files'] === 2_052,
            'Each benchmark pair has a complete identical hygiene report');
    }
    sort($times[0], SORT_NUMERIC);
    sort($times[1], SORT_NUMERIC);
    printf("2,052 files, ~8 MiB, 11 paired samples; hygiene median/p95 %.2f/%.2f ms, preflight %.2f/%.2f ms.\n",
        $times[0][5], $times[0][10], $times[1][5], $times[1][10]);
}

if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($argv[1] ?? '', ['', '--benchmark'], true)) {
    exit(2);
}
$work = realpath(sys_get_temp_dir()) . '/rel-037-private-' . bin2hex(random_bytes(6));
rel037Check(mkdir($work, 0700), 'Create disposable test files');
$started = hrtime(true);
try {
    rel037Cases($work);
    rel037Bounds($work);
    printf("REL-037 PHP %s: exact hygiene parity, advice, bounds and retry passed (%.3f s).\n",
        PHP_VERSION, (hrtime(true) - $started) / 1e9);
    if (($argv[1] ?? '') === '--benchmark') {
        rel037Benchmark($work);
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($work);
}
