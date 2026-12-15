<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Handlers {
    function sendmessage(...$message): array
    {
        $GLOBALS['core049Telegram'][] = $message;
        return ['ok' => true];
    }

    function Editmessagetext(...$message): array
    {
        $GLOBALS['core049Telegram'][] = $message;
        return ['ok' => true];
    }
}

namespace {

use Faoxima\Admin\Web\Pages\SubscriptionsPage;
use Faoxima\Api\Handlers\ServiceHandler;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Payments\Fulfillment\Schema as PaymentSchema;
use Faoxima\Payments\Fulfillment\WalletSchema;
use Faoxima\Services\Fulfillment\Renewal;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Telegram\Handlers\ServiceDetail;

require_once __DIR__ . '/core-046-rebecca-upstream-recovery.php';

function core049Payment(PDO $pdo, array $invoice, string $ref): array
{
    $quote = [
        'invoice_id' => $invoice['id_invoice'], 'id_order' => 'quote-' . $ref,
        'code_product' => 'removed-plan', 'volumebuy' => 1, 'Service_time' => 30,
    ];
    $pdo->prepare("INSERT INTO service_other (id_user,username,value,type,time,price,status)
        VALUES ('101',?,?,'extend_user','fixture','1300','unpaid')")->execute([$invoice['username'], json_encode($quote, JSON_THROW_ON_ERROR)]);
    $context = core046Payment($pdo, $ref, str_repeat('b', 32), $invoice, 'getextenduser', $quote['id_order']);
    $pdo->prepare("UPDATE checkout_order SET status='awaiting_payment', payment_order_id=? WHERE settle_order_id=?")->execute([$ref, $ref]);
    return $context;
}

function core049Uncertain(PDO $pdo, array $invoice, array $context, int $id): array
{
    $proof = ['invoice' => $invoice['id_invoice'], 'actor' => '101', 'binding' => str_repeat('a', 64), 'id' => (string) $id];
    $before = ['expire' => 2100000000, '_rebecca' => $proof];
    $target = ['expire' => 2101000000, '_rebecca' => $proof];
    $pdo->prepare("UPDATE payment_fulfillment SET state='reconciling', before_state=?, target_state=? WHERE id_order=?")
        ->execute([json_encode($before), json_encode($target), $context['payment']['order_id']]);
    $context['fulfillment'] = ['phase' => 'reconcile', 'before' => $before, 'target' => $target] + $context['fulfillment'];
    return $context;
}

function core049Telegram(PDO $pdo, ManagePanel $provider, array $invoice, string $actor = '101'): array
{
    $GLOBALS['core049Telegram'] = [];
    $state = array_combine($keys = ['active', 'limited', 'disabled', 'expired', 'on_hold', 'Unknown', 'PendingFirstConnection',
        'Unlimited', 'Notconsumed', 'month', 'day', 'hour', 'min', 'backlist', 'linksub', 'config', 'removeservice'], $keys);
    $language = ['users' => ['stateus' => $state, 'extend' => ['title' => 'renew'], 'changelink' => ['btntitle' => 'rotate'],
        'Extra_volume' => ['sellextra' => 'traffic'], 'Extra_time' => ['title' => 'time']],
        'Admin' => ['transfor' => ['title' => 'transfer'], 'change-location' => ['title' => 'move']]];
    $input = ['ManagePanel' => $provider, 'datain' => 'quickview_' . $invoice['id_invoice'],
        'dataget' => ['quickview', $invoice['id_invoice']], 'from_id' => $actor, 'pdo' => $pdo, 'message_id' => 1,
        'telegramRoute' => 'service_detail', 'textbotlang' => $language, 'user' => ['step' => 'home'],
        'setting' => ['statusnamecustom' => 'onnamecustom']];
    $route = new ReflectionMethod(ServiceDetail::class, 'handle');
    $parameters = [];
    foreach ($route->getParameters() as $parameter) {
        $name = $parameter->getName();
        $input[$name] ??= null;
        $parameters[] =& $input[$name];
    }
    $route->invokeArgs(null, $parameters);
    return $GLOBALS['core049Telegram'];
}

$mode = $argv[1] ?? '';
core043Check(PHP_SAPI === 'cli' && in_array($mode, ['', '--benchmark-base', '--benchmark-candidate'], true)
    && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_049_rebecca_paid_presentation;charset=utf8mb4\z/',
        $dsn = (string) getenv('FAOXIMA_TEST_DSN')) === 1, 'Use the exact isolated CORE-049 loopback database.');
$pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $pdo->exec("ALTER TABLE user ADD username VARCHAR(40), ADD step VARCHAR(32) DEFAULT 'home', ADD Processing_value_four VARCHAR(64)");
    $pdo->exec("ALTER TABLE invoice ADD note VARCHAR(40)");
    $pdo->exec("ALTER TABLE marzban_panel ADD inboundid VARCHAR(64) DEFAULT 'fixture', ADD status_extend VARCHAR(24) DEFAULT 'off_extend',
        ADD changeloc VARCHAR(24) DEFAULT 'offchangeloc'");
    $pdo->exec("CREATE TABLE setting (id INT PRIMARY KEY, panel_curl_timeout INT DEFAULT 5)");
    $pdo->exec("INSERT INTO setting (id) VALUES (1)");
    $pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value TEXT)");
    $pdo->exec('DROP TABLE wallet_ledger');
    $pdo->exec(WalletSchema::walletDefinition()['table']);
    $pdo->exec("UPDATE marzban_panel SET sublink='onsublink', config='onconfig'");
    $pdo->exec("ALTER TABLE product ADD id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, ADD Location VARCHAR(64), ADD agent VARCHAR(64)");
    $pdo->exec("ALTER TABLE Payment_report ADD price INT DEFAULT 1300, ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT");
    core043Check(PaymentSchema::ensureSchema($pdo), 'Install the payment journal and report index before paid renewal.');
    $pdo->exec(CheckoutSchema::tableDdl());
    RebeccaAccountClaims::install($pdo);
    $pdo->denyDdl = true;
    $provider = $GLOBALS['ManagePanel'] = new ManagePanel();
    $balance = static fn (): int => (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn();
    $credits = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='credit'")->fetchColumn();
    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'paid-presentation', 'owned-account', $id);
    $other = core045Seed($pdo, $panel, $fixture, 'other-presentation', 'other-account', $id + 1);
    $path = '/api/users/by-id/' . $id;
    $aliasPath = '/api/user/' . $invoice['username'];
    $link = 'https://links.invalid/confirmed';
    $foreignLink = 'https://links.invalid/unrelated';
    $exact = core044Json(200, core046Live($invoice, $id, ['subscription_url' => $link, 'sub_updated_at' => null]));
    $wrong = core044Json(200, core046Live($invoice, $id + 1, ['subscription_url' => $foreignLink, 'status' => 'disabled']));
    $fixture->set([$path => $exact, $aliasPath => $wrong]);
    $handler = new ServiceHandler(['id' => '101'], []);

