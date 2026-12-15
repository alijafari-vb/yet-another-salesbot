<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Reporting\RebeccaClaimReview as Review;
use Faoxima\Admin\Reporting\RebeccaInventory as Inventory;
use Faoxima\Admin\Reporting\RebeccaInventoryAdoption as Adoption;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

require_once __DIR__ . '/plat-031-rebecca-inventory.php';

const CLAIM_ORDER = '2000000000000001';
const CLAIM_AMOUNT = '18446744073709551615';

function claimReviewSeed(PDO $pdo, string $origin): array
{
    RebeccaAccountClaims::install($pdo);
    ManualSalesPeople::install($pdo);
    $pdo->exec("UPDATE admin_manual_sale SET amount=" . CLAIM_AMOUNT . ", paid_at=123456 WHERE id='" . CLAIM_ORDER . "'");
    $pdo->exec("UPDATE invoice SET price_product='0009007199254740993.50' WHERE id_invoice='bot-2'");
    $current = ManualSalesPeople::createPerson($pdo, 'Synthetic current name');
    $debtor = ManualSalesPeople::createPerson($pdo, 'Synthetic historical name');
    ManualSalesPeople::linkSubscription($pdo, INVENTORY_LOCAL, $current, 'fixture');
    ManualSalesPeople::linkOrderDebtor($pdo, CLAIM_ORDER, INVENTORY_LOCAL, $debtor, 'fixture');

    $bind = static fn (string $id, string $code, string $name): string => hash('sha256', json_encode(
        [$id, $code, $name, Rebecca::rebeccaGetBaseUrl("$origin/$code/")], JSON_THROW_ON_ERROR));
    $main = $bind('1', 'main', 'ربکای آزمایشی');
    $other = $bind('2', 'other', 'موقعیت مستقل');
    $insert = $pdo->prepare('INSERT INTO rebecca_account_claim
        (owner_kind,owner_id,panel_id,binding,alias,username,provider_id,state,attempted_at,created_at,updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,90,120)');
    foreach ([
        ['manual', INVENTORY_LOCAL, '1', $main, 'alpha-manual', INVENTORY_BIG_ID, 'confirmed', 100],
        ['manual', INVENTORY_STAGED, '1', $main, 'zulu-staged', '90', 'confirmed', 100],
        ['invoice', 'bot-2', '1', $main, 'beta-bot', '2', 'confirmed', 100],
        ['invoice', 'bot-11', '1', $main, 'juliet-retired-local', '11', 'retired', 100],
        ['invoice', 'bot-12', '1', $main, 'kilo-malformed', '12', 'confirmed', 100],
        ['invoice', 'bot-13', '1', $main, 'lima-name-unknown', null, 'attempted', 100],
        ['invoice', 'bot-missing', '1', $main, 'missing-owner', '900', 'confirmed', 100],
        ['invoice', 'pending-review', '1', $main, 'pending-review', '901', 'review', 100],
        ['invoice', 'bad-scope', '1', str_repeat('a', 64), 'scope-hidden', '902', 'confirmed', 100],
        ['invoice', 'other-ref', '2', $other, 'other-account', INVENTORY_BIG_ID, 'review', null],
        ['invoice', 'malformed-id', '1', $main, 'malformed-id', '0007', 'review', null],
    ] as [$kind, $ref, $panel, $binding, $name, $id, $state, $at]) {
        $insert->execute([$kind, $ref, $panel, $binding, strtolower($name), $name, $id, $state, $at]);
    }
    for ($i = 1; $i <= 24; $i++) {
        $ref = sprintf('queued-%02d', $i);
        $insert->execute(['invoice', $ref, '1', $main, $ref, $ref, null, 'review', null]);
    }
    return ['current' => $current, 'debtor' => $debtor, 'binding' => $main];
}

function claimReviewSnapshot(PDO $pdo): array
{
    $result = inventorySnapshot($pdo);
    foreach (['rebecca_account_claim' => 'owner_kind,owner_id', 'admin_manual_rebecca_adoption' => 'subscription_id',
        'admin_manual_person' => 'id', 'admin_manual_subscription_person' => 'subscription_id',
        'admin_manual_order_debtor' => 'order_id'] as $table => $order) {
        $result[$table] = serialize($pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC));
    }
    return $result;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;
require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$fixture = new Core041RebeccaFixture();
try {
    $fixture->set(inventoryRoutes());
    $pdo = inventoryDb();
    inventorySeed($pdo, $fixture->origin);
    $absent = Review::page($pdo, 'main', kind: 'manual', reference: CLAIM_ORDER);
    inventorySame([$absent['schema'], $absent['marker_schema'], $absent['order']['evidence'], $absent['links']],
        ['absent', 'absent', 'historical', []], 'Missing optional metadata preserves access to exact historical evidence');
    $pdo->exec('CREATE TABLE rebecca_account_claim (invalid INT)');
    $pdo->exec('CREATE TABLE admin_manual_rebecca_adoption (invalid INT)');
    $invalid = Review::page($pdo, 'main');
    inventorySame([$invalid['schema'], $invalid['marker_schema'], $invalid['rows']],
        ['incompatible', 'incompatible', []], 'Malformed optional schemas are unavailable');
    $pdo->exec('DROP TABLE rebecca_account_claim, admin_manual_rebecca_adoption');
    $people = claimReviewSeed($pdo, $fixture->origin);
    Adoption::install($pdo);
    $pdo->prepare("INSERT INTO admin_manual_rebecca_adoption VALUES (?,'main','90','fixture',100)")->execute([INVENTORY_STAGED]);
    $base = claimReviewSnapshot($pdo);

    $pdo->sql = [];
    $page = Review::page($pdo, 'main', status: 'review');
    $pageReads = count($pdo->sql);
    inventorySame($pageReads, 10, 'Bounded source and metadata reads for a full state page');
    $tail = Review::page($pdo, 'main', 25, 'review');
    inventorySame([count($page['rows']), $page['more'], count($tail['rows']), $tail['more']], [25, true, 1, false],
        'Bounded deterministically paged state filter');
    inventorySame(array_intersect(array_column($page['rows'], 'reference'), array_column($tail['rows'], 'reference')), [],
        'Second page never repeats a first-page reference');
    $scoped = Review::page($pdo, 'main', account: INVENTORY_BIG_ID);
    inventorySame([$scoped['rows'][0]['evidence'], $scoped['rows'][0]['provider_id'], $scoped['people']['current'], $scoped['people']['debtor']],
        ['verified', INVENTORY_BIG_ID, $people['current'], null], 'Large stable identity and exact current person without a debtor guess');
    $other = Review::page($pdo, 'other', account: INVENTORY_BIG_ID);
    inventorySame([$other['rows'][0]['reference'], $other['rows'][0]['evidence'], $other['rows'][0]['links'], $other['people']],
        ['other-ref', 'unresolved', [], null], 'Identical stable ID in another panel does not expose the main owner');
    foreach (['11' => ['retired', 'retired'], '12' => ['confirmed', 'mismatch'], '900' => ['confirmed', 'owner_absent'],
        '901' => ['review', 'unresolved'], '902' => [null, 'scope_mismatch']] as $id => $expected) {
        $row = Review::page($pdo, 'main', account: (string) $id)['rows'][0];
        inventorySame([$row['state'], $row['evidence']], $expected, 'Explicit claim state by stable ID ' . $id);
        inventorySame($row['links'], [], 'Unverified evidence never links a local owner');
        if ($id === 902) inventorySame([$row['reference'], $row['provider_id'], $row['can_probe']], [null, null, false],
            'Stale binding data stays redacted');
    }
    $attempt = Review::page($pdo, 'main', status: 'attempted')['rows'][0];
    inventorySame([$attempt['reference'], $attempt['evidence'], $attempt['provider_id'], $attempt['attempted_at'], $attempt['can_probe']],
        ['bot-13', 'unresolved', null, '100', false], 'Attempt without stable ID retains timestamp and allows no probe');
    inventorySame(Review::page($pdo, 'main', account: '7')['rows'], [], 'Scope contains no claim for this ID');
    inventorySame(Review::page($pdo, 'main', account: '0007'), ['ok' => false, 'reason' => 'invalid_review'], 'Malformed stable ID rejected');
    $marker = Review::page($pdo, 'main', account: '90')['rows'][0];
    inventorySame([$marker['evidence'], $marker['marker']], ['verified', 'recorded'], 'Marker and claim are separately represented');

    $pdo->sql = [];
    $manual = Review::page($pdo, 'main', kind: 'manual', reference: CLAIM_ORDER);
    $orderReads = count($pdo->sql);
    inventorySame($orderReads, 26, 'Bounded reads include rival bindings, exactly scoped people, metadata and local-order journal');
    inventorySame([$manual['order']['evidence'], $manual['order']['amount'], $manual['order']['paid_at']],
        ['verified', CLAIM_AMOUNT, '123456'], 'Manual order and exact decimal bytes match admitted evidence');
    inventorySame([$manual['order']['ledger'], $manual['review']['order_ledger']], array_fill(0, 2,
        ['basis' => 'active', 'settlement' => 'paid', 'booked' => CLAIM_AMOUNT, 'paid' => CLAIM_AMOUNT, 'outstanding' => '0']),
        'Claim review adds exact manual settlement without further queries');
    inventorySame($manual['people'], ['state' => 'ready', 'current' => $people['current'], 'debtor' => $people['debtor'], 'debtor_conflict' => false],
        'Current and historical people are independently traced');
    inventorySame(array_values($manual['links']), ['rebecca_inventory.php?view=claims&panel=main&claim_id=' . INVENTORY_BIG_ID,
        'manual_sales.php?order=' . CLAIM_ORDER], 'Manual association navigates through exact local identity and order');
    $invoice = Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2');
    inventorySame([$invoice['order']['amount'], $invoice['order']['paid_at'], array_values($invoice['links'])],
        ['0009007199254740993.50', null, ['invoice.php?q=order%3Abot-2']], 'No financial casting or synthesized payment time for invoice');
    inventorySame($invoice['review']['order_ledger'], null, 'Invoice prices do not become manual ledger entries');
    inventorySame(Review::page($pdo, 'main', kind: 'invoice', reference: 'BOT-2')['order'], ['state' => 'absent'],
        'Exact case under case-insensitive legacy collation');
    $historical = Review::page($pdo, 'main', kind: 'invoice', reference: 'old-01');
    inventorySame([$historical['order']['evidence'], $historical['links']], ['historical', []], 'Unresolved local history is not absence');
    inventorySame(array_values($historical['review']['local_links']), ['invoice.php?q=order%3Aold-01'],
        'An exact historical order can link to its local record independently of provider ownership');
    inventorySame(Review::page($pdo, 'other', reference: CLAIM_ORDER)['order'], ['state' => 'scope_mismatch'],
        'Foreign exact order hides amount, reference and local identity');
    inventorySame(Review::page($pdo, 'main', reference: '2000000000000012')['order'], ['state' => 'absent'], 'Exact absent manual order');

    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE admin_manual_subscription SET provider_id='2' WHERE id='" . INVENTORY_LOCAL . "'");
        $rival = Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2');
        inventorySame([$rival['order']['evidence'], $rival['links']], ['mismatch', []],
            'A confirmed invoice cannot attest ownership when an unrelated legacy subscription claims its stable ID');
        $pdo->exec("UPDATE admin_manual_subscription SET provider_id='" . INVENTORY_BIG_ID . "' WHERE id='" . INVENTORY_LOCAL . "'");
        $pdo->exec("UPDATE admin_manual_subscription SET source_invoice='bot-2' WHERE id='" . INVENTORY_LOCAL . "'");
        $conflict = Review::page($pdo, 'main', reference: CLAIM_ORDER);
        inventorySame([$conflict['order']['evidence'], $conflict['links'], $conflict['people'], array_column($conflict['rows'], 'links'),
            $conflict['review']['invoice']], ['mismatch', [], null, [[]], null],
            'A conflicting invoice pointer withholds invoice references while preserving the exact local order');
        $pdo->exec("UPDATE admin_manual_subscription SET provider_id='2' WHERE id='" . INVENTORY_LOCAL . "'");
        $pdo->exec("DELETE FROM rebecca_account_claim WHERE owner_kind='manual' AND owner_id='" . INVENTORY_LOCAL . "'");
        $associated = Review::page($pdo, 'main', reference: CLAIM_ORDER);
        inventorySame([$associated['order']['evidence'], $associated['links']['سفارش ربات'], $associated['people']],
            ['verified', 'invoice.php?q=order%3Abot-2', $manual['people']], 'Exact existing invoice association uses the same manual history');
        $pdo->exec("UPDATE admin_manual_rebecca_adoption SET actor_id='invalid actor' WHERE subscription_id='" . INVENTORY_STAGED . "'");
        $invalidMarker = Review::page($pdo, 'main', account: '90')['rows'][0];
        inventorySame([$invalidMarker['evidence'], $invalidMarker['marker'], $invalidMarker['links']],
            ['mismatch', 'mismatch', []], 'Malformed marker data cannot attest an association');
    } finally {
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE admin_manual_sale SET state='deleted' WHERE id='" . CLAIM_ORDER . "'");
        $retiredOrder = Review::page($pdo, 'main', reference: CLAIM_ORDER);
        inventorySame([$retiredOrder['order']['evidence'], $retiredOrder['order']['amount'], $retiredOrder['links'], $retiredOrder['people']],
            ['retired', CLAIM_AMOUNT, [], $manual['people']], 'Locally retired order retains amount and independently recorded debtor');
    } finally {
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare("INSERT INTO invoice (id_invoice,Service_location,username,Status,user_info)
            VALUES (?, 'ربکای آزمایشی', 'synthetic-legacy', 'active', '{\"panel_user_id\":2}')");
        for ($i = 1; $i <= 251; $i++) $insert->execute(['rival-ledger-' . $i]);
        $overLimit = Review::page($pdo, 'main', account: '2')['rows'][0];
        inventorySame([$overLimit['evidence'], $overLimit['links']], ['local_limit', []], 'Truncated stable-ID corroboration fails closed');
    } finally {
        $pdo->rollBack();
    }
    $pdo->exec('RENAME TABLE invoice TO invoice_fault');
    try {
        $failed = false;
        try {
            Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2');
        } catch (PDOException) {
            $failed = true;
        }
        inventorySame($failed, true, 'An actual failed source read is distinct from absence');
    } finally {
        $pdo->exec('RENAME TABLE invoice_fault TO invoice');
    }

    $pdo->sql = [];
    Review::page($pdo, 'main');
    Review::page($pdo, 'main', reference: CLAIM_ORDER);
    inventorySame(array_filter($pdo->sql, static fn (string $sql): bool => preg_match('/\A(?:SELECT|SHOW)\b/i', trim($sql)) !== 1),
        [], 'Request trace contains only SELECT and metadata reads');
    inventorySame(claimReviewSnapshot($pdo), $base, 'Claims, markers, people, provider configurations and financial source snapshots stay intact');
    inventorySame($fixture->calls(), [], 'All history lookups are provider-silent');
    Inventory::account($pdo, 'main', INVENTORY_BIG_ID);
    inventorySame($fixture->calls(), [['GET', '/main/api/users/by-id/' . INVENTORY_BIG_ID]], 'Explicit provider detail performs one scoped GET');

    $pdo->sql = null;
    foreach (['state page' => [static fn (): array => Review::page($pdo, 'main', status: 'review'), $pageReads],
        'exact manual order' => [static fn (): array => Review::page($pdo, 'main', reference: CLAIM_ORDER), $orderReads]] as $label => [$read, $reads]) {
        $samples = [];
        for ($i = 0; $i < 25; $i++) {
            $start = hrtime(true);
            inventorySame($read()['ok'], true, 'Repeated isolated read');
            if ($i >= 5) $samples[] = (hrtime(true) - $start) / 1000000;
        }
        sort($samples);
        printf("%s reads=%d median=%.3f ms p95=%.3f ms (20 samples)\n", $label, $reads, ($samples[9] + $samples[10]) / 2, $samples[18]);
    }
    echo "PLAT-032 native admitted claim schema, exact historical reconciliation, read-only isolation and failure states passed.\n";
} finally {
    $fixture->stop();
}
