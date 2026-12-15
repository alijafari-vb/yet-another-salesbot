<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Core\Release\ReleaseReadiness;

function rel052Populate(Rel046Http $http, PDO $pdo, string $work, string $subscription, string $owner): array
{
    $sale = '/panel/manual_sales.php?tab=sale';
    $people = '/panel/manual_sales_people.php';
    $renew = "/panel/manual_sales.php?tab=renew&subscription=$subscription";
    $orders = [];
    foreach ([
        [$sale, 'sale', ['volume' => '6', 'days' => '18', 'price' => '27050', 'panel' => REL046_PANEL, 'username' => 'workflow-manual-extra']],
        [$renew, 'renew', ['volume' => '5', 'days' => '20', 'price' => '15675']],
    ] as [$path, $tab, $fields]) {
        $preview = $http->post($path, ['_action' => 'prepare', 'paid' => 'no'] + $fields, 'journey_manual_preview');
        rel046Check(preg_match('/\A[a-f0-9]{24}\z/', $preview['preview'] ?? '') === 1, 'journey_preview_identity');
        $submit = "/panel/manual_sales.php?tab=$tab&preview=" . $preview['preview'];
        $placed = $http->post($submit, ['_action' => 'submit'], 'journey_manual_submit');
        $id = $placed['subscription'] ?? '';
        $order = $placed['from_order'] ?? '';
        rel046Check(($placed['delivery'] ?? '') === '1' && preg_match('/\A[a-f0-9]{16}\z/', $id) === 1
            && preg_match('/\A[a-f0-9]{16}\z/', $order) === 1
            && ($tab === 'renew' ? $id === $subscription : $id !== $subscription), 'journey_manual_delivery');
        $before = rel048Effects($pdo, $work);
        [$status, $html] = $http->request($submit, ['_action' => 'submit', '_csrf' => $http->token($sale)]);
        rel046Check($status === 200 && str_contains($html, 'پیش‌نمایش منقضی شده است.')
            && rel048Effects($pdo, $work) === $before, 'journey_manual_submit_replay');
        $orders[$tab] = $order;
        if ($tab === 'sale') {
            rel046Person($http, "$people?assign=subscription&subscription=$id", ['kind' => 'subscription', 'person' => $owner]);
        }
        // Bind the debtor through the same preview/confirmation flow as the first order.
        $target = ManualSalesPeople::assignmentTarget($pdo, $id, $order);
        if (($target['person_id'] ?? null) !== $owner) {
            rel046Person($http, "$people?assign=debtor&subscription=$id&order=$order", ['kind' => 'debtor', 'person' => $owner]);
        }
    }
    rel046Check($orders['sale'] !== $orders['renew'], 'journey_distinct_order_ids');
    $state = json_decode(file_get_contents("$work/provider.json"), true, 12, JSON_THROW_ON_ERROR);
    $writes = array_map(static fn (array $write): array => array_slice($write, 0, 3), array_slice($state['writes'], 4));
    rel046Check($writes === [['create', REL046_EXTRA_MANUAL_ID, 6 * REL046_GIB], ['reset', REL046_MANUAL_ID],
        ['update', REL046_MANUAL_ID, 5 * REL046_GIB]], 'journey_exact_manual_provider_effects');
    return rel052Projection($pdo, true) + ['manual_submit_replay' => 'no_duplicate_effect'];
}

