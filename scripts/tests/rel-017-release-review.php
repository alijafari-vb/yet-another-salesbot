<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\ReleaseInventory;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();
require __DIR__ . '/rel-014-backup-artifact.php';

function runReleaseReviewFixture(string $work, string $script, array $arguments, array $ini = []): array
{
    $stdout = "$work/review.stdout";
    $stderr = "$work/review.stderr";
    $start = hrtime(true);
    $process = proc_open([PHP_BINARY, ...$ini, __DIR__ . '/../' . $script, ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $work);
    checkArtifact(is_resource($process), 'Start the actual CLI subprocess');
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $close = proc_close($process);
            return [
                'code' => $status['exitcode'] >= 0 ? $status['exitcode'] : $close,
                'stdout' => file_get_contents($stdout),
                'stderr' => file_get_contents($stderr),
                'ms' => (hrtime(true) - $start) / 1e6,
            ];
        }
        usleep(1000);
    } while (hrtime(true) - $start < 12_000_000_000);
    proc_terminate($process, 9);
    proc_close($process);
    throw new LogicException('CLI exceeded the fixture deadline');
}

function writeReviewFixture(string $path, string $bytes): void
{
    checkArtifact(file_put_contents($path, $bytes) === strlen($bytes), 'Write an owned release-review fixture');
}

function expectReviewFixture(string $work, array $arguments, int $exit, string $status, array $ini = []): array
{
    $run = runReleaseReviewFixture($work, 'release-review.php', [...$arguments, '--json'], $ini);
    checkArtifact($run['code'] === $exit && $run['stderr'] === '', 'Unexpected CLI result for ' . $status);
    checkArtifact(!str_contains($run['stdout'], $work) && !str_contains($run['stdout'], 'synthetic review source'),
        'The report must omit local paths and source bytes');
    $report = json_decode($run['stdout'], true, 16, JSON_THROW_ON_ERROR);
    checkArtifact($report['report_version'] === 1 && $report['status'] === $status, 'Unexpected versioned report status');
    return $report;
}

function prepareReviewInventories(string $work, int $files): array
{
    checkArtifact(mkdir("$work/release/src", 0700, true), 'Create owned fixture source tree');
    for ($i = 0; $i < $files; $i++) {
        writeReviewFixture(sprintf('%s/release/src/File%04d.php', $work, $i), "<?php /* synthetic review source $i */");
    }
    $baseline = ReleaseInventory::build("$work/release", 'baseline-1');
    writeReviewFixture("$work/release/src/File0000.php", "<?php /* synthetic review source x */");
    $candidate = ReleaseInventory::build("$work/release", 'candidate-2');
    writeReviewFixture("$work/baseline.json", $baseline->toJson());
    writeReviewFixture("$work/candidate.json", $candidate->toJson());
    return [
        '--baseline', 'baseline.json', '--candidate', 'candidate.json',
        '--expect-baseline', hash('sha256', $baseline->toJson()), '--expect-candidate', hash('sha256', $candidate->toJson()),
    ];
}

function assertReviewManualGates(array $report): void
{
    $gates = array_column($report['gates'], 'status', 'id');
    foreach (['backup_release_linkage', 'runtime_and_schema', 'isolated_restore', 'rollback_and_approval'] as $gate) {
        checkArtifact($gates[$gate] === 'manual_review_required', 'Operational gate must remain manual: ' . $gate);
    }
}

