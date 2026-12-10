<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();
require __DIR__ . '/rel-014-backup-artifact.php';

function runArtifactVerifier(string $work, array $args, array $phpOptions = []): array
{
    $stdout = "$work/verifier.stdout";
    $stderr = "$work/verifier.stderr";
    $started = hrtime(true);
    $command = array_merge([PHP_BINARY], $phpOptions, [__DIR__ . '/../verify-backup-artifact.php'], $args);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $work);
    checkArtifact(is_resource($process), 'Start the offline verifier subprocess');
    $deadline = microtime(true) + 10;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $closeCode = proc_close($process);
            return [
                'exit' => $status['exitcode'] >= 0 ? $status['exitcode'] : $closeCode,
                'stdout' => file_get_contents($stdout),
                'stderr' => file_get_contents($stderr),
                'milliseconds' => (hrtime(true) - $started) / 1e6,
            ];
        }
        usleep(1000);
    } while (microtime(true) < $deadline);
    proc_terminate($process, 9);
    proc_close($process);
    throw new LogicException('Offline verifier exceeded the fixture deadline');
}

function expectVerifier(string $work, array $args, int $exit, string $status, string $code, array $phpOptions = []): array
{
    $run = runArtifactVerifier($work, [...$args, '--json'], $phpOptions);
    checkArtifact($run['exit'] === $exit && $run['stderr'] === '', "$code must return exit $exit and one JSON report");
    checkArtifact(!str_contains($run['stdout'], $work), "$code report must omit local paths");
    $report = json_decode($run['stdout'], true, 16, JSON_THROW_ON_ERROR);
    checkArtifact($report['report_version'] === 1 && $report['status'] === $status && $report['code'] === $code,
        "Unexpected report for $code");
    return $report;
}

function writeVerifierFixture(string $name, string $bytes): void
{
    checkArtifact(file_put_contents($name, $bytes) === strlen($bytes), 'Write an owned fixture file');
}

function setVerifierFixtureLength(string $path, int $bytes): void
{
    $stream = fopen($path, 'xb');
    checkArtifact(is_resource($stream), 'Create sparse fixture');
    try {
        checkArtifact(ftruncate($stream, $bytes), 'Set the logical size of the sparse fixture');
    } finally {
        fclose($stream);
    }
}

function makeVerifierKeys(string $work, string $json): void
{
    $pair = sodium_crypto_sign_keypair();
    $signature = sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair));
    $public = sodium_crypto_sign_publickey($pair);
    sodium_memzero($pair);
    writeVerifierFixture("$work/artifact.sig", $signature);
    writeVerifierFixture("$work/artifact.pub", $public);
    $signature[0] = $signature[0] ^ "\x01";
    writeVerifierFixture("$work/corrupt.sig", $signature);
    $other = sodium_crypto_sign_keypair();
    writeVerifierFixture("$work/other.pub", sodium_crypto_sign_publickey($other));
    sodium_memzero($other);
}

