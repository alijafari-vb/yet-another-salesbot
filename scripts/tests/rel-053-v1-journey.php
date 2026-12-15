<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Core\Release\ReleaseReadiness;

require_once __DIR__ . '/rel-042-person-ledger-migration.php';

const REL053_OWNER = 'a530000000000001';
const REL053_DEBTOR = 'a530000000000002';
const REL053_SUBS = ['ab00000000000001', 'ab00000000000002'];
const REL053_LATE_ROW = 'ef00000000000011';
const REL053_ARCHIVE_SUB = 'ab00000000000008';
const REL053_ARCHIVE_ORDER = 'cd00000000000010';
const REL053_RETAINED = ['ledger', 'archived', 'ledger_assigned', 'ledger_unassigned'];

function rel053Apply(PDO $pdo, string $stage, array $db, array $env): array
{
    // Model an older partial rollout with real admitted DDL. Remove only a newly created, empty binding table.
    People::install($pdo);
    rehearsalRequire($pdo->query('SELECT COUNT(*) FROM admin_manual_subscription_person')->fetchColumn() === '0',
        'legacy_fixture_partial_setup');
    $pdo->exec('DROP TABLE admin_manual_subscription_person');
    rel042SeedLegacy($pdo);
    $pdo->exec("UPDATE admin_manual_subscription SET provider_id = CASE id WHEN 'ab00000000000001'
        THEN '9007199254741993' ELSE '9007199254741994' END WHERE id IN ('ab00000000000001','ab00000000000002')");
    $padding = $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,snapshot,created_at)
        VALUES (?,'fixture','Legacy',?,'{\"source\":\"legacy\"}',100)");
    for ($i = 1; $i <= 17; $i++) {
        $padding->execute([sprintf('ef%014x', $i), "legacy-$i"]);
    }
    $pdo->exec("INSERT INTO admin_manual_person VALUES ('" . REL053_OWNER . "','مالک | café 🧪',123),
        ('" . REL053_DEBTOR . "','بدهکار تاریخی',124)");
    // Imported tombstones may outlive their subscription. An undelivered tombstone must never book a debt.
    $archive = $pdo->prepare("INSERT INTO admin_manual_sale
        (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,subscription_id)
        VALUES (?,'fixture','fixture','Legacy','archived-name',1,30,?,1,'deleted',100,?,?)");
    $archive->execute([REL053_ARCHIVE_ORDER, '40', 110, REL053_ARCHIVE_SUB]);
    $archive->execute(['cd00000000000011', '25', 110, REL053_ARCHIVE_SUB]);
    $archive->execute(['cd00000000000012', '99', null, REL053_ARCHIVE_SUB]);
    $pdo->exec("INSERT INTO admin_manual_order_debtor VALUES
        ('cd00000000000001','ab00000000000001','" . REL053_OWNER . "','fixture:opening',130),
        ('cd00000000000002','ab00000000000001','" . REL053_DEBTOR . "','fixture:historical',125),
        ('cd00000000000005','ab00000000000001','" . REL053_DEBTOR . "','fixture:conflict',127),
        ('cd00000000000006','ab00000000000002','" . REL053_DEBTOR . "','fixture:archived',128),
        ('cd00000000000009','ab00000000000002','" . REL053_DEBTOR . "','fixture:orphan',129),
        ('cd00000000000010','" . REL053_ARCHIVE_SUB . "','" . REL053_DEBTOR . "','fixture:retained',132)");
    $pdo->exec("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
        VALUES ('cd00000000000002',2,'fixture:receipt',130,'reversed',-51,'برگشت'),
               ('cd00000000000002',3,'fixture:receipt',140,'received',51,'پرداخت دوباره')");
    $pdo->exec("UPDATE admin_manual_sale SET paid_at=140,payment_revision=3 WHERE id='cd00000000000002'");

    $schema = schemaSnapshot($pdo);
    $rows = rel042Rows($pdo);
    $openingLedger = rel053OriginalLedger($pdo, false);
    $openingMoney = rel053OpeningAttribution($pdo);
    $readBindings = static fn (): array => [$pdo->query('SELECT * FROM admin_manual_person ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM admin_manual_order_debtor ORDER BY order_id')->fetchAll()];
    $bindings = $readBindings();
    $started = hrtime(true);
    $plan = rehearsalMaintenance($stage, $env, 'manual-sales-people-migrate', $db['name'], 'plan', false);
    $planMs = round((hrtime(true) - $started) / 1e6, 1);
    rehearsalRequire(count($schema['tables']) === 91 && $plan['schema']['state'] === 'partial'
        && $plan['missing'] === ['admin_manual_subscription_person'] && $plan['before']['active'] === REL042_ACTIVE
        && $plan['before']['tables']['admin_manual_subscription']['rows'] === 19
        && rel042Rows($pdo) === $rows && $readBindings() === $bindings && schemaSnapshot($pdo) === $schema,
        'legacy_plan_read_only');

    // Change only a nonfinancial final row, outside the legacy first-16 sample.
    $mutate = $pdo->prepare('UPDATE admin_manual_subscription SET snapshot=? WHERE id=?');
    rehearsalRequire($mutate->execute(['{"source":"drift"}', REL053_LATE_ROW]) && $mutate->rowCount() === 1,
        'legacy_drift_fixture');
    $drift = rehearsalMaintenance($stage, $env, 'manual-sales-people-migrate', $db['name'], 'plan_drift', true, $plan['plan_sha256'], 3);
    rehearsalRequire($drift['before']['legacy_samples'] === $plan['before']['legacy_samples']
        && $drift['before']['active'] === $plan['before']['active']
        && $drift['before']['tables']['admin_manual_subscription']['sha256']
            !== $plan['before']['tables']['admin_manual_subscription']['sha256']
        && $drift['plan_sha256'] !== $plan['plan_sha256'] && schemaSnapshot($pdo) === $schema && $readBindings() === $bindings,
        'legacy_drift_must_precede_ddl');
    rehearsalRequire($mutate->execute(['{"source":"legacy"}', REL053_LATE_ROW]) && $mutate->rowCount() === 1
        && rel042Rows($pdo) === $rows, 'legacy_drift_fixture_reset');

    $started = hrtime(true);
    $applied = rehearsalMaintenance($stage, $env, 'manual-sales-people-migrate', $db['name'], 'applied', true, $plan['plan_sha256']);
    $applyMs = round((hrtime(true) - $started) / 1e6, 1);
    rehearsalRequire($applied['before'] === $plan['before'] && $applied['schema_after']['state'] === 'ready'
        && $applied['after']['tables']['admin_manual_subscription_person']['rows'] === 0
        && $applied['after']['reconciliation']['active'] === REL042_ACTIVE
        && $applied['after']['reconciliation']['assigned'] === REL042_PERSON
        && $applied['after']['reconciliation']['missing_order_bindings'] === 1
        && array_intersect_key($applied['after']['reconciliation'], $openingLedger) === $openingLedger
        && rel042Rows($pdo) === $rows && $readBindings() === $bindings && rel053OpeningAttribution($pdo) === $openingMoney,
        'legacy_exact_additive_apply');
    // Record known fixture owners through the ordinary explicit writer after proving no automatic attribution.
    foreach (REL053_SUBS as $sub) {
        rehearsalRequire(People::linkSubscription($pdo, $sub, REL053_OWNER, 'fixture:current-owner'), 'legacy_fixture_owner_link');
    }
    $pdo->exec("INSERT INTO admin_manual_subscription_person VALUES
        ('ab00000000000009','" . REL053_OWNER . "','fixture:missing',131)");
    $installed = rehearsalMaintenance($stage, $env, 'manual-sales-people-migrate', $db['name'], 'plan', false);
    $bind = rel042Rows($pdo, true);
    $schema = schemaSnapshot($pdo);
    $unchanged = rehearsalMaintenance($stage, $env, 'manual-sales-people-migrate', $db['name'], 'unchanged', true, $installed['plan_sha256']);
    rehearsalRequire(count($schema['tables']) === 92 && $unchanged['before'] === $installed['before']
        && rel042Rows($pdo) === $rows && rel042Rows($pdo, true) === $bind && schemaSnapshot($pdo) === $schema,
        'legacy_repeat_changed_state');
    return ['schema_profiles' => [89, 91, 92, 93, 94], 'plan_sha256' => $plan['plan_sha256'],
        'repeat_plan_sha256' => $installed['plan_sha256'], 'plan_ms' => $planMs, 'apply_ms' => $applyMs,
        'controls' => ['read_only_plan', 'late_row_drift', 'additive_apply', 'no_inferred_binding', 'unchanged_repeat']];
}

/** Fixture oracle: sum only independently identified original orders using native decimal arithmetic. */
function rel053OriginalTotals(PDO $pdo, array $ids): array
{
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $query = $pdo->prepare("SELECT COUNT(*) AS orders, CAST(COALESCE(SUM(amount),0) AS CHAR) AS booked,
        CAST(COALESCE(SUM(IF(paid_at IS NULL,0,amount)),0) AS CHAR) AS paid,
        CAST(COALESCE(SUM(IF(paid_at IS NULL,amount,0)),0) AS CHAR) AS outstanding
        FROM admin_manual_sale WHERE id IN ($marks)");
    $query->execute($ids);
    $totals = $query->fetch();
    $totals['orders'] = (int) $totals['orders'];
    rehearsalRequire($totals['orders'] === count($ids), 'legacy_original_order_ids');
    return $totals;
}

function rel053OriginalLedger(PDO $pdo, bool $daily): array
{
    $original = $pdo->query('SELECT id,state,delivery_at FROM admin_manual_sale ORDER BY id')->fetchAll();
    $new = array_values(array_filter(array_column($original, 'id'),
        static fn (string $id): bool => !str_starts_with($id, 'cd000000000000')));
    rehearsalRequire(count($new) === ($daily ? 3 : 0), 'legacy_daily_order_count');
    $activeAssigned = ['cd00000000000001', 'cd00000000000002', ...$new];
    $activeUnassigned = ['cd00000000000003', 'cd00000000000004', 'cd00000000000005'];
    $archiveAssigned = ['cd00000000000006', REL053_ARCHIVE_ORDER];
    $archiveUnassigned = ['cd00000000000011'];
    $active = [...$activeAssigned, ...$activeUnassigned];
    $archived = [...$archiveAssigned, ...$archiveUnassigned];
    sort($active, SORT_STRING);
    rehearsalRequire(array_column(array_filter($original, static fn (array $row): bool => $row['state'] === 'delivered'), 'id') === $active
        && array_column(array_filter($original, static fn (array $row): bool =>
            $row['state'] === 'deleted' && $row['delivery_at'] !== null), 'id') === $archived, 'legacy_original_delivery_sets');
    return array_map(static fn (array $ids): array => rel053OriginalTotals($pdo, $ids), [
        'active' => $active, 'assigned' => $activeAssigned, 'unassigned' => $activeUnassigned,
        'ledger' => [...$active, ...$archived], 'archived' => $archived,
        'ledger_assigned' => [...$activeAssigned, ...$archiveAssigned], 'ledger_unassigned' => [...$activeUnassigned, ...$archiveUnassigned],
    ]);
}

function rel053OpeningAttribution(PDO $pdo): array
{
    $high = ['orders' => 1, 'booked' => '18446744073709551615', 'paid' => '0', 'outstanding' => '18446744073709551615'];
    $paid = ['orders' => 1, 'booked' => '51', 'paid' => '51', 'outstanding' => '0'];
    $owner = People::dossier($pdo, REL053_OWNER);
    $debtor = People::dossier($pdo, REL053_DEBTOR);
    $byPerson = ['current_owner' => $owner['active'], 'historical_debtor' => $debtor['active']];
    rehearsalRequire($byPerson === ['current_owner' => $high, 'historical_debtor' => $paid]
        && $owner['settlement_review_orders'] === 1
        && People::dossier($pdo, REL053_OWNER, REL053_SUBS[0])['active'] === $high
        && People::dossier($pdo, REL053_DEBTOR, REL053_SUBS[0])['active'] === $paid
        && $owner['ledger'] === $high && $debtor['ledger'] === rel053OriginalTotals($pdo,
            ['cd00000000000002', 'cd00000000000006', 'cd00000000000010'])
        && People::dossier($pdo, REL053_DEBTOR, REL053_ARCHIVE_SUB)['ledger'] === rel053OriginalTotals($pdo, ['cd00000000000010']),
        'legacy_person_and_historical_debtor');

    $subscriptions = array_map(static fn (string $id): array => ManualSales::subscription($pdo, $id), REL053_SUBS);
    $bySubscription = array_map(static fn (array $row): array => ['orders' => (int) $row['orders'],
        'booked' => (string) $row['booked'], 'paid' => (string) $row['collected'], 'outstanding' => (string) $row['debt']], $subscriptions);
    rehearsalRequire($bySubscription === [REL042_PERSON, ['orders' => 2, 'booked' => '71', 'paid' => '0', 'outstanding' => '71']]
        && array_column($subscriptions, 'provider_id') === ['9007199254741993', '9007199254741994'], 'legacy_subscription_projection');
    return ['by_person' => $byPerson, 'by_subscription' => $bySubscription];
}

function rel053Projection(PDO $pdo, bool $daily): array
{
    $ledger = People::reconcile($pdo);
    $originalLedger = rel053OriginalLedger($pdo, $daily);
    $money = $daily ? [
        ['orders' => 8, 'booked' => '18446744073709628495', 'paid' => '34051', 'outstanding' => '18446744073709594444'],
        ['orders' => 5, 'booked' => '18446744073709628391', 'paid' => '34051', 'outstanding' => '18446744073709594340'],
    ] : [REL042_ACTIVE, REL042_PERSON];
    $evidence = ['assigned' => $daily ? 5 : 2, 'unassigned' => 1, 'orphan' => 1, 'conflict' => 1,
        'retired' => 4, 'uncertain' => 1, 'failed' => 1];
    rehearsalRequire([$ledger['active'], $ledger['assigned']] === $money && $ledger['unassigned'] === REL042_UNASSIGNED
        && $ledger['evidence'] === $evidence && $ledger['missing_order_bindings'] === 1
        && $ledger['missing_subscription_bindings'] === 1
        && array_intersect_key($ledger, $originalLedger) === $originalLedger, 'legacy_global_reconciliation');
    $attribution = rel053OpeningAttribution($pdo);
    rehearsalRequire(array_column(People::subscriptions($pdo, REL053_OWNER), 'subscription_id')
        === [...REL053_SUBS, 'ab00000000000009'], 'legacy_current_ownership');
    $archive = array_column(People::dossierSubscriptions($pdo, REL053_DEBTOR), null, 'subscription_id')[REL053_ARCHIVE_SUB];
    $orders = People::dossierOrders($pdo, REL053_DEBTOR);
    $archivedOrder = array_column($orders, null, 'order_id')[REL053_ARCHIVE_ORDER];
    rehearsalRequire(array_column($orders, 'evidence') === ['assigned', 'conflict', 'retired', 'orphan', 'retired']
        && !$archive['source_exists'] && $archive['current_owner_id'] === null
        && $archive['ledger'] === rel053OriginalTotals($pdo, ['cd00000000000010', 'cd00000000000011'])
        && $archive['attributed'] === rel053OriginalTotals($pdo, ['cd00000000000010'])
        && $archivedOrder['attribution'] === 'assigned' && $archivedOrder['current_owner_id'] === null
        && $archivedOrder['ledger']['outstanding'] === '40', 'legacy_missing_subscription_archive');

    $history = [
        'sales' => "SELECT * FROM admin_manual_sale WHERE id LIKE 'cd000000000000%' ORDER BY id",
        'receipt' => "SELECT * FROM admin_manual_sale_payment WHERE sale_id LIKE 'cd000000000000%' ORDER BY sale_id,revision",
        'prices' => "SELECT * FROM admin_manual_sale_price WHERE sale_id LIKE 'cd000000000000%' ORDER BY sale_id,revision",
        'subscriptions' => "SELECT * FROM admin_manual_subscription WHERE id LIKE 'ab000000000000%' OR id LIKE 'ef000000000000%' ORDER BY id",
        'people' => "SELECT * FROM admin_manual_person WHERE id IN ('" . REL053_OWNER . "','" . REL053_DEBTOR . "') ORDER BY id",
        'debtors' => "SELECT * FROM admin_manual_order_debtor WHERE order_id LIKE 'cd000000000000%' ORDER BY order_id",
        'owners' => "SELECT * FROM admin_manual_subscription_person WHERE subscription_id LIKE 'ab000000000000%' ORDER BY subscription_id",
        'claims' => "SELECT * FROM rebecca_account_claim WHERE panel_id='1' ORDER BY owner_kind,owner_id",
        'renames' => "SELECT * FROM admin_manual_subscription_rename WHERE subscription_id='a000000000000001' ORDER BY id",
        'leases' => "SELECT * FROM renewal_lock WHERE service_key LIKE 'inv:rel044-%' ORDER BY service_key",
    ];
    $rows = array_map(static fn (string $sql): array => $pdo->query($sql)->fetchAll(), $history);
    rehearsalRequire(array_map('count', $rows) === ['sales' => 11, 'receipt' => 3, 'prices' => 2, 'subscriptions' => 19,
        'people' => 2, 'debtors' => 6, 'owners' => 3, 'claims' => 6, 'renames' => 3, 'leases' => 2]
        && array_column($rows['receipt'], 'amount') === ['51', '-51', '51']
        && array_column($rows['prices'], 'new_amount') === ['18446744073709551615', '51'],
        'legacy_history_identity');
    $pending = ['claims' => count(array_filter($rows['claims'], static fn (array $row): bool => $row['state'] !== 'confirmed')),
        'renames' => count(array_filter($rows['renames'], static fn (array $row): bool => $row['state'] !== 'confirmed')),
        'leases' => count($rows['leases'])];
    $collation = $pdo->query('SELECT @@collation_database')->fetchColumn();
    rehearsalRequire($pending === ['claims' => 5, 'renames' => 2, 'leases' => 2] && $collation === 'utf8mb4_unicode_ci',
        'legacy_pending_and_collation');
    $projection = ['global' => $ledger] + $attribution + [
        'pending' => $pending, 'collation' => $collation, 'legacy_sha256' => hash('sha256', serialize($rows))];
    return $projection + ['projection_sha256' => hash('sha256', serialize($projection))];
}

/** Compact the new ledger evidence within the existing V6 receipt limit. */
function rel053ReceiptProjection(array $projection, bool $opening, bool $includeActivePartitions = false): array
{
    $retainedKeys = array_flip(REL053_RETAINED);
    $retained = array_map('array_values', array_intersect_key($projection['global'], $retainedKeys));
    if ($opening) {
        $projection['global'] = array_diff_key($projection['global'], $retainedKeys);
    } else {
        $projection = array_intersect_key($projection, array_flip(['global', 'legacy_sha256', 'projection_sha256']));
        $projection['global'] = array_intersect_key($projection['global'],
            array_flip($includeActivePartitions ? ['active', 'assigned', 'unassigned'] : ['active']));
    }
    return $projection + ['retained' => $retained];
}

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

require_once __DIR__ . '/../v1-staging-rehearsal.php';
require_once __DIR__ . '/rel-052-installed-journey-rollback.php';
try {
    rehearsalRequire($argc === 1, 'legacy_fixture_arguments');
    $root = dirname(__DIR__, 2);
    $run = rel052RunJourney($root, V1_LEGACY_ANCHOR, ['--legacy-upgrade']);
    echo $run['stdout'];
    require_once "$root/src/bootstrap.php";
    $receipt = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    $observed = ReleaseReadiness::inspect([], [], [])->withStagingRehearsal($run['stdout'], true)
        ->toArray(true)['operator_checklist']['supplied_staging_rehearsal'] ?? [];
    $legacy = $receipt['legacy_upgrade'] ?? [];
    rehearsalRequire($run['exit'] === 1 && ($observed['status'] ?? null) === 'incomplete'
        && $receipt['cleanup'] === ['status' => 'complete', 'databases_removed' => $receipt['journey_restore'] === null ? 1 : 2,
            'accounts_removed' => $receipt['journey_restore'] === null ? 2 : 3]
        && ($legacy['schema_profiles'] ?? null) === [89, 91, 92, 93, 94]
        && $legacy['opening']['retained']['archived'] === [3, '137', '72', '65']
        && $legacy['capture']['retained']['archived'] === $legacy['opening']['retained']['archived']
        && $legacy['capture']['retained']['ledger_unassigned'] === [4, '129', '0', '129']
        && $legacy['opening']['legacy_sha256'] === $legacy['capture']['legacy_sha256'], 'legacy_fixture_execution');
    $restore = $receipt['journey_restore'];
    if ($receipt['checks']['installed_rollback']['code'] === 'rollback_mysql_trigger_privilege_1419') {
        rehearsalRequire($restore === null && $observed['journey_evidence']['status'] === 'blocked'
            && $receipt['rehearsal_observation']['artifact_sha256'] === null, 'legacy_restricted_trigger_gate');
    } else {
        require_once __DIR__ . '/rel-049-prior-revision-evidence.php';
        $selection = rel049PriorSelection($root, $root, rehearsalEnv(sys_get_temp_dir()), V1_PRIOR_REVISION);
        $projection = $legacy['capture']['projection_sha256'];
        rehearsalRequire($observed['journey_evidence']['status'] === ($selection === null ? 'fixture_observed' : 'partial')
            && $restore['legacy_projection'] === ['source_sha256' => $projection, 'restored_sha256' => $projection,
                'reconciled_sha256' => $projection] && $receipt['installed_rollback']['triggers'] === 41,
            'legacy_restore_and_resume');
    }
    $changed = $receipt;
    $changed['legacy_upgrade']['capture']['global']['active']['booked'] = '0';
    rehearsalRequire(ReleaseReadiness::inspect([], [], [])->withStagingRehearsal(json_encode($changed, JSON_THROW_ON_ERROR), true)
        ->exitCode === 2, 'legacy_bound_receipt_tampering');
    echo "REL-053: exact legacy opening, upgrade and bounded recovery outcome verified.\n";
} catch (Throwable $failure) {
    $code = $failure instanceof RehearsalStop ? $failure->getMessage() : 'legacy_fixture_runtime_error';
    echo json_encode(['status' => 'failed', 'code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
