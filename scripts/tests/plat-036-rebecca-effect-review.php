<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Reporting\ManualSubscriptionRename;
use Faoxima\Admin\Reporting\RebeccaClaimReview as Review;
use Faoxima\Admin\Reporting\RebeccaInventory as Inventory;
use Faoxima\Admin\Reporting\RebeccaInventoryAdoption as Adoption;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Services\Renewal\ReservationStore;

require_once __DIR__ . '/plat-032-rebecca-claim-review.php';

const EFFECT_HISTORICAL_ORDER = '20000000000000aa';
const EFFECT_HISTORICAL_SUB = '10000000000000aa';
const EFFECT_HISTORICAL_ID = '9223372036854775807';
const EFFECT_PRIVATE = 'synthetic-private-evidence';

function effectReviewSeed(PDO $pdo, array $people): void
{
    inventorySame(ReservationStore::ensureSchema($pdo), true, 'Install actual renewal schema outside the request');
    ManualSubscriptionRename::install($pdo);
    $pdo->exec(Schema::tableDdl());
    $pdo->exec("CREATE TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_invoice VARCHAR(200), id_user VARCHAR(500),
        status VARCHAR(1000), panel_user_id VARCHAR(20), KEY idx_cancel_invoice (id_invoice,id)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(500), username VARCHAR(1000),
        type VARCHAR(1000), status VARCHAR(200), value VARCHAR(1000)) ENGINE=InnoDB");
    $pdo->prepare("INSERT INTO admin_manual_subscription (id, panel_code, panel_name, username, provider_id, created_at)
        VALUES (?,'main','ربکای آزمایشی','historical-local',?,100)")->execute([EFFECT_HISTORICAL_SUB, EFFECT_HISTORICAL_ID]);
    $pdo->prepare("INSERT INTO admin_manual_sale (id,subscription_id,order_kind,admin_id,panel_code,panel_name,username,
        gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at)
        VALUES (?,?,'sale','101','main','ربکای آزمایشی','historical-local',1,30,?,1,'delivered',100,102,105)")
        ->execute([EFFECT_HISTORICAL_ORDER, EFFECT_HISTORICAL_SUB, CLAIM_AMOUNT]);
    ManualSalesPeople::linkSubscription($pdo, EFFECT_HISTORICAL_SUB, $people['current'], 'fixture');
    ManualSalesPeople::linkOrderDebtor($pdo, EFFECT_HISTORICAL_ORDER, EFFECT_HISTORICAL_SUB, $people['debtor'], 'fixture');
    $pdo->prepare("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
        VALUES (?,1,'fixture',101,'reversed',-500,?),(?,2,'fixture',105,'received',9223372036854775807,?)")
        ->execute([EFFECT_HISTORICAL_ORDER, EFFECT_PRIVATE, EFFECT_HISTORICAL_ORDER, EFFECT_PRIVATE]);
    $pdo->prepare("UPDATE admin_manual_sale SET order_kind='renew',state='review' WHERE id=?")->execute([CLAIM_ORDER]);
    $pdo->prepare("INSERT INTO admin_manual_subscription_rename (id,subscription_id,actor_id,panel_id,panel_code,panel_name,
        binding,provider_id,old_name,new_name,state,outcome,updated_by,created_at,updated_at)
        VALUES (?,?,'fixture','1','main','ربکای آزمایشی',?,?,'alpha-manual',?,'review','uncertain','fixture',100,104)")
        ->execute([str_repeat('f', 32), INVENTORY_LOCAL, $people['binding'], INVENTORY_BIG_ID, EFFECT_PRIVATE]);
    $journal = $pdo->prepare("INSERT INTO renewal_operation (op_id,source,ref,service_key,username,name_panel,id_invoice,state,stage,
        target_state,finalize_state,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?, 'planned', ?,?,100,110)");
    $manualTarget = json_encode(['_rebecca_provider_id' => INVENTORY_BIG_ID, 'private' => EFFECT_PRIVATE], JSON_THROW_ON_ERROR);
    $invoiceProof = ['invoice' => 'bot-2', 'actor' => '1010', 'binding' => $people['binding'], 'id' => '2'];
    $invoiceTarget = json_encode(['_rebecca_provider_id' => '2', '_rebecca' => $invoiceProof, 'private' => EFFECT_PRIVATE], JSON_THROW_ON_ERROR);
    $subKey = ReservationStore::serviceKey(INVENTORY_LOCAL, '', '');
    $invoiceKey = ReservationStore::serviceKey('bot-2', '', '');
    foreach ([
        [CLAIM_ORDER, ManualSaleProvisioning::SOURCE, CLAIM_ORDER, $subKey, 'alpha-manual', 'ربکای آزمایشی', null, 'uncertain', $manualTarget, null],
        ['different-op-same-ref', 'wallet', CLAIM_ORDER, $subKey, 'alpha-manual', 'ربکای آزمایشی', null, 'uncertain', $manualTarget, null],
        ['different-panel-same-ref', ManualSaleProvisioning::SOURCE, CLAIM_ORDER, $subKey, 'alpha-manual', 'موقعیت مستقل', null, 'uncertain', $manualTarget, null],
        ['different-service-same-ref', ManualSaleProvisioning::SOURCE, CLAIM_ORDER, 'inv:10000000000000ff', 'alpha-manual', 'ربکای آزمایشی', null, 'uncertain', $manualTarget, null],
        ['paid-invoice-2', 'payment', 'synthetic-payment-2', $invoiceKey, 'beta-bot', 'ربکای آزمایشی', 'bot-2', 'verified', $invoiceTarget, 'pending'],
        [hash('sha256', 'rebecca-payment|synthetic-paid-2|bot-2'), 'payment', 'synthetic-paid-2', $invoiceKey, 'beta-bot',
            'ربکای آزمایشی', 'bot-2', 'verified', $invoiceTarget, 'completed'],
        ['other-invoice-key', 'wallet', 'bot-2', $invoiceKey, 'beta-bot', 'ربکای آزمایشی', 'bot-12', 'uncertain', $invoiceTarget, null],
    ] as $row) $journal->execute($row);
    $pdo->prepare("INSERT INTO queued_renewal (id_user,username,name_panel,code_panel,code_product,new_limit_gb,time_day,price,id_invoice,status,created_at,fulfillment)
        VALUES ('1010','beta-bot','ربکای آزمایشی','main','fixture','2','30','50','bot-2','pending','100',?)")->execute([$invoiceTarget]);
    $pdo->prepare("INSERT INTO payment_fulfillment (id_order,operation_type,state,target_state,created_at,updated_at)
        VALUES ('synthetic-payment-2','getextenduser','manual_review',?,100,105),
            ('synthetic-paid-2','getextenduser','completed',?,100,105)")->execute([$invoiceTarget, $invoiceTarget]);
    $pdo->exec("INSERT INTO cancel_service (id_invoice,id_user,status,panel_user_id) VALUES
        ('bot-2','1010','waiting','2'),('bot-2','unrelated','waiting','2')");
    $pdo->prepare("INSERT INTO service_other (id_user,username,type,status,value) VALUES
        ('1010','old-alias','subscription_rotate','review',?),('1010','beta-bot','subscription_rotate','review','{}'),
        ('other-actor','beta-bot','subscription_rotate','review',?)")->execute([$invoiceTarget, $invoiceTarget]);
    $notifications = ['rebecca_archive' => ['identity' => $invoiceProof, 'status' => 'removebyadmin', 'refund' => null],
        'automatic_cleanup' => ['scope' => hash('sha256', serialize(['bot-2', '1010', 'beta-bot', 'ربکای آزمایشی', 0, 0])),
            '_rebecca' => $invoiceProof, 'status' => 'removeTime', 'token' => EFFECT_PRIVATE]];
    $pdo->prepare("UPDATE invoice SET notifctions=? WHERE id_invoice='bot-2'")->execute([json_encode($notifications, JSON_THROW_ON_ERROR)]);
}

function effectReviewSnapshot(PDO $pdo): array
{
    $snapshot = claimReviewSnapshot($pdo);
    foreach (['renewal_operation', 'renewal_lock', 'queued_renewal', 'admin_manual_subscription_rename', 'admin_manual_sale_payment',
        'payment_fulfillment', 'cancel_service', 'service_other'] as $table) {
        $snapshot[$table] = serialize($pdo->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC));
    }
    return $snapshot;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;
require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$provider = new Core041RebeccaFixture();
try {
    $provider->set(inventoryRoutes());
    $pdo = inventoryDb();
    inventorySeed($pdo, $provider->origin);
    $people = claimReviewSeed($pdo, $provider->origin);
    Adoption::install($pdo);
    effectReviewSeed($pdo, $people);
    $base = effectReviewSnapshot($pdo);
    $pdo->sql = [];
    $order = Review::page($pdo, 'main', reference: CLAIM_ORDER);
    $manualReads = count($pdo->sql);
    inventorySame([$order['order']['evidence'], $order['review']['effects']['order_renewal']['counts'], $order['review']['effects']['renewal']['counts'],
        $order['review']['effects']['rename']['counts'], $order['review']['effects']['manual_order']['counts']],
        ['verified', ['pending' => 1], ['pending' => 1], ['pending' => 1], ['pending' => 1]], 'Distinct exact operation and open service evidence');
    $pdo->sql = [];
    $invoice = Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2');
    $invoiceReads = count($pdo->sql);
    foreach (['renewal', 'queue', 'payment', 'refund', 'service', 'archive', 'cleanup'] as $source) {
        inventorySame($invoice['review']['effects'][$source]['counts'], ['pending' => 1], 'Exact owned invoice ' . $source);
    }
    inventorySame($invoice['review']['effects']['paid_renewal']['counts'], ['observed' => 1],
        'Completed payment and exact verified paid renewal agree independently');
    inventorySame([$manualReads <= 30, $invoiceReads <= 24], [true, true], 'Bounded exact lookup query costs');
    $history = Review::page($pdo, 'main', reference: EFFECT_HISTORICAL_ORDER);
    inventorySame([$history['order']['evidence'], $history['order']['amount'], $history['order']['paid_at'], $history['people']['current'],
        $history['people']['debtor'], $history['review']['effects']['manual_payment']['counts']],
        ['historical', CLAIM_AMOUNT, '105', $people['current'], $people['debtor'], ['received' => 1, 'reversed' => 1]],
        'Historical amount, payment records and independent people survive absence of claim');
    inventorySame([$history['review']['order_ledger']['paid'], $history['review']['order_ledger']['outstanding'], $invoice['review']['order_ledger']],
        [CLAIM_AMOUNT, '0', null], 'Exact local financial evidence and bot effect review remain independently scoped');
    $localAccount = Review::page($pdo, 'main', account: EFFECT_HISTORICAL_ID);
    inventorySame([$localAccount['rows'], $localAccount['review']['state'], $localAccount['review']['provider_id'],
        array_column($localAccount['review']['orders']['rows'], 'reference')],
        [[], 'observed', EFFECT_HISTORICAL_ID, [EFFECT_HISTORICAL_ORDER]], 'Stable ID without a claim links bounded exact local order history');
    inventorySame(Review::page($pdo, 'other', account: EFFECT_HISTORICAL_ID)['review']['state'], 'absent', 'Same exact ID cannot cross panel boundaries');
    inventorySame(Review::page($pdo, 'other', reference: EFFECT_HISTORICAL_ORDER)['review'], null, 'Foreign historical order has no effects');
    inventorySame(Review::page($pdo, 'main', account: '4')['review']['state'], 'conflict', 'Conflicting local records never open an order');
    inventorySame(str_contains(json_encode([$order, $invoice, $history, $localAccount], JSON_THROW_ON_ERROR), EFFECT_PRIVATE), false,
        'No target, notification, payment reason or rename alias leaks');
    inventorySame(array_values(array_filter($pdo->sql, static fn (string $sql): bool => !preg_match('/\A(?:SELECT|SHOW)\b/i', trim($sql)))),
        [], 'Review queries never write, acquire locks or invoke DDL');
    inventorySame(effectReviewSnapshot($pdo), $base, 'No changes to people, identity, financial or effect rows after read');
    inventorySame($provider->calls(), [], 'All review surfaces are provider silent');

    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO invoice (id_invoice,Service_location,username,Status,bottype,price_product)
            VALUES ('history.36','ربکای آزمایشی','old-alias','active','normal','42')");
        $dotted = Review::page($pdo, 'main', kind: 'invoice', reference: 'history.36');
        inventorySame([$dotted['order']['amount'], $dotted['review']['local_links']], ['42', []],
            'The exact local view supports a dotted historical reference without emitting a fallback text-search link');
        $pdo->exec('SAVEPOINT missing_subscription');
        $pdo->prepare("DELETE FROM admin_manual_subscription WHERE id=?")->execute([EFFECT_HISTORICAL_SUB]);
        $orphan = Review::page($pdo, 'main', reference: EFFECT_HISTORICAL_ORDER);
        inventorySame([$orphan['order']['amount'], $orphan['people']['current'], $orphan['people']['debtor'], $orphan['review']['local_links']],
            [CLAIM_AMOUNT, null, $people['debtor'], []], 'Missing subscription preserves the recorded debtor and omits the unavailable legacy order route');
        inventorySame($orphan['review']['order_ledger'], $history['review']['order_ledger'], 'Orphan financial evidence survives without inferring an owner');
        $pdo->exec('ROLLBACK TO SAVEPOINT missing_subscription');
        $pdo->prepare("UPDATE rebecca_account_claim SET alias='different-alias', username='different-alias' WHERE owner_id=?")
            ->execute([INVENTORY_LOCAL]);
        $alias = Review::page($pdo, 'main', account: INVENTORY_BIG_ID);
        inventorySame([$alias['review']['state'], $alias['review']['orders'], $alias['people']], ['conflict', null, null],
            'A claim with a mismatched persisted alias cannot open local ownership routes');
        $pdo->prepare("UPDATE rebecca_account_claim SET alias='alpha-manual', username='alpha-manual' WHERE owner_id=?")
            ->execute([INVENTORY_LOCAL]);
        $pdo->prepare("UPDATE renewal_operation SET op_id='similar-reference' WHERE op_id=?")->execute([CLAIM_ORDER]);
        $unrelated = Review::page($pdo, 'main', reference: CLAIM_ORDER)['review']['effects'];
        inventorySame([$unrelated['order_renewal']['state'], $unrelated['renewal']['state']], ['absent', 'pending'],
            'Bare reference cannot be attached to a manual order, even while same service has a pending effect');
        $pdo->prepare("UPDATE renewal_operation SET op_id=?, name_panel='موقعیت مستقل' WHERE op_id='similar-reference'")->execute([CLAIM_ORDER]);
        inventorySame(Review::page($pdo, 'main', reference: CLAIM_ORDER)['review']['effects']['order_renewal']['state'], 'conflict',
            'Exact operation key with conflicting panel is red flagged');
        $pdo->exec("UPDATE payment_fulfillment SET target_state=JSON_SET(target_state,'$._rebecca.actor','wrong-actor')");
        $pdo->exec("UPDATE admin_manual_subscription_rename SET provider_id='2'");
        inventorySame(Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2')['review']['effects']['payment']['state'], 'conflict', 'Wrong payment actor never becomes observed');
        inventorySame(Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2')['review']['effects']['paid_renewal']['state'], 'conflict', 'Completed payment with the wrong actor never becomes observed');
        inventorySame(Review::page($pdo, 'main', reference: CLAIM_ORDER)['review']['effects']['rename']['state'], 'conflict', 'Wrong rename identity never becomes observed');
        $pdo->prepare("UPDATE admin_manual_order_debtor SET subscription_id=? WHERE order_id=?")->execute([INVENTORY_LOCAL, EFFECT_HISTORICAL_ORDER]);
        $mismatch = Review::page($pdo, 'main', reference: EFFECT_HISTORICAL_ORDER)['people'];
        inventorySame([$mismatch['current'], $mismatch['debtor'], $mismatch['debtor_conflict']], [$people['current'], null, true],
            'A reassigned or mismatched debtor reference never selects another order');
    } finally {
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare("INSERT INTO admin_manual_sale (id,subscription_id,admin_id,panel_code,panel_name,username,
            gigabytes,days,amount,ip_limit,state,created_at) VALUES (?,?,'101','main','ربکای آزمایشی','historical-local',1,30,42,1,'review',?)");
        for ($i = 1; $i <= 12; $i++) $insert->execute([sprintf('300000000000%04x', $i), EFFECT_HISTORICAL_SUB, 200 + $i]);
        $bounded = Review::page($pdo, 'main', account: EFFECT_HISTORICAL_ID)['review'];
        inventorySame([count($bounded['orders']['rows']), $bounded['orders']['more'], $bounded['orders']['rows'][0]['reference'],
            $bounded['effects']['manual_order']['counts'], $bounded['effects']['manual_order']['more']],
            [8, true, '300000000000000c', ['pending' => 8], true], 'Bounded source order preview and journal counts under fan-out');
        $insert->execute(['A00000000000000D', EFFECT_HISTORICAL_SUB, 900]);
        $first = Review::page($pdo, 'main', account: EFFECT_HISTORICAL_ID)['review']['orders'];
        $tail = Review::page($pdo, 'main', account: EFFECT_HISTORICAL_ID, orderOffset: 8)['review']['orders'];
        inventorySame($first, $bounded['orders'], 'A malformed legacy reference cannot occupy the valid page window');
        inventorySame([array_column($tail['rows'], 'reference'), $tail['more']],
            [['3000000000000004', '3000000000000003', '3000000000000002', '3000000000000001', EFFECT_HISTORICAL_ORDER], false],
            'Continuation keeps exact local order IDs with no overlap');
        inventorySame(Review::page($pdo, 'main', orderOffset: 8), ['ok' => false, 'reason' => 'invalid_review'],
            'An order continuation requires a bound account context');
    } finally {
        $pdo->rollBack();
    }
    inventorySame(effectReviewSnapshot($pdo), $base, 'Negative fixture controls rolled back');
    $pdo->exec('ALTER TABLE renewal_operation DROP COLUMN finalize_state');
    $pdo->exec('DROP TABLE payment_fulfillment');
    inventorySame(Review::page($pdo, 'main', reference: CLAIM_ORDER)['review']['effects']['order_renewal']['state'], 'unverified', 'Partial schema suppresses exact journal');
    inventorySame(Review::page($pdo, 'main', kind: 'invoice', reference: 'bot-2')['review']['effects']['payment']['state'], 'unverified', 'Absent schema cannot be confused with empty evidence');
    inventorySame($provider->calls(), [], 'Negative reviews remain provider silent');
    Inventory::account($pdo, 'main', INVENTORY_BIG_ID);
    inventorySame($provider->calls(), [['GET', '/main/api/users/by-id/' . INVENTORY_BIG_ID]], 'Explicit provider action performs a single scoped GET');
    printf("PLAT-036 native passed php=%s db=%s manual_reads=%d invoice_reads=%d manual_json=%d invoice_json=%d\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $manualReads, $invoiceReads,
        strlen(json_encode($order, JSON_THROW_ON_ERROR)), strlen(json_encode($invoice, JSON_THROW_ON_ERROR)));
} finally {
    $provider->stop();
}