$mode = $argv[1] ?? '';
if ($argc > 2 || !in_array($mode, ['', '--demo', '--benchmark'], true)) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-015-artifact-verifier.php [--demo|--benchmark]\n");
    exit(2);
}
$temp = realpath(sys_get_temp_dir());
checkArtifact($temp !== false, 'Resolve the temporary directory');
$work = $temp . '/rel-015 verifier-' . bin2hex(random_bytes(6));
checkArtifact(mkdir($work, 0700), 'Create the private verifier fixture directory');
try {
    $sql = "$work/backup.sql";
    $payload = "$work/data.bin";
    // Importing this statement would fail. The verifier only treats it as opaque bytes.
    writeVerifierFixture($sql, 'SELECT * FROM rel015_table_that_does_not_exist;');
    if ($mode === '--benchmark') {
        writeArtifactFixturePayload($payload, 512);
    } else {
        writeVerifierFixture($payload, "\x00\xff\x0a");
    }
    $artifact = fixtureArtifact($work, 'artifact', $sql, $payload);
    $manifestPath = "$work/artifact.json";
    $json = $artifact->toJson();
    writeVerifierFixture($manifestPath, $json);
    $base = ['--archive', 'artifact.zip', '--manifest', 'artifact.json'];
    if ($mode === '--benchmark') {
        $libraryTimes = $cliTimes = [];
        for ($i = 0; $i < 7; $i++) {
            $started = hrtime(true);
            BackupRuntime::verifyArtifact("$work/artifact.zip", $artifact);
            $libraryTimes[] = (hrtime(true) - $started) / 1e6;
            $run = runArtifactVerifier($work, [...$base, '--json']);
            $report = json_decode($run['stdout'], true, 16, JSON_THROW_ON_ERROR);
            checkArtifact($run['exit'] === 0 && $run['stderr'] === '' && $report['status'] === 'verified'
                && $report['archive']['sha256'] === $artifact->archive['sha256'], 'Benchmark must verify the exact archive');
            $cliTimes[] = $run['milliseconds'];
        }
        sort($libraryTimes, SORT_NUMERIC);
        sort($cliTimes, SORT_NUMERIC);
        $rss = getrusage(1)['ru_maxrss'] ?? null;
        printf("REL-015 PHP %s ZIP_bytes=%d library_median_ms=%.2f CLI_median_ms=%.2f peak_child_RSS_KiB=%s (7 subprocesses)\n",
            PHP_VERSION, $artifact->archive['size'], $libraryTimes[3], $cliTimes[3],
            $rss === null || PHP_OS_FAMILY !== 'Linux' ? 'unavailable' : (string) $rss);
        return;
    }

    $help = runArtifactVerifier($work, ['--help']);
    checkArtifact($help['exit'] === 0 && $help['stderr'] === '' && str_contains($help['stdout'], '4,096 manifest entries')
        && str_contains($help['stdout'], 'authenticity remains unchecked'), 'Help explains limits and trust');
    $text = runArtifactVerifier($work, $base);
    checkArtifact($text['exit'] === 0 && $text['stderr'] === '' && str_contains($text['stdout'], 'Authenticity: unchecked'), 'Text explains integrity-only verification');
    $valid = expectVerifier($work, $base, 0, 'verified', 'verified');
    checkArtifact($valid['mode'] === 'integrity' && $valid['integrity'] === 'verified' && $valid['authenticity'] === 'unchecked'
        && $valid['archive'] === ['bytes' => $artifact->archive['size'], 'sha256' => $artifact->archive['sha256'], 'entries' => 3],
        'Integrity report fixes the exact archive identity and leaves authenticity unchecked');

    writeVerifierFixture("$work/other.sql", 'SELECT 42;');
    $other = fixtureArtifact($work, 'other', "$work/other.sql", $payload);
    writeVerifierFixture("$work/other.json", $other->toJson());
    writeVerifierFixture("$work/noncanonical.json", $json . "\n");
    $corrupt = "$work/corrupt.zip";
    $bytes = file_get_contents("$work/artifact.zip");
    $bytes[strlen($bytes) - 1] = $bytes[strlen($bytes) - 1] ^ "\x01";
    writeVerifierFixture($corrupt, $bytes);
    setVerifierFixtureLength("$work/oversize.json", 1_048_577);
    setVerifierFixtureLength("$work/oversize.zip", 536_870_913);
    checkArtifact(symlink("$work/artifact.zip", "$work/alias.zip"), 'Create an owned symlink for rejection');

    $tooLarge = $artifact->entries;
    $tooLarge['backup.sql']['size'] = 1_073_741_824;
    writeVerifierFixture("$work/too-large.json", (new BackupArtifactManifest($artifact->archive, $tooLarge))->toJson());
    $tooMany = $artifact->entries;
    for ($i = 0; $i < 4094; $i++) {
        $tooMany["directory-$i/"] = null;
    }
    writeVerifierFixture("$work/too-many.json", (new BackupArtifactManifest($artifact->archive, $tooMany))->toJson());

    $cases = [
        [[], 2, 'input_error', 'invalid_options'],
        [[...$base, '--unknown'], 2, 'input_error', 'invalid_options'],
        [[...$base, '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_options'],
        [['--archive', '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_options'],
        [[...$base, '--public-key', 'artifact.pub'], 2, 'input_error', 'invalid_options'],
        [['--archive', 'artifact.zip', '--manifest', 'missing.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', 'missing.zip', '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', '.', '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', 'alias.zip', '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', 'https://example.invalid/artifact.zip', '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', 'artifact.zip', '--manifest', 'oversize.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', 'oversize.zip', '--manifest', 'artifact.json'], 2, 'input_error', 'invalid_file'],
        [['--archive', 'artifact.zip', '--manifest', 'noncanonical.json'], 1, 'verification_failed', 'invalid_manifest'],
        [['--archive', 'artifact.zip', '--manifest', 'other.json'], 1, 'verification_failed', 'archive_mismatch'],
        [['--archive', 'corrupt.zip', '--manifest', 'artifact.json'], 1, 'verification_failed', 'archive_mismatch'],
        [['--archive', 'artifact.zip', '--manifest', 'too-large.json'], 2, 'input_error', 'limits_exceeded'],
        [['--archive', 'artifact.zip', '--manifest', 'too-many.json'], 2, 'input_error', 'limits_exceeded'],
    ];
    foreach ($cases as [$args, $exit, $status, $code]) {
        $failure = expectVerifier($work, $args, $exit, $status, $code);
        checkArtifact($failure['archive'] === null && $failure['integrity'] === 'unverified', 'Failures must not claim verified data');
    }
    expectVerifier($work, $base, 3, 'dependency_missing', 'archive_dependency_missing', ['-d', 'disable_functions=hash_init']);
    $signed = [...$base, '--signature', 'artifact.sig', '--public-key', 'artifact.pub'];
    expectVerifier($work, $signed, 3, 'dependency_missing', 'signature_dependency_missing',
        ['-d', 'disable_functions=sodium_crypto_sign_verify_detached']);

    $signedText = null;
    if (function_exists('sodium_crypto_sign_keypair')) {
        makeVerifierKeys($work, $json);
        $report = expectVerifier($work, $signed, 0, 'verified', 'verified');
        checkArtifact($report['mode'] === 'signed' && $report['authenticity'] === 'verified_against_supplied_key', 'Signed report limits its claim to the supplied key');
        expectVerifier($work, [...$base, '--signature', 'corrupt.sig', '--public-key', 'artifact.pub'],
            1, 'verification_failed', 'invalid_signature');
        expectVerifier($work, [...$base, '--signature', 'artifact.sig', '--public-key', 'other.pub'],
            1, 'verification_failed', 'invalid_signature');
        expectVerifier($work, ['--archive', 'corrupt.zip', '--manifest', 'artifact.json', '--signature', 'artifact.sig', '--public-key', 'artifact.pub'],
            1, 'verification_failed', 'archive_mismatch');
        $signedText = runArtifactVerifier($work, $signed);
        checkArtifact($signedText['exit'] === 0 && $signedText['stderr'] === ''
            && str_contains($signedText['stdout'], 'Authenticity: verified against supplied key'), 'Text scopes the signature claim to the supplied key');
    } else {
        echo "REL-015 signed success skipped because Sodium is unavailable. Missing dependency checked.\n";
    }

    $failureText = runArtifactVerifier($work, ['--archive', 'corrupt.zip', '--manifest', 'artifact.json']);
    checkArtifact($failureText['exit'] === 1 && $failureText['stdout'] === ''
        && str_contains($failureText['stderr'], 'VERIFICATION FAILED [archive_mismatch]'), 'Human error goes to stderr');
    $namesBefore = scandir($work);
    $filesBefore = [];
    foreach (['artifact.zip', 'artifact.json'] as $name) {
        checkArtifact(chmod("$work/$name", 0444), 'Verifier inputs are read-only');
        $filesBefore[$name] = fixtureArchiveDigest("$work/$name");
    }
    expectVerifier($work, $base, 0, 'verified', 'verified');
    checkArtifact(scandir($work) === $namesBefore, 'Verifier creates no files');
    foreach ($filesBefore as $name => $digest) {
        checkArtifact(fixtureArchiveDigest("$work/$name") === $digest && (fileperms("$work/$name") & 0777) === 0444,
            'Verifier did not modify the input');
    }
    if ($mode === '--demo') {
        echo "\nIntegrity-only (exit 0)\n" . $text['stdout'];
        if ($signedText !== null) {
            echo "\nWith supplied public key (exit 0)\n" . $signedText['stdout'];
        }
        echo "\nCorrupted ZIP (exit 1, stderr)\n" . $failureText['stderr'];
    }
    echo "REL-015 real CLI verification, read-only inputs, report modes, limits and failure cases passed.\n";
} finally {
    foreach (new FilesystemIterator($work) as $file) {
        checkArtifact(unlink($file->getPathname()), 'Remove the owned verifier fixture file');
    }
    checkArtifact(rmdir($work), 'Remove the private verifier fixture directory');
}
