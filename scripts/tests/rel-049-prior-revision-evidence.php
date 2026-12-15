<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

const REL049_PRIOR_TREE = '3a2742841827e5000479d40f18598f3ed30bf02e';
// SHA-256 of git ls-tree -rz for the runtime paths in the admitted BATCH-042 revision.
const REL049_PRIOR_MANIFEST = '852ba72f7e615ca73120c11304853dffb5d847ca082c9059a6bf8ea2cb0fc8c4';
const REL049_PRIOR_FILES = 1967;
const REL049_PRIOR_PATHS = ['src', 'lib', 'vendor', 'config.php', 'function.php', 'panels.php', 'botapi.php', 'jdf.php', 'text.json', 'version'];
const REL049_MANIFEST_LIMIT = 262144;
const REL049_ARCHIVE_LIMIT = 16777216;

function rel049Git(string $root, string $work, array $env, array $args, int $limit = 131072): array
{
    return rehearsalProcess(['/usr/bin/git', '-C', $root, '-c', 'core.attributesFile=/dev/null', ...$args], $work,
        ['GIT_NO_REPLACE_OBJECTS' => '1', 'GIT_NO_LAZY_FETCH' => '1', 'GIT_GRAFT_FILE' => '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0'] + $env, 15, $limit);
}

function rel049PriorSelection(string $root, string $work, array $env, ?string $requested): ?string
{
    if ($requested === null) {
        return 'rollback_prior_revision_not_selected';
    }
    rehearsalRequire($requested === V1_PRIOR_REVISION, 'rollback_prior_revision_not_admitted');
    $checkout = rel049Git($root, $work, $env, ['rev-parse', '--is-shallow-repository']);
    $shallow = trim($checkout['stdout']);
    rehearsalRequire($checkout['exit'] === 0 && in_array($shallow, ['true', 'false'], true), 'rollback_prior_checkout_unknown');
    if ($shallow === 'true') {
        return 'rollback_prior_checkout_shallow';
    }
    $commit = rel049Git($root, $work, $env, ['cat-file', '-e', "$requested^{commit}"]);
    if (in_array($commit['exit'], [1, 128], true)) {
        return 'rollback_prior_revision_missing';
    }
    rehearsalRequire($commit['exit'] === 0, 'rollback_prior_revision_lookup_failed');
    $ancestor = rel049Git($root, $work, $env, ['merge-base', '--is-ancestor', $requested, 'HEAD']);
    rehearsalRequire($ancestor['exit'] === 0, 'rollback_prior_revision_not_ancestor');
    return null;
}

function rel049ArchiveIdentity(string $archive): array
{
    clearstatcache(true, $archive);
    $bytes = is_file($archive) && !is_link($archive) ? filesize($archive) : false;
    rehearsalRequire(is_int($bytes) && $bytes > 0 && $bytes <= REL049_ARCHIVE_LIMIT, 'rollback_prior_archive_size');
    $digest = hash_file('sha256', $archive);
    rehearsalRequire(is_string($digest), 'rollback_prior_archive_digest');
    return ['archive_sha256' => $digest, 'archive_bytes' => $bytes];
}

function rel049ExtractPrior(string $work, array $env, array $expected): void
{
    $archive = "$work/prior.tar.gz";
    rehearsalRequire(rel049ArchiveIdentity($archive) === $expected, 'rollback_prior_archive_changed');
    // git archive of a commit stores that commit in the first global PAX header.
    $gzip = @gzopen($archive, 'rb');
    rehearsalRequire(is_resource($gzip), 'rollback_prior_archive_header');
    try {
        $header = @gzread($gzip, 1024);
    } finally {
        gzclose($gzip);
    }
    $comment = 'comment=' . V1_PRIOR_REVISION . "\n";
    $record = (strlen($comment) + 3) . ' ' . $comment;
    rehearsalRequire(is_string($header) && strlen($header) === 1024 && $header[156] === 'g'
        && str_starts_with(substr($header, 512), $record), 'rollback_prior_archive_commit');
    rehearsalRequire(mkdir("$work/prior", 0700), 'rollback_prior_stage_unavailable');
    $result = rehearsalProcess(['/usr/bin/tar', '-xzf', $archive, '-C', "$work/prior",
        '--no-same-owner', '--no-same-permissions'], $work, $env, 20);
    rehearsalRequire($result['exit'] === 0, 'rollback_prior_archive_extract');
}

