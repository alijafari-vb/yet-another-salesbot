<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSaleProvisioning as Provisioning;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

require_once __DIR__ . '/core-046-rebecca-extension-status.php';

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_plat_035_manual_historical_recovery(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn) === 1,
    'Use a fresh disposable loopback recovery schema.');
$pdo = new Core044Db($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$provider = new ManagePanel();
$GLOBALS['setting'] = ['panel_curl_timeout' => 3];

if (($argv[1] ?? '') === '--verify') {
    $pdo->denyDdl = true;
    $result = Provisioning::verify($pdo, $provider, $argv[2]);
    echo json_encode([$result['state'], (string) $result['amount']], JSON_THROW_ON_ERROR);
    return;
}

$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $pdo->exec('ALTER TABLE marzban_panel ADD shop_features TEXT');
    RebeccaAccountClaims::install($pdo);
    People::install($pdo);
    $owner = People::createPerson($pdo, 'Synthetic subscription owner');
    $debtor = People::createPerson($pdo, 'Synthetic historical debtor');
    $pdo->denyDdl = true;
    $unsigned = '18446744073709551615';
    $above = '9223372036854775808';
    $signed = '9223372036854775807';
    $stored = $pdo->prepare('UPDATE admin_manual_sale SET amount=?, paid_requested=?, paid_at=? WHERE id=?');
    $claim = $pdo->prepare("SELECT * FROM rebecca_account_claim WHERE owner_kind='manual' AND owner_id=?");
    $claimState = static function (string $id) use ($claim): array {
        $claim->execute([$id]);
        return $claim->fetch(PDO::FETCH_ASSOC);
    };
    $finance = static fn (): array => [$pdo->query('SELECT * FROM wallet_ledger')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM Payment_report')->fetchAll(PDO::FETCH_ASSOC), $pdo->query('SELECT id,Balance FROM user ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
    $originalFinance = $finance();

    $openSale = static function (string $order, string $name, int $account) use ($pdo, $provider, $fixture): array {
        $draft = ['id' => $order, 'panel' => 'r1', 'username' => $name, 'volume' => 2, 'days' => 15, 'price' => 123, 'paid' => true];
        $path = '/api/users/by-id/' . $account;
        $fixture->set(array_replace(core044FixtureRoutes($name, $account), [$path => [503, '{}']]));
        $fixture->clearCalls();
        core043Check(Provisioning::submit($pdo, $provider, '101', $draft)['state'] === 'review', 'Failed readback retains original order.');
        $writes = core043Writes($fixture);
        core043Check(count($writes) === 1 && $writes[0][0] === 'POST' && ManualSales::history($pdo, $order) === [],
            'Exactly one authenticated create before interrupted observation, no receipt.');
        $wire = json_decode($writes[0][2], true, flags: JSON_THROW_ON_ERROR);
        return [$path, ['id' => $account, 'username' => $name, 'status' => 'active', 'expire' => $wire['expire'],
            'data_limit' => $wire['data_limit'], 'used_traffic' => 0, 'subscription_url' => '/fake/' . $name]];
    };

    $order = '3500000000000001';
    $account = 9007199254740993;
    [$path, $live] = $openSale($order, 'interrupted-sale', $account);
    $stored->execute([$unsigned, 1, null, $order]);
    $originalOrder = ManualSales::find($pdo, $order);
    $originalClaim = $claimState($order);
    $originalSub = ManualSales::subscription($pdo, $order);
    $fixture->set([$path => core044Json(200, $live)]);
    $fixture->clearCalls();
    if (in_array('--baseline', $argv, true)) {
        core043Check(Provisioning::verify($pdo, $provider, $order)['state'] === 'review'
            && $fixture->calls() === [['GET', $path]] && $claimState($order)['state'] === 'confirmed'
            && ManualSales::history($pdo, $order) === [], 'Baseline projects successful account evidence before the receipt boundary refuses.');
        echo "PLAT-035 baseline: one authenticated provider GET and a confirmed claim before rejecting the unrepresentable receipt.\n";
        return;
    }
    $times = [];
    for ($i = 0; $i < 25; ++$i) {
        $start = hrtime(true);
        core043Check(Provisioning::verify($pdo, $provider, $order) === $originalOrder, 'Unrepresentable paid recovery stays in original review.');
        if ($i >= 5) $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    core043Check($fixture->calls() === [] && $originalClaim === $claimState($order)
        && $originalSub === ManualSales::subscription($pdo, $order) && ManualSales::history($pdo, $order) === [],
        'No provider or local identity/receipt projection before amount validation.');
    printf("PLAT-035 paid recovery refusal median=%.3f ms p95=%.3f ms (20 samples) and zero HTTP.\n", ($times[9] + $times[10]) / 2, $times[18]);

    $invalidDraft = ['id' => '3500000000000009', 'panel' => 'r1', 'username' => 'malformed-price',
        'volume' => 2, 'days' => 15, 'price' => 12.5, 'paid' => false];
    try {
        Provisioning::submit($pdo, $provider, '101', $invalidDraft);
        throw new RuntimeException('Invalid stored-draft amount accepted.');
    } catch (InvalidArgumentException $expected) {
        core043Check($fixture->calls() === [] && ManualSales::find($pdo, $invalidDraft['id']) === null, 'Draft rejected before provider or local order.');
    }

    $stored->execute([$signed, 1, null, $order]);
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO rebecca_account_claim_fixture');
    $pdo->denyDdl = true;
    try {
        core043Check(Provisioning::verify($pdo, $provider, $order)['state'] === 'review' && $fixture->calls() === [],
            'Withdrawing a required staged claim cannot fall back to an alias read.');
    } finally {
        $pdo->denyDdl = false;
        $pdo->exec('RENAME TABLE rebecca_account_claim_fixture TO rebecca_account_claim');
        $pdo->denyDdl = true;
    }
    $fixture->set([$path => core044Json(200, array_replace($live, ['id' => $account + 1]))]);
    core043Check(Provisioning::verify($pdo, $provider, $order)['state'] === 'review' && ManualSales::history($pdo, $order) === [],
        'Same alias and a different stable ID cannot deliver.');
    $fixture->clearCalls();
    $fixture->set([$path => core044Json(200, $live)]);
    $result = Provisioning::verify($pdo, $provider, $order);
    core043Check($result['state'] === 'delivered' && (string) $result['amount'] === $signed
        && (string) ManualSales::history($pdo, $order)[0]['amount'] === $signed
        && Provisioning::verify($pdo, $provider, $order) === $result && $fixture->calls() === [['GET', $path]]
        && count(ManualSales::history($pdo, $order)) === 1, 'Same-ID signed maximum recovery and replay have one receipt without a repeated write.');
    $receiptAtDelivery = ManualSales::history($pdo, $order);
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO rebecca_account_claim_fixture');
    $pdo->denyDdl = true;
    $fixture->clearCalls();
    try {
        Provisioning::deliverySnapshot($pdo, $provider, $order);
        throw new RuntimeException('An unavailable claim cannot use the saved credential.');
    } catch (InvalidArgumentException $expected) {
        core043Check($fixture->calls() === [] && ManualSales::history($pdo, $order) === $receiptAtDelivery
            && ManualSales::find($pdo, $order) === $result, 'Delivery keeps a previously claim-bound order and receipt when its installed claim is unavailable.');
    } finally {
        $pdo->denyDdl = false;
        $pdo->exec('RENAME TABLE rebecca_account_claim_fixture TO rebecca_account_claim');
        $pdo->denyDdl = true;
    }
    People::linkSubscription($pdo, $order, $owner, '101');
    People::linkOrderDebtor($pdo, $order, $order, $debtor, '102');
    core043Check(People::dossier($pdo, $debtor)['active']['paid'] === $signed
        && People::dossier($pdo, $owner)['active']['paid'] === '0', 'Debtor and subscription owner remain independent.');

    foreach ([['3500000000000002', 'already-paid', 1, 1234567], ['3500000000000003', 'unpaid-history', 0, null]] as $i => [$id, $name, $requestPaid, $paidAt]) {
        [$route, $snapshot] = $openSale($id, $name, $account + $i + 2);
        $stored->execute([$unsigned, $requestPaid, $paidAt, $id]);
        $fixture->clearCalls();
        $fixture->set([$route => core044Json(200, $snapshot)]);
        $result = Provisioning::verify($pdo, $provider, $id);
        core043Check($result['state'] === 'delivered' && (string) $result['amount'] === $unsigned && $result['paid_at'] === $paidAt
            && $result['payment_revision'] === 0 && ManualSales::history($pdo, $id) === [] && $fixture->calls() === [['GET', $route]],
            'Historical amount remains exact and prior paid or unpaid state does not create a receipt.');
    }

    // Change the persisted amount while a real known-ID read is in flight.
    $race = '3500000000000004';
    [$route, $live] = $openSale($race, 'stale-finance', $account + 4);
    $fixture->clearCalls();
    $fixture->set([$route => [200, core044Json(200, $live)[1], 1200000]]);
    $worker = proc_open([PHP_BINARY, __FILE__, '--verify', $race],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $pipes);
    core043Check(is_resource($worker), 'Start independent recovery process.');
    try {
        for ($i = 0; $i < 80 && $fixture->calls() === []; ++$i) usleep(10000);
        core043Check($fixture->calls() === [['GET', $route]], 'Exact provider observation starts before the synthetic concurrent change.');
        $stored->execute([$above, 1, null, $race]);
        $workerResult = stream_get_contents($pipes[1]);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($worker);
    }
    core043Check($exit === 0 && json_decode($workerResult, true, flags: JSON_THROW_ON_ERROR) === ['review', $above]
        && ManualSales::history($pdo, $race) === [] && ManualSales::subscription($pdo, $race)['provider_id'] === null,
        'Locked post-observation guard prevents local delivery and receipt after concurrent amount drift.');

    $renew = '3500000000000005';
    $invoice = core045Seed($pdo, $panel, $fixture, 'historical-renewal', 'renewed-fixture', $account + 5);
    $route = '/api/users/by-id/' . ($account + 5);
    $live = core046Live($invoice, $account + 5, ['used_traffic' => 0]);
    $fixture->set([$route => core044Json(200, $live), 'PUT ' . $route => [200, '{}']]);
    $draft = ['id' => $renew, 'target' => 'invoice:historical-renewal', 'volume' => 2, 'days' => 15, 'price' => 123, 'paid' => true];
    core043Check(Provisioning::submit($pdo, $provider, '101', $draft)['state'] === 'review' && count(core043Writes($fixture)) === 1,
        'Original linked manual renewal leaves one interrupted mutation.');
    $journal = ReservationStore::opFind($pdo, $renew);
    core043Check(ReservationStore::opStage($journal) === 'modify_sent', 'Keep original stable renewal journal.');
    $target = json_decode($journal['target_state'], true, flags: JSON_THROW_ON_ERROR);
    $fixture->clearCalls();
    $fixture->set([$route => core044Json(200, array_replace($live, ['data_limit' => $target['data_limit'], 'expire' => $target['expire'],
        'subscription_url' => '/fake/renewed-fixture-rotated']))]);
    $stored->execute([$above, 1, null, $renew]);
    core043Check(Provisioning::verify($pdo, $provider, $renew)['state'] === 'review' && $fixture->calls() === []
        && ReservationStore::opFind($pdo, $renew) === $journal && ManualSales::history($pdo, $renew) === [],
        'Legacy out-of-range renewal performs no readback, journal projection or receipt.');
    $stored->execute(['123', 1, null, $renew]);
    $result = Provisioning::verify($pdo, $provider, $renew);
    core043Check($result['state'] === 'delivered' && ReservationStore::opStage(ReservationStore::opFind($pdo, $renew)) === 'reconciled'
        && count(ManualSales::history($pdo, $renew)) === 1 && (string) ManualSales::history($pdo, $renew)[0]['amount'] === '123'
        && ManualSales::subscription($pdo, $result['subscription_id'])['link'] === $fixture->origin . '/fake/renewed-fixture-rotated'
        && Provisioning::verify($pdo, $provider, $renew) === $result && core043Writes($fixture) === [] && $finance() === $originalFinance,
        'Valid same-ID renewal with rotated credential reuses the original journal without provider mutation or wallet effects.');
    $missingJournal = '3500000000000006';
    $pdo->prepare("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,paid_requested,created_at,order_kind,evidence)
        SELECT ?,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,'review',1,created_at,order_kind,evidence
        FROM admin_manual_sale WHERE id=?")->execute([$missingJournal, $renew]);
    $fixture->clearCalls();
    $unresolved = Provisioning::verify($pdo, $provider, $missingJournal);
    core043Check($unresolved['state'] === 'review' && str_contains(Provisioning::reviewMessage($unresolved), 'سابقهٔ اجرای تمدید')
        && (string) $unresolved['amount'] === '123' && ManualSales::history($pdo, $missingJournal) === [] && $fixture->calls() === [],
        'An absent journal leaves the original amount and identity under review without guessing failure or probing a provider.');
    printf("PLAT-035 native PHP %s / %s: historical paid/unpaid preservation, strict amount and identity, one receipt and no duplicate provider mutation.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
} finally {
    $fixture->stop();
}