// The pinned prior revision probes this function with its original reporting models.
function rel052Projection(PDO $pdo, bool $retainedContract = false): array
{
    $people = $pdo->query("SELECT display_name,id FROM admin_manual_person WHERE display_name IN ('Fixture owner','Fixture debtor')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $owner = $people['Fixture owner'] ?? null;
    $debtor = $people['Fixture debtor'] ?? null;
    rel046Check(count($people) === 2 && is_string($owner) && is_string($debtor) && $owner !== $debtor, 'journey_people_identity');
    $subs = ManualSalesPeople::subscriptions($pdo, $owner, includeDetails: true);
    usort($subs, static fn (array $a, array $b): int => strcmp($a['username'], $b['username']));
    rel046Check(array_column($subs, 'username') === ['workflow-manual', 'workflow-manual-extra']
        && array_column($subs, 'provider_id') === [(string) REL046_MANUAL_ID, (string) REL046_EXTRA_MANUAL_ID],
        'journey_owned_subscriptions');
    $claims = $pdo->prepare("SELECT owner_id,provider_id,panel_id,state FROM rebecca_account_claim
        WHERE owner_kind='manual' AND owner_id IN (?,?) ORDER BY provider_id");
    $claims->execute(array_column($subs, 'subscription_id'));
    $identities = $claims->fetchAll();
    rel046Check(array_column($identities, 'owner_id') === array_column($subs, 'subscription_id')
        && array_column($identities, 'provider_id') === array_column($subs, 'provider_id')
        && array_column($identities, 'panel_id') === ['46000104', '46000104']
        && array_column($identities, 'state') === ['confirmed', 'confirmed'], 'journey_provider_claim_projection');
    $ownerOrders = ManualSalesPeople::dossierOrders($pdo, $owner);
    $debtorOrders = ManualSalesPeople::dossierOrders($pdo, $debtor);
    usort($ownerOrders, static fn (array $a, array $b): int => strcmp($a['amount'], $b['amount']));
    rel046Check(array_column($ownerOrders, 'amount') === ['15675', '27050']
        && count($debtorOrders) === 1 && $debtorOrders[0]['amount'] === '34000', 'journey_exact_orders');
    $allOrders = [...$ownerOrders, ...$debtorOrders];
    rel046Check(array_column($allOrders, 'source_subscription_id') === [$subs[0]['subscription_id'], $subs[1]['subscription_id'], $subs[0]['subscription_id']]
        && array_column($allOrders, 'evidence') === ['assigned', 'assigned', 'assigned']
        && array_column($allOrders, 'state') === ['delivered', 'delivered', 'delivered']
        && count(array_unique(array_column($allOrders, 'order_id'))) === 3
        && $allOrders[0]['paid_at'] === null && $allOrders[1]['paid_at'] === null && (int) $allOrders[2]['paid_at'] > 0,
        'journey_order_identity_and_settlement');
    $read = $pdo->prepare('SELECT sale_id,action,amount,revision FROM admin_manual_sale_payment WHERE sale_id IN (?,?,?) ORDER BY sale_id,revision');
    $read->execute(array_column($allOrders, 'order_id'));
    $receipts = $read->fetchAll();
    rel046Check($receipts === [['sale_id' => $allOrders[2]['order_id'], 'action' => 'received', 'amount' => '34000', 'revision' => '1']],
        'journey_exact_receipt');
    $ownerDossier = ManualSalesPeople::dossier($pdo, $owner);
    $debtorDossier = ManualSalesPeople::dossier($pdo, $debtor);
    $ownerTotals = $ownerDossier['active'];
    $debtorTotals = $debtorDossier['active'];
    rel046Check($ownerTotals === ['orders' => 2, 'booked' => '42725', 'paid' => '0', 'outstanding' => '42725']
        && $debtorTotals === ['orders' => 1, 'booked' => '34000', 'paid' => '34000', 'outstanding' => '0'], 'journey_exact_totals');
    if ($retainedContract) {
        rel046Check(array_column($allOrders, 'current_owner_id') === [$owner, $owner, $owner]
            && array_column($allOrders, 'debtor_id') === [$owner, $owner, $debtor]
            && array_column($allOrders, 'attribution') === ['assigned', 'assigned', 'assigned']
            && $ownerDossier['ledger'] === $ownerTotals && $debtorDossier['ledger'] === $debtorTotals,
            'journey_retained_ledger_compatibility');
    }
    return ['people' => 2, 'subscriptions' => 2, 'orders' => 3, 'receipt_amount' => '34000',
        'owner_outstanding' => '42725', 'historical_debtor_paid' => '34000',
        'projection_sha256' => hash('sha256', serialize([$owner, $debtor, $subs, $identities, $allOrders, $receipts, $ownerTotals, $debtorTotals]))];
}

function rel052JournalIdentity(array $wallet, array $journal): string
{
    return hash('sha256', serialize([$wallet['id'], $wallet['id_user'], $journal['op_id'],
        $journal['ref'], $journal['id_invoice'], $journal['service_key'], $journal['username'], $journal['name_panel']]));
}

function rel052ReadinessControls(array $raw): void
{
    $read = static function (array $candidate, array $expected = []): ReleaseReadiness {
        return ReleaseReadiness::inspect([], [], [])->withStagingRehearsal(json_encode($candidate, JSON_THROW_ON_ERROR), true, $expected);
    };
    $tampered = $raw;
    $tampered['candidate'] = str_repeat('0', 40);
    rehearsalRequire($read($tampered)->exitCode === 2, 'journey_receipt_digest_rejects_tamper');
    $started = $raw['rehearsal_observation']['events']['started']['utc'];
    $expected = ['candidate' => $raw['candidate'], 'prior' => V1_PRIOR_REVISION,
        'id' => $raw['rehearsal_observation']['id'], 'since' => substr($started, 0, 19) . 'Z'];
    rehearsalRequire(isset($read($raw, $expected)->toArray(true)['operator_checklist']['supplied_staging_rehearsal']),
        'journey_expected_run_matches');
    foreach ([
        ['candidate' => str_repeat('0', 40)],
        ['prior' => str_repeat('0', 40)],
        ['id' => str_repeat('0', 32)],
        ['since' => gmdate('Y-m-d\TH:i:s\Z', strtotime($expected['since']) + 1)],
    ] as $wrong) {
        $result = $read($raw, array_replace($expected, $wrong))->toArray(true);
        rehearsalRequire($result['code'] === 'same_dataset_rehearsal_mismatch'
            && !isset($result['operator_checklist']['supplied_staging_rehearsal']), 'journey_operator_selection_mismatch');
    }

    $cleanup = $raw;
    $cleanup['status'] = 'failed';
    $cleanup['cleanup']['status'] = 'failed';
    $cleanup['rehearsal_observation']['receipt_sha256'] = ReleaseReadiness::rehearsalReceiptDigest($cleanup);
    $observed = $read($cleanup)->toArray(true)['operator_checklist']['supplied_staging_rehearsal']['journey_evidence'] ?? [];
    rehearsalRequire(($observed['status'] ?? null) === 'blocked' && $observed['restored'] === null, 'journey_cleanup_blocks');

    if ($raw['journey_restore'] !== null) {
        foreach (['source_snapshot_sha256', 'artifact_sha256', 'projection_sha256'] as $field) {
            $wrong = $raw;
            $wrong['journey_restore'][$field] = str_repeat('0', 64);
            $wrong['rehearsal_observation']['receipt_sha256'] = ReleaseReadiness::rehearsalReceiptDigest($wrong);
            rehearsalRequire($read($wrong)->exitCode === 2, 'journey_rejects_mismatched_' . $field);
        }
    }
}

function rel052RunJourney(string $root, string $anchor, array $flags = []): array
{
    rehearsalRequire(getenv('FAOXIMA_TEST_DSN') === rehearsalDsn($anchor), 'journey_fixture_anchor');
    $env = rehearsalEnv(sys_get_temp_dir());
    $head = rehearsalProcess(['/usr/bin/git', 'rev-parse', 'HEAD'], $root, $env, 10);
    $env += ['FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'), 'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
        'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD')];
    rehearsalRequire($head['exit'] === 0, 'journey_fixture_candidate');
    $profile = in_array('--release-candidate', $flags, true) ? [] : ['--journey-rollback'];
    return rehearsalProcess([PHP_BINARY, "$root/scripts/v1-staging-rehearsal.php", '--execute', ...$profile,
        '--schema=' . $anchor, '--candidate=' . trim($head['stdout']), '--prior-revision=' . V1_PRIOR_REVISION, ...$flags],
        $root, $env, 150);
}

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