function rel049VerifyPriorDirectory(string $work): void
{
    $manifest = @file_get_contents("$work/prior-runtime.ls-tree", false, null, 0, REL049_MANIFEST_LIMIT + 1);
    rehearsalRequire(is_string($manifest) && hash('sha256', $manifest) === REL049_PRIOR_MANIFEST, 'rollback_prior_manifest_changed');
    $files = $directories = [];
    foreach (explode("\0", substr($manifest, 0, -1)) as $entry) {
        rehearsalRequire(preg_match('/\A(100644|100755) blob ([a-f0-9]{40})\t([^\x00-\x1f]+)\z/', $entry, $match) === 1,
            'rollback_prior_manifest_entry');
        $path = $match[3];
        $files[$path] = [$match[1], $match[2]];
        while (($path = dirname($path)) !== '.') {
            $directories[$path] = true;
        }
    }
    rehearsalRequire(count($files) === REL049_PRIOR_FILES && !is_link("$work/prior"), 'rollback_prior_manifest_inventory');
    $prefix = "$work/prior/";
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($prefix, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($entries as $entry) {
        $path = substr($entry->getPathname(), strlen($prefix));
        rehearsalRequire(!$entry->isLink(), 'rollback_prior_stage_link');
        if ($entry->isDir()) {
            rehearsalRequire(isset($directories[$path]), 'rollback_prior_stage_inventory');
            continue;
        }
        rehearsalRequire(isset($files[$path]) && $entry->isFile(), 'rollback_prior_stage_inventory');
        [$mode, $blob] = $files[$path];
        $hash = hash_init('sha1');
        hash_update($hash, 'blob ' . $entry->getSize() . "\0");
        rehearsalRequire(($entry->getPerms() & 0100) === ($mode === '100755' ? 0100 : 0)
            && hash_update_file($hash, $entry->getPathname()) && hash_final($hash) === $blob, 'rollback_prior_stage_blob');
        unset($files[$path]);
    }
    rehearsalRequire($files === [], 'rollback_prior_stage_inventory');
}

function rel049StagePrior(string $root, string $work, array $env, ?string $requested): array
{
    $started = hrtime(true);
    $unavailable = rel049PriorSelection($root, $work, $env, $requested);
    if ($unavailable !== null) {
        return ['requested' => $requested, 'state' => 'unavailable', 'code' => $unavailable];
    }
    $tree = rel049Git($root, $work, $env, ['rev-parse', "$requested^{tree}"]);
    rehearsalRequire($tree['exit'] === 0 && trim($tree['stdout']) === REL049_PRIOR_TREE, 'rollback_prior_tree_mismatch');
    $list = rel049Git($root, $work, $env, ['ls-tree', '-rz', $requested, '--', ...REL049_PRIOR_PATHS], REL049_MANIFEST_LIMIT);
    $manifest = $list['stdout'];
    rehearsalRequire($list['exit'] === 0 && hash('sha256', $manifest) === REL049_PRIOR_MANIFEST, 'rollback_prior_manifest_mismatch');
    $manifestPath = "$work/prior-runtime.ls-tree";
    rehearsalRequire(file_put_contents($manifestPath, $manifest) === strlen($manifest) && chmod($manifestPath, 0600),
        'rollback_prior_manifest_write');
    $archive = "$work/prior.tar.gz";
    $result = rel049Git($root, $work, $env, ['archive', '--format=tar.gz', '--output=' . $archive,
        $requested, '--', ...REL049_PRIOR_PATHS]);
    rehearsalRequire($result['exit'] === 0 && chmod($archive, 0600), 'rollback_prior_archive_failed');
    $identity = rel049ArchiveIdentity($archive);
    rel049ExtractPrior($work, $env, $identity);
    rel049VerifyPriorDirectory($work);
    rehearsalRequire(unlink($archive), 'rollback_prior_archive_cleanup');
    return ['requested' => $requested, 'state' => 'verified', 'code' => 'verified',
        'tree_sha' => REL049_PRIOR_TREE, 'manifest_sha256' => REL049_PRIOR_MANIFEST, 'files_verified' => REL049_PRIOR_FILES,
        'archive_ms' => round((hrtime(true) - $started) / 1e6, 1)] + $identity;
}

function rel049ProbePrior(string $source, string $work, array $env, array $db): float
{
    $env += ['FAOXIMA_TEST_DSN' => rehearsalDsn($db['name']), 'FAOXIMA_TEST_DB_USER' => $db['username'],
        'FAOXIMA_TEST_DB_PASSWORD' => $db['password'], 'REL046_PRIVATE_WORK' => $work];
    $probe = rehearsalProcess([PHP_BINARY, '-d', "open_basedir=$work", '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=',
        '-d', 'disable_functions=curl_exec,curl_multi_exec,stream_socket_client,socket_connect,fsockopen,pfsockopen',
        "$source/scripts/tests/rel-049-prior-revision-evidence.php", '--probe-prior'], $source, $env, 15);
    rehearsalRequire($probe['exit'] === 0 && trim($probe['stdout']) === 'prior_pending_state_read_only',
        'rollback_prior_compatibility_failed');
    return $probe['ms'];
}

function rel049ReadPriorPendingState(): void
{
    require_once __DIR__ . '/rel-046-installed-v1-workflow.php';
    [$work, , $schema] = rel046Boundary();
    rehearsalRequire(str_starts_with($schema, V1_ROLLBACK_ANCHOR . '_')
        || str_starts_with($schema, V1_JOURNEY_ANCHOR . '_'), 'rollback_prior_probe_boundary');
    rel049VerifyPriorDirectory($work);
    require "$work/prior/src/bootstrap.php";
    $pdo = rel046Db();
    $pdo->exec('START TRANSACTION READ ONLY');
    try {
        [$wallet, $journal] = rel046RollbackOperation($pdo);
        $intent = Claims::decode($wallet['value']);
        $target = Claims::decode($journal['target_state']);
        $id = $journal['id_invoice'];
        $invoice = SubscriptionRefunds::invoice($pdo, $id, REL046_BUYER);
        $claim = $invoice === null ? null : RebeccaAccountClaims::forInvoice($pdo, $invoice);
        rehearsalRequire($claim !== null && $journal['service_key'] === ReservationStore::serviceKey($id, '', '')
            && $invoice['Service_location'] === $journal['name_panel'] && $invoice['username'] === $journal['username']
            && !empty($target['rx_renewal_plan']) && ($intent['_rebecca'] ?? null) === ($target['_rebecca'] ?? null),
            'rollback_prior_pending_contract');
        $claim->requireInvoiceEvidence($invoice, $target['_rebecca']);
        rel046RollbackBalance($pdo);
        if (str_starts_with($schema, V1_JOURNEY_ANCHOR . '_')) {
            require_once __DIR__ . '/rel-052-installed-journey-rollback.php';
            rel052Projection($pdo);
        }
    } finally {
        $pdo->exec('ROLLBACK');
    }
}

function rel049ExpectStop(string $code, callable $operation): void
{
    try {
        $operation();
    } catch (RehearsalStop $stop) {
        rehearsalRequire($stop->getMessage() === $code, 'rollback_prior_unexpected_rejection');
        return;
    }
    throw new RehearsalStop('rollback_prior_negative_control_accepted');
}

function rel049PriorFixture(string $root): array
{
    $work = sys_get_temp_dir() . '/rel049-' . bin2hex(random_bytes(6));
    rehearsalRequire(mkdir($work, 0700), 'rollback_prior_fixture_directory');
    $env = rehearsalEnv($work);
    try {
        foreach (['bad-pin', str_repeat('0', 40)] as $wrong) {
            $bad = rehearsalProcess([PHP_BINARY, "$root/scripts/v1-staging-rehearsal.php", '--execute', '--rollback-only',
                '--candidate=' . str_repeat('1', 40), '--schema=' . V1_ROLLBACK_ANCHOR, "--prior-revision=$wrong"], $root, $env, 10);
            $report = json_decode($bad['stdout'], true);
            rehearsalRequire($bad['exit'] === 2 && ($report['code'] ?? null) === 'rollback_prior_revision_not_admitted'
                && ($report['cleanup']['status'] ?? null) === 'not_needed', 'rollback_prior_wrong_pin_rejection');
        }
        foreach ([
            [['--auth-receipt-sha256=' . str_repeat('c', 64)], 'invalid_auth_receipt_binding'],
            [['--observation-id=' . str_repeat('a', 31)], 'invalid_observation_id'],
            [['--observation-id=' . str_repeat('a', 32), '--auth-receipt-sha256=' . str_repeat('c', 63)], 'invalid_auth_receipt_binding'],
        ] as [$options, $code]) {
            $bad = rehearsalProcess([PHP_BINARY, "$root/scripts/v1-staging-rehearsal.php", '--execute', '--rollback-only',
                '--candidate=' . str_repeat('1', 40), '--schema=' . V1_ROLLBACK_ANCHOR,
                '--prior-revision=' . V1_PRIOR_REVISION, ...$options], $root, $env, 10);
            $report = json_decode($bad['stdout'], true);
            rehearsalRequire($bad['exit'] === 2 && ($report['code'] ?? null) === $code
                && ($report['cleanup']['status'] ?? null) === 'not_needed' && !isset($report['rehearsal_observation']),
                'rollback_prior_invalid_receipt_binding');
        }
        $noPin = rel049StagePrior($root, $work, $env, null);
        rehearsalRequire($noPin === ['requested' => null, 'state' => 'unavailable', 'code' => 'rollback_prior_revision_not_selected']
            && !file_exists("$work/prior"), 'rollback_prior_unselected_control');
        $repo = "$work/empty-repo";
        rehearsalRequire(mkdir($repo, 0700) && rel049Git($repo, $work, $env, ['init'])['exit'] === 0
            && rel049PriorSelection($repo, $work, $env, V1_PRIOR_REVISION) === 'rollback_prior_revision_missing',
            'rollback_prior_missing_control');
        rehearsalRequire(file_put_contents("$repo/.git/shallow", str_repeat('1', 40) . "\n") === 41
            && rel049PriorSelection($repo, $work, $env, V1_PRIOR_REVISION) === 'rollback_prior_checkout_shallow',
            'rollback_prior_shallow_control');

        // Test a changed archive even when the checkout cannot stage the admitted objects.
        $archive = "$work/prior.tar.gz";
        $gzip = gzencode('private archive corruption control');
        rehearsalRequire(is_string($gzip) && file_put_contents($archive, $gzip) === strlen($gzip), 'rollback_prior_corruption_fixture');
        $identity = rel049ArchiveIdentity($archive);
        $gzip[12] = $gzip[12] ^ "\x01";
        rehearsalRequire(file_put_contents($archive, $gzip) === strlen($gzip), 'rollback_prior_corruption_fixture');
        rel049ExpectStop('rollback_prior_archive_changed', static fn () => rel049ExtractPrior($work, $env, $identity));
        rel049ExpectStop('rollback_prior_archive_commit', static fn () => rel049ExtractPrior($work, $env, rel049ArchiveIdentity($archive)));
        rehearsalRequire(!file_exists("$work/prior") && unlink($archive), 'rollback_prior_corrupt_archive_staged');

        $prior = rel049StagePrior($root, $work, $env, V1_PRIOR_REVISION);
        if ($prior['state'] === 'verified') {
            $archiveResult = rel049Git($root, $work, $env, ['archive', '--format=tar.gz', '--output=' . $archive,
                V1_PRIOR_REVISION, '--', ...REL049_PRIOR_PATHS]);
            rehearsalRequire($archiveResult['exit'] === 0 && rel049ArchiveIdentity($archive) === array_intersect_key($prior, $identity),
                'rollback_prior_archive_not_reproducible');
            $compressed = file_get_contents($archive);
            rehearsalRequire(is_string($compressed) && strlen($compressed) === $prior['archive_bytes'], 'rollback_prior_corruption_fixture');
            $compressed[1024] = $compressed[1024] ^ "\x01";
            rehearsalRequire(file_put_contents($archive, $compressed) === strlen($compressed)
                && rename("$work/prior", "$work/verified"), 'rollback_prior_corruption_fixture');
            rel049ExpectStop('rollback_prior_archive_changed',
                static fn () => rel049ExtractPrior($work, $env, array_intersect_key($prior, $identity)));
            rehearsalRequire(!file_exists("$work/prior") && rename("$work/verified", "$work/prior"), 'rollback_prior_corrupt_archive_staged');
            rehearsalRequire(file_put_contents("$work/prior/version", "unexpected contents\n") !== false, 'rollback_prior_blob_fixture');
            rel049ExpectStop('rollback_prior_stage_blob', static fn () => rel049VerifyPriorDirectory($work));
        }
    } finally {
        $cleanup = rehearsalCleanup(null, [], [], $work);
    }
    rehearsalRequire($cleanup['status'] === 'complete' && !file_exists($work), 'rollback_prior_fixture_cleanup');
    return ['status' => 'passed', 'control_cases' => ['wrong_pin', 'unselected_pin', 'missing_commit', 'shallow_checkout',
        'corrupt_archive', 'wrong_archive_header'],
        'prior' => $prior, 'repeat_archive_and_blob_control' => $prior['state'] === 'verified' ? 'passed' : 'unavailable'];
}

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

try {
    require_once __DIR__ . '/../v1-staging-rehearsal.php';
    if ($argc === 2 && $argv[1] === '--probe-prior') {
        rel049ReadPriorPendingState();
        echo "prior_pending_state_read_only\n";
    } else {
        $root = dirname(__DIR__, 2);
        rehearsalRequire($argc === 1, 'rollback_prior_fixture_options');
        echo json_encode(rel049PriorFixture($root), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
    }
    exit(0);
} catch (Throwable $failure) {
    $code = $failure instanceof RehearsalStop ? $failure->getMessage() : 'rollback_prior_fixture_failed';
    echo json_encode(['status' => 'failed', 'code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