    if ($mode !== '') {
        $contexts = [];
        for ($i = 0; $i < 25; $i++) {
            $contexts[] = core049Uncertain($pdo, $invoice, core049Payment($pdo, $invoice, 'bench-' . $i), $id);
        }
        $start = hrtime(true);
        foreach ($contexts as $context) {
            Renewal::renew($context);
        }
        $paymentMs = (hrtime(true) - $start) / 1e6;
        $paymentRequests = count($fixture->calls());
        $fixture->clearCalls();
        $samples = [];
        for ($i = 0; $i < 25; $i++) {
            $current = core045Invoice($pdo, $other['id_invoice']);
            $otherPath = '/api/users/by-id/' . ($id + 1);
            $otherId = core044Json(200, core046Live($other, $id + 1, ['subscription_url' => $link]));
            $otherAlias = core044Json(200, core046Live($other, $id + 2, ['subscription_url' => $foreignLink]));
            $fixture->set([$otherPath => $otherId, '/api/user/' . $other['username'] => $otherAlias]);
            $start = hrtime(true);
            $payload = $handler->buildPayloadFromInvoice($current);
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
        sort($samples);
        printf("CORE-049 benchmark %s n=25 credits=%d payment_http=%d payment_ms=%.2f presentation_http=%d median_ms=%.2f exact_link=%s\n",
            $mode, $credits(), $paymentRequests, $paymentMs, count($fixture->calls()), $samples[12],
            ($payload['subscription_url'] ?? '') === $link ? 'yes' : 'no');
        return;
    }

    $context = core049Payment($pdo, $invoice, 'fresh-payment');
    $result = Renewal::renew($context);
    core043Check(($result['status'] ?? '') === 'refunded' && ($result['refund'] ?? '') === 'refunded'
        && core046PaymentState($pdo, 'fresh-payment')['state'] === 'failed' && $balance() === 101300 && $credits() === 1
        && $pdo->query("SELECT status FROM checkout_order WHERE settle_order_id='fresh-payment'")->fetchColumn() === 'failed'
        && $fixture->calls() === [['GET', $path]], 'Fresh refusal credits the proven payment once. ' . json_encode($result));
    Renewal::renew($context);
    core043Check($balance() === 101300 && $credits() === 1 && count($fixture->calls()) === 1, 'A replay cannot read the provider or credit twice.');

    $fixture->clearCalls();
    $pending = core049Payment($pdo, $invoice, 'competing-effect');
    $pdo->prepare("INSERT INTO cancel_service (id_invoice,id_user,username,status) VALUES (?,'101',?,'waiting')")
        ->execute([$invoice['id_invoice'], $invoice['username']]);
    Renewal::renew($pending);
    core043Check($credits() === 1 && $fixture->calls() === [] && core046PaymentState($pdo, 'competing-effect')['state'] === 'manual_review',
        'A competing refund blocks the unavailable-product credit.');
    $pdo->exec("UPDATE cancel_service SET status='reject'");

    $wrongActor = core049Payment($pdo, $invoice, 'wrong-actor');
    $pdo->exec("UPDATE Payment_report SET id_user='102' WHERE id_order='wrong-actor'");
    Renewal::renew($wrongActor);
    core043Check($credits() === 1 && $fixture->calls() === [] && core046PaymentState($pdo, 'wrong-actor')['state'] === 'manual_review',
        'A mismatched durable payment actor cannot read or credit.');

    $wrongCheckout = core049Payment($pdo, $invoice, 'wrong-checkout');
    $pdo->exec("UPDATE checkout_order SET meta=JSON_SET(meta,'$.invoice_panel','other panel') WHERE settle_order_id='wrong-checkout'");
    Renewal::renew($wrongCheckout);
    core043Check($credits() === 1 && core046PaymentState($pdo, 'wrong-checkout')['state'] === 'manual_review',
        'Persisted checkout proof must match its original invoice and panel.');
    $fixture->clearCalls();

    $stock = core049Payment($pdo, $invoice, 'national-stock');
    $pdo->exec("UPDATE marzban_panel SET national_net_status='on_national_net'");
    Renewal::renew($stock);
    $pdo->exec("UPDATE marzban_panel SET national_net_status=NULL");
    \Faoxima\Core\Database\SelectCache::clearSelectCache('marzban_panel');
    core043Check($credits() === 1 && $fixture->calls() === [] && core046PaymentState($pdo, 'national-stock')['state'] === 'manual_review',
        'National-stock refusal precedes provider and refund effects.');

    $fixture->set([$path => $wrong, $aliasPath => $wrong]);
    $wrongAccount = core049Payment($pdo, $invoice, 'wrong-account');
    Renewal::renew($wrongAccount);
    core043Check($credits() === 1 && $fixture->calls() === [['GET', $path]]
        && core046PaymentState($pdo, 'wrong-account')['state'] === 'manual_review', 'A different returned ID cannot fund a refund.');

    $fixture->clearCalls();
    $fixture->set([$path => $exact, $aliasPath => $wrong]);
    $payload = $handler->buildPayloadFromInvoice($invoice, includeTrafficEvidence: true);
    $admin = SubscriptionsPage::snapshot($pdo, $provider, core045Invoice($pdo, $invoice['id_invoice']), $panel);
    $telegram = core049Telegram($pdo, $provider, core045Invoice($pdo, $invoice['id_invoice']));
    core043Check(($payload['panel_user_id'] ?? null) === (string) $id && ($payload['subscription_url'] ?? '') === $link
        && $admin['state'] === 'live' && $admin['link'] === $link
        && str_contains($telegram[0][2] ?? '', (string) $id) && str_contains($telegram[0][2] ?? '', 'active')
        && $fixture->calls() === array_fill(0, 3, ['GET', $path]), 'API, admin and Telegram read only the confirmed ID. ' . json_encode([$payload, $admin, $telegram, $fixture->calls()]));

    $fixture->clearCalls();
    $current = core045Invoice($pdo, $invoice['id_invoice']);
    $lease = bin2hex(random_bytes(16));
    $key = ReservationStore::serviceKey($invoice['id_invoice'], '', '');
    core043Check(ReservationStore::lockAcquireExisting($pdo, $key, $lease), 'Fixture acquired conflicting writer lease.');
    try {
        $stale = $handler->buildPayloadFromInvoice($current, includeTrafficEvidence: true);
        $admin = SubscriptionsPage::snapshot($pdo, $provider, $current, $panel);
        $telegram = core049Telegram($pdo, $provider, $current);
        core043Check(!empty($stale['data_stale']) && empty($stale['subscription_url']) && $stale['service_output'] === []
            && $stale['invoice_status'] === 'active' && $admin === ['state' => 'unavailable', 'invoice_status' => 'active']
            && str_contains(json_encode($telegram), 'product_' . $invoice['id_invoice'])
            && $fixture->calls() === [] && core045Invoice($pdo, $invoice['id_invoice'])['user_info'] === $current['user_info'],
            'Busy presentations retain only scoped local status with a retry and make no provider request.');
    } finally {
        ReservationStore::lockRelease($pdo, $key, $lease);
    }
    core043Check(core049Telegram($pdo, $provider, $current, '102') === [] && $fixture->calls() === [],
        'A different Telegram actor cannot resolve the quick-view invoice.');

    $list = SubscriptionsPage::listing($pdo, '101', '', 'active', $panel['name_panel'], 1, 1, 'panel_user_id:a');
    [$condition, $params] = ServiceSearch::condition($pdo, (string) $id, 'id_user=:owner', [':owner' => '101']);
    $search = ServiceSearch::invoicePage($pdo, "id_user=:owner AND ($condition)", [':owner' => '101'] + $params, 10, 0);
    core043Check($list['total'] === 2 && $list['pages'] === 2 && array_column($list['rows'], 'panel_user_id') === [(string) $id]
        && array_column($search, 'id_invoice') === [$invoice['id_invoice']] && $fixture->calls() === [],
        'Admin pagination and owner-scoped numeric search use batched persisted claims with zero provider requests.');
    [$online, , $unavailable] = ServiceSearch::onlineScope($pdo, 'id_user=:owner', [':owner' => '101']);
    core043Check($online === '0 = 1' && $unavailable === 1 && $fixture->calls() === [],
        'An alias-only online feed cannot match a claimed stage account.');

    $poisoned = json_encode(['username' => $invoice['username'], 'panel_user_id' => (string) ($id + 1),
        'status' => 'disabled', 'subscription_url' => $foreignLink, 'expire' => 1,
        '_rebecca_invoice_binding' => str_repeat('c', 64)], JSON_THROW_ON_ERROR);
    $update = $pdo->prepare('UPDATE invoice SET user_info=? WHERE id_invoice=?');
    $update->execute([$poisoned, $invoice['id_invoice']]);
    $stale = $handler->buildPayloadFromInvoice(core045Invoice($pdo, $invoice['id_invoice']));
    $masked = ServiceSearch::invoicePage($pdo, 'id_invoice=:invoice', [':invoice' => $invoice['id_invoice']], 1, 0,
        'panel_user_id', true, liveUsage: false, enrichPage: false)[0];
    core043Check($stale['data_stale'] && $stale['status'] === 'active' && empty($stale['subscription_url'])
        && $masked['panel_user_id'] === null && $masked['days_remaining'] === null && $fixture->calls() === [],
        'An unverified cached account cannot supply links, status, quota or a numeric list ID.');
    $update->execute([$current['user_info'], $invoice['id_invoice']]);

    $uncertain = core049Uncertain($pdo, $invoice, core049Payment($pdo, $invoice, 'prior-uncertain'), $id);
    Renewal::renew($uncertain);
    core043Check($credits() === 1 && $fixture->calls() === [] && core046PaymentState($pdo, 'prior-uncertain')['state'] === 'manual_review',
        'A missing catalog row cannot refund a prior uncertain provider write.');
    echo "CORE-049 paid renewal and scoped presentation passed\n";
} finally {
    $fixture->stop();
}

}