require_once __DIR__ . '/../v1-staging-rehearsal.php';
try {
    rehearsalRequire($argc === 1, 'journey_fixture_arguments');
    $root = dirname(__DIR__, 2);
    $run = rel052RunJourney($root, V1_JOURNEY_ANCHOR);
    echo $run['stdout'];
    require_once "$root/src/bootstrap.php";
    $received = ReleaseReadiness::inspect([], [], [])->withStagingRehearsal($run['stdout'], true)->toArray(true);
    $observed = $received['operator_checklist']['supplied_staging_rehearsal'] ?? [];
    rehearsalRequire($run['exit'] === 1 && ($observed['status'] ?? null) === 'incomplete'
        && ($observed['journey_evidence']['status'] ?? null) !== null && $observed['profile'] === 'journey_rollback'
        && $observed['cleanup'] === 'complete', 'journey_fixture_execution');
    $proof = $observed['journey_evidence'];
    $check = $observed['checks']['installed_rollback'];
    if (($check['code'] ?? null) === 'rollback_mysql_trigger_privilege_1419') {
        // This is the expected negative control when CI uses restricted binary logging.
        rehearsalRequire($proof['status'] === 'blocked' && $proof['restored'] === null
            && $observed['rehearsal_observation']['artifact_sha256'] === null, 'journey_restricted');
    } else {
        require_once __DIR__ . '/rel-049-prior-revision-evidence.php';
        $selection = rel049PriorSelection($root, $root, rehearsalEnv(sys_get_temp_dir()), V1_PRIOR_REVISION);
        rehearsalRequire($proof['status'] === ($selection === null ? 'fixture_observed' : 'partial')
            && $proof['restored']['auth']['admin'] === 'fresh_login_only'
            && $proof['restored']['source_snapshot_sha256'] === $proof['restored']['restored_snapshot_sha256']
            && $proof['restored']['projection_sha256'] === $proof['captured']['projection_sha256'],
            'journey_restored_binding');
    }
    $raw = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire(!array_key_exists('legacy_upgrade', $raw), 'journey_original_profile_preserved');
    rel052ReadinessControls($raw);
    echo "REL-052: one installed dataset and bounded recovery outcome verified.\n";
} catch (Throwable $failure) {
    $code = $failure instanceof RehearsalStop ? $failure->getMessage() : 'journey_fixture_runtime_error';
    echo json_encode(['status' => 'failed', 'code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