$mode = $argv[1] ?? '';
if ($argc > 2 || !in_array($mode, ['', '--demo', '--benchmark'], true)) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-017-release-review.php [--demo|--benchmark]\n");
    exit(2);
}
$temp = realpath(sys_get_temp_dir());
checkArtifact($temp !== false, 'Resolve the temporary directory');
$work = $temp . '/rel-017 review-' . bin2hex(random_bytes(6));
checkArtifact(mkdir($work, 0700), 'Create private fixture directory');
try {
    $base = prepareReviewInventories($work, $mode === '--benchmark' ? 512 : 3);
    $sql = "$work/backup.sql";
    $payload = "$work/payload.bin";
    writeReviewFixture($sql, 'SELECT * FROM rel017_fixture_is_never_imported;');
    if ($mode === '--benchmark') {
        writeArtifactFixturePayload($payload, 256);
    } else {
        writeReviewFixture($payload, "\x00\xff\x0a");
    }
    $artifact = fixtureArtifact($work, 'artifact', $sql, $payload);
    writeReviewFixture("$work/artifact.json", $artifact->toJson());
    $backup = ['--archive', 'artifact.zip', '--manifest', 'artifact.json'];
    $fresh = runReleaseReviewFixture($work, 'verify-backup-artifact.php', [...$backup, '--json']);
    checkArtifact($fresh['code'] === 0 && $fresh['stderr'] === '', 'Generate real prior REL-015 evidence');
    writeReviewFixture("$work/evidence.json", $fresh['stdout']);
    $combined = [...$base, ...$backup, '--backup-evidence', 'evidence.json'];
    if ($mode === '--benchmark') {
        $times = $separate = [];
        for ($i = 0; $i < 7; $i++) {
            $run = runReleaseReviewFixture($work, 'release-review.php', [...$combined, '--json']);
            $report = json_decode($run['stdout'], true, 16, JSON_THROW_ON_ERROR);
            checkArtifact($run['code'] === 1 && $run['stderr'] === '' && $report['backup']['integrity'] === 'verified'
                && $report['backup']['archive']['sha256'] === $artifact->archive['sha256']
                && $report['source']['comparison']['counts']['changed'] === 1, 'Benchmark must verify the exact inputs');
            $times[] = $run['ms'];
        }
        $rss = getrusage(1)['ru_maxrss'] ?? null;
        for ($i = 0; $i < 7; $i++) {
            $comparison = runReleaseReviewFixture($work, 'release-compare.php',
                ['compare', '--baseline', 'baseline.json', '--candidate', 'candidate.json', '--json']);
            $verification = runReleaseReviewFixture($work, 'verify-backup-artifact.php', [...$backup, '--json']);
            checkArtifact($comparison['code'] === 1 && $comparison['stderr'] === ''
                && $verification['code'] === 0 && $verification['stdout'] === $fresh['stdout'],
                'Benchmark baseline must complete both original operations');
            $separate[] = $comparison['ms'] + $verification['ms'];
        }
        sort($times, SORT_NUMERIC);
        sort($separate, SORT_NUMERIC);
        printf("REL-017 PHP %s inventory_files=512 ZIP_bytes=%d separate_median_ms=%.2f review_median_ms=%.2f review_peak_child_RSS_KiB=%s (7 each)\n",
            PHP_VERSION, $artifact->archive['size'], $separate[3], $times[3],
            PHP_OS_FAMILY === 'Linux' && $rss !== null ? (string) $rss : 'unavailable');
        return;
    }

    $help = runReleaseReviewFixture($work, 'release-review.php', ['--help']);
    checkArtifact($help['code'] === 0 && str_contains($help['stdout'], 'must match the fresh result'), 'Help explains evidence binding');
    $missing = expectReviewFixture($work, $base, 1, 'needs_evidence');
    checkArtifact($missing['source']['comparison']['status'] === 'differences' && $missing['backup']['status'] === 'missing', 'Missing backup keeps the source comparison');
    $integrity = expectReviewFixture($work, $combined, 1, 'needs_evidence');
    checkArtifact($integrity['source']['comparison']['counts'] === ['added' => 0, 'removed' => 0, 'changed' => 1, 'unchanged' => 2]
        && $integrity['backup']['integrity'] === 'verified' && $integrity['backup']['authenticity'] === 'unchecked'
        && $integrity['backup']['archive']['sha256'] === $artifact->archive['sha256']
        && $integrity['backup']['saved_evidence'] === 'matched_fresh_verification', 'Unsigned evidence confirms integrity only');
    assertReviewManualGates($integrity);
    checkArtifact($integrity === expectReviewFixture($work, $combined, 1, 'needs_evidence'), 'Structured review is stable across runs');

    $identical = $base;
    $identical[3] = 'baseline.json';
    $identical[7] = $base[5];
    checkArtifact(expectReviewFixture($work, $identical, 1, 'needs_evidence')['source']['comparison']['status'] === 'identical',
        'Identical source input still requires backup evidence');
    foreach ([5 => 'baseline', 7 => 'candidate'] as $index => $role) {
        $wrong = $combined;
        $wrong[$index] = str_repeat('0', 64);
        $mismatched = expectReviewFixture($work, $wrong, 1, 'needs_evidence');
        checkArtifact($mismatched['source']['references'][$role]['status'] === 'mismatch'
            && $mismatched['source']['status'] === 'unverified' && $mismatched['source']['comparison'] === null,
            'An unmatched inventory reference cannot yield a bound source comparison');
    }

    $savedOnly = expectReviewFixture($work, [...$base, '--backup-evidence', 'evidence.json'], 1, 'needs_evidence');
    checkArtifact($savedOnly['backup']['integrity'] === 'unverified' && $savedOnly['backup']['archive'] === null, 'A saved verified claim alone provides no operational proof');
    $forged = str_replace(['"mode":"integrity"', '"authenticity":"unchecked"'],
        ['"mode":"signed"', '"authenticity":"verified_against_supplied_key"'], $fresh['stdout']);
    writeReviewFixture("$work/forged.json", $forged);
    $forgedReport = expectReviewFixture($work, [...$base, ...$backup, '--backup-evidence', 'forged.json'], 1, 'needs_evidence');
    checkArtifact($forgedReport['backup']['reason'] === 'saved_evidence_mismatch'
        && $forgedReport['backup']['archive'] === null && $forgedReport['backup']['authenticity'] === 'unchecked', 'Forged signature status cannot cross the verification boundary');

    writeReviewFixture("$work/other.sql", 'SELECT 17;');
    $other = fixtureArtifact($work, 'other', "$work/other.sql", $payload);
    writeReviewFixture("$work/other.json", $other->toJson());
    $different = ['--archive', 'other.zip', '--manifest', 'other.json'];
    $oldEvidence = expectReviewFixture($work, [...$base, ...$different, '--backup-evidence', 'evidence.json'], 1, 'needs_evidence');
    checkArtifact($oldEvidence['backup']['reason'] === 'saved_evidence_mismatch'
        && $oldEvidence['backup']['integrity'] === 'unverified', 'A different valid ZIP cannot use the saved evidence');
    $corrupt = file_get_contents("$work/artifact.zip");
    $corrupt[strlen($corrupt) - 1] = $corrupt[strlen($corrupt) - 1] ^ "\x01";
    writeReviewFixture("$work/corrupt.zip", $corrupt);
    foreach ([
        [['--archive', 'missing.zip', '--manifest', 'artifact.json'], 'backup_input_rejected'],
        [['--archive', 'artifact.zip', '--manifest', 'missing.json'], 'backup_input_rejected'],
        [['--archive', 'artifact.zip', '--manifest', 'other.json'], 'archive_mismatch'],
        [['--archive', 'corrupt.zip', '--manifest', 'artifact.json'], 'archive_mismatch'],
        [['--archive', 'artifact.zip'], 'backup_inputs_incomplete'],
        [[...$backup, '--backup-evidence', 'missing.json'], 'saved_evidence_unreadable'],
    ] as [$options, $reason]) {
        $failed = expectReviewFixture($work, [...$base, ...$options], 1, 'needs_evidence');
        checkArtifact($failed['backup']['reason'] === $reason && $failed['backup']['archive'] === null, 'Incorrect backup evidence failure: ' . $reason);
    }
    writeReviewFixture("$work/large-evidence.json", str_repeat('x', 16385));
    $bounded = expectReviewFixture($work, [...$base, ...$backup, '--backup-evidence', 'large-evidence.json'], 1, 'needs_evidence');
    checkArtifact($bounded['backup']['reason'] === 'saved_evidence_unreadable', 'Saved report size is bounded');
    $noVerifier = expectReviewFixture($work, $combined, 1, 'needs_evidence', ['-d', 'disable_functions=proc_open']);
    checkArtifact($noVerifier['backup']['reason'] === 'verifier_unavailable_or_incomplete', 'An unavailable verifier cannot confer evidence');
    if (function_exists('sodium_crypto_sign_keypair')) {
        $pair = sodium_crypto_sign_keypair();
        $signature = sodium_crypto_sign_detached($artifact->toJson(), sodium_crypto_sign_secretkey($pair));
        writeReviewFixture("$work/artifact.sig", $signature);
        writeReviewFixture("$work/artifact.pub", sodium_crypto_sign_publickey($pair));
        sodium_memzero($pair);
        $signature[0] = $signature[0] ^ "\x01";
        writeReviewFixture("$work/bad.sig", $signature);
        $signed = [...$backup, '--signature', 'artifact.sig', '--public-key', 'artifact.pub'];
        $signedOutput = runReleaseReviewFixture($work, 'verify-backup-artifact.php', [...$signed, '--json']);
        checkArtifact($signedOutput['code'] === 0 && $signedOutput['stderr'] === '', 'Generate genuine signed REL-015 evidence');
        writeReviewFixture("$work/signed.json", $signedOutput['stdout']);
        $verified = expectReviewFixture($work, [...$base, ...$signed, '--backup-evidence', 'signed.json'], 0, 'manual_review_required');
        checkArtifact($verified['backup']['authenticity'] === 'verified_against_supplied_key'
            && $verified['backup']['saved_evidence'] === 'matched_fresh_verification', 'Signature evidence comes from fresh verification');
        assertReviewManualGates($verified);
        $invalid = expectReviewFixture($work, [...$base, ...$backup, '--signature', 'bad.sig', '--public-key', 'artifact.pub'], 1, 'needs_evidence');
        checkArtifact($invalid['backup']['reason'] === 'invalid_signature' && $invalid['backup']['authenticity'] === 'unverified', 'Invalid signature cannot fall back to integrity-only success');
        $identicalSigned = expectReviewFixture($work, [...$identical, ...$signed], 0, 'manual_review_required');
        checkArtifact($identicalSigned['source']['comparison']['status'] === 'identical', 'Bound identical and signed inputs still require manual decisions');
        $wrongCandidate = $base;
        $wrongCandidate[7] = $base[5];
        $unboundSigned = expectReviewFixture($work, [...$wrongCandidate, ...$signed], 1, 'needs_evidence');
        checkArtifact($unboundSigned['source']['comparison'] === null && $unboundSigned['backup']['integrity'] === 'verified',
            'A verified signature cannot make an unmatched inventory eligible for manual review status');
    } else {
        echo "REL-017 signed success skipped because Sodium is unavailable.\n";
    }

    $badRef = $base;
    $badRef[5] = 'invalid-reference';
    $badFile = $base;
    $badFile[3] = 'missing.json';
    $large = $base;
    $large[3] = 'large-inventory.json';
    writeReviewFixture("$work/large-inventory.json", str_repeat('x', 2_097_153));
    foreach ([$badRef, $badFile, $large, [...$base, '--unknown'], [...$base, '--public-key', 'artifact.pub']] as $invalid) {
        expectReviewFixture($work, $invalid, 2, 'input_error');
    }
    $names = scandir($work);
    $before = [];
    foreach (['baseline.json', 'candidate.json', 'artifact.zip', 'artifact.json', 'evidence.json'] as $name) {
        checkArtifact(chmod("$work/$name", 0444), 'Review inputs are read-only');
        $before[$name] = fixtureArchiveDigest("$work/$name");
    }
    $text = runReleaseReviewFixture($work, 'release-review.php', $combined);
    checkArtifact($text['code'] === 1 && $text['stderr'] === '' && str_contains($text['stdout'], 'Authenticity: unchecked')
        && str_contains($text['stdout'], 'Review checklist') && !str_contains($text['stdout'], $work), 'Readable text shows both evidence and pending gates');
    checkArtifact(scandir($work) === $names, 'Review creates no files');
    foreach ($before as $name => $digest) {
        checkArtifact(fixtureArchiveDigest("$work/$name") === $digest && (fileperms("$work/$name") & 0777) === 0444, 'Review preserves input bytes and mode');
    }
    if ($mode === '--demo') {
        echo $text['stdout'];
    }
    echo "REL-017 real CLI release references, fresh and saved backup evidence, trust boundaries and limits passed.\n";
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $child) {
        checkArtifact(!$child->isLink() && $child->isDir() ? rmdir($child->getPathname()) : unlink($child->getPathname()),
            'Remove owned release-review fixture path');
    }
    checkArtifact(rmdir($work), 'Remove the private review fixture directory');
}
