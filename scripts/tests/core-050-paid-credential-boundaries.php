<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Handlers {
    function sendmessage(...$args): array
    {
        $GLOBALS['core050Telegram'][] = $args;
        return ['ok' => true];
    }

    function rxSendMediaWithCaption($action, $payload, $fallback, &$delivery, $strict = false): array
    {
        $GLOBALS['core050Telegram'][] = [$action, $payload['chat_id'], $payload['caption'], is_file($payload['photo']->getFilename())];
        $delivery = ['delivery_status' => 'completed', 'media_state' => 'confirmed'];
        return ['ok' => true];
    }
}

namespace Faoxima\Telegram\Conversation {
    function Editmessagetext(...$args): array
    {
        $GLOBALS['core050Telegram'][] = $args;
        return ['ok' => true];
    }
}

namespace {

use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Orders\Checkout\Settlement as CheckoutSettlement;
use Faoxima\Payments\Fulfillment\Schema as FulfillmentSchema;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Telegram\Handlers\ConfigurationDelivery;
use Faoxima\Telegram\Handlers\ServiceDelivery;
use Faoxima\Telegram\Support\InfoCards;

require_once __DIR__ . '/core-046-rebecca-upstream-recovery.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

function core050Payment(PDO $pdo, array $invoice, string $ref, string $status, int $wallet = 0): array
{
    $quote = ['invoice_id' => $invoice['id_invoice'], 'id_order' => 'quote-' . $ref,
        'code_product' => 'removed-plan', 'volumebuy' => 1, 'Service_time' => 30];
    $pdo->prepare("INSERT INTO service_other (id_user,username,value,type,time,price,status)
        VALUES ('101',?,?,'extend_user','fixture','1300','unpaid')")->execute([$invoice['username'], json_encode($quote, JSON_THROW_ON_ERROR)]);
    $context = core046Payment($pdo, $ref, str_repeat('5', 32), $invoice, 'getextenduser', $quote['id_order']);
    $pdo->prepare("UPDATE checkout_order SET status=?, wallet_amount=?, external_amount=1300, payment_order_id=?, settle_order_id=NULL
        WHERE settle_order_id=?")->execute([$status, $wallet, $ref, $ref]);
    $pdo->prepare("UPDATE payment_fulfillment f JOIN Payment_report p ON p.id_order=f.id_order
        SET f.payment_report_id=p.id WHERE f.id_order=?")->execute([$ref]);
    return $context;
}

function core050PriorEffect(PDO $pdo, array $invoice, string $ref): void
{
    $proof = RebeccaAccountClaims::forInvoice($pdo, $invoice)->invoiceEvidence($invoice);
    $before = ['expire' => 2100000000, '_rebecca' => $proof];
    $target = ['expire' => 2101000000, '_rebecca' => $proof];
    $pdo->prepare("UPDATE payment_fulfillment SET state='reconciling', before_state=?, target_state=? WHERE id_order=?")
        ->execute([json_encode($before), json_encode($target), $ref]);
}

function core050Telegram(string $handler, string $action, array $invoice, string $actor = '101', string $item = '0'): array
{
    $GLOBALS['core050Telegram'] = [];
    $language = ['users' => ['stateus' => ['backinfo' => 'back', 'backlist' => 'orders',
        'UserNotFound' => 'missing', 'linksub' => 'subscription']]];
    $input = ['ManagePanel' => $GLOBALS['ManagePanel'], 'dataget' => [$action, $invoice['id_invoice'], $item],
        'from_id' => $actor, 'message_id' => 1, 'telegramRoute' => $action, 'textbotlang' => $language, 'datatextbot' => []];
    $route = new ReflectionMethod($handler, 'handle');
    $arguments = [];
    foreach ($route->getParameters() as $parameter) {
        $name = $parameter->getName();
        $input[$name] ??= null;
        $arguments[] =& $input[$name];
    }
    $route->invokeArgs(null, $arguments);
    return $GLOBALS['core050Telegram'];
}

function core050InstallFixture(PDO $pdo, string $origin): array
{
    $panel = core045Setup($pdo, $origin);
    $pdo->exec("ALTER TABLE user ADD Processing_value VARCHAR(64), ADD step VARCHAR(32) DEFAULT 'home'");
    $pdo->exec("ALTER TABLE marzban_panel ADD inboundid VARCHAR(64) DEFAULT 'fixture'");
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT, ADD at_updated VARCHAR(200)");
    $pdo->exec("ALTER TABLE product ADD id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, ADD Location VARCHAR(64), ADD agent VARCHAR(64)");
    $pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value TEXT)");
    $pdo->exec("INSERT INTO shopSetting VALUES ('infocard_status','1')");
    $pdo->exec(CheckoutSchema::tableDdl());
    core046SetupDispatcher($pdo);
    RebeccaAccountClaims::install($pdo);
    return $panel;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$mode = $argv[1] ?? '';
$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(PHP_SAPI === 'cli' && in_array($mode, ['', '--benchmark-base', '--benchmark-candidate'], true)
    && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_050_paid_credential_boundaries;charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated CORE-050 loopback database.');
$pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$fixture = new Core041RebeccaFixture();
$scratch = sys_get_temp_dir() . '/core050-' . bin2hex(random_bytes(6));
core043Check(mkdir($scratch, 0700), 'Create the disposable image directory.');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', $scratch);
copy(dirname(__DIR__, 2) . '/images.jpeg', $scratch . '/images.jpg');
$originalDirectory = getcwd();
chdir($scratch);
try {
    $panel = core050InstallFixture($pdo, $fixture->origin);
    $pdo->denyDdl = true;
    core043Check(FulfillmentSchema::verifyInstalled($pdo, true), 'The installed payment fixture verifies with DDL blocked.');
    $GLOBALS['ManagePanel'] = new ManagePanel();
    $GLOBALS['setting']['bot_username'] = 'fixture_bot';
    $GLOBALS['textbotlang'] = ['users' => ['stateus' => ['backinfo' => 'back']]];
    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'credential-order', 'credential-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $aliasPath = '/api/user/' . $invoice['username'];
    $link = 'https://links.invalid/confirmed';
    $foreign = 'https://links.invalid/unrelated';
    $config = 'vless://fixture@server.invalid:443?security=tls&type=tcp#Verified';
    $artifact = 'https://unverified.invalid/wg/fixture.conf';
    $exact = core044Json(200, core046Live($invoice, $id, ['subscription_url' => $link, 'links' => [$config, $artifact]]));
    $wrong = core044Json(200, core046Live($invoice, $id + 1, ['subscription_url' => $foreign, 'links' => ['vless://unrelated@server.invalid:443']]));
    $routes = [$path => $exact, $aliasPath => $wrong, '/api/core/access/insights' => core044Json(200, [
        'items' => [['user_label' => $invoice['username'], 'sources' => ['192.0.2.1']]],
    ])];
    $fixture->set($routes);
    $credits = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='credit'")->fetchColumn();

    if ($mode !== '') {
        $cases = [];
        for ($i = 0; $i < 25; ++$i) {
            $cases[] = core050Payment($pdo, $invoice, 'prior-' . $i, 'confirmed', 999999);
            core050PriorEffect($pdo, $invoice, 'prior-' . $i);
        }
        $start = hrtime(true);
        foreach ($cases as $context) {
            core046Dispatch($pdo, $context);
        }
        printf("CORE-050 %s n=25 credits=%d provider_requests=%d elapsed_ms=%.2f\n",
            $mode, $credits(), count($fixture->calls()), (hrtime(true) - $start) / 1e6);
        $credentialInvoice = core045Seed($pdo, $panel, $fixture, 'benchmark-credential', 'benchmark-owner', $id + 2);
        $fixture->set([
            '/api/users/by-id/' . ($id + 2) => core044Json(200, core046Live($credentialInvoice, $id + 2, ['subscription_url' => $link])),
            '/api/user/' . $credentialInvoice['username'] => core044Json(200, core046Live($credentialInvoice, $id + 3, ['subscription_url' => $foreign])),
        ]);
        $samples = [];
        for ($i = 0; $i < 25; ++$i) {
            $start = hrtime(true);
            $delivery = core050Telegram(ServiceDelivery::class, 'info_qr', $credentialInvoice);
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
        sort($samples);
        printf("CORE-050 %s qr_n=25 exact_link=%s provider_requests=%d elapsed_median_ms=%.2f\n",
            $mode, str_contains(json_encode($delivery, JSON_UNESCAPED_SLASHES), $link) ? 'yes' : 'no',
            count($fixture->calls()), $samples[12]);
        return;
    }

    $beforeSnapshot = $invoice['user_info'];
    $qr = core050Telegram(ServiceDelivery::class, 'info_qr', $invoice);
    $sub = core050Telegram(ServiceDelivery::class, 'subscription', $invoice);
    $page = core050Telegram(ServiceDelivery::class, 'config_page', $invoice);
    $list = core050Telegram(ConfigurationDelivery::class, 'config_send', $invoice);
    $item = core050Telegram(ConfigurationDelivery::class, 'config_item', $invoice);
    $all = core050Telegram(ConfigurationDelivery::class, 'config_item', $invoice, item: '1520');
    $card = InfoCards::nm_renderInfoCardForInvoice($panel, $invoice['username'], $invoice['id_invoice'], '101');
    core043Check(is_string($card) && is_file($card) && (getimagesize($card)[2] ?? null) === IMAGETYPE_PNG,
        'The actual card renderer produces an image from the bound account.');
    unlink($card);
    core043Check(($qr[0][0] ?? null) === 'sendphoto' && ($qr[0][3] ?? false)
        && str_contains(json_encode($qr, JSON_UNESCAPED_SLASHES), $link)
        && str_contains(json_encode($sub, JSON_UNESCAPED_SLASHES), $link)
        && !empty($page[0][3]) && !empty($list[0][3])
        && str_contains(html_entity_decode(json_encode($item, JSON_UNESCAPED_SLASHES)), $config)
        && str_contains(html_entity_decode(json_encode($all, JSON_UNESCAPED_SLASHES)), $config)
        && !str_contains(json_encode([$qr,$sub,$item,$all], JSON_UNESCAPED_SLASHES), $artifact)
        && $fixture->calls() === array_fill(0, 7, ['GET', $path])
        && core045Invoice($pdo, $invoice['id_invoice'])['user_info'] === $beforeSnapshot,
        'QR, link, pagination, config selection and card read only the confirmed ID. ' . json_encode($fixture->calls()));
    $fixture->clearCalls();
    $unverified = Rebecca::rebeccaClientIpSummary($panel['name_panel'], $invoice['username']);
    $wrongActor = core050Telegram(ServiceDelivery::class, 'info_qr', $invoice, '102');
    $wrongCard = InfoCards::nm_renderInfoCardForInvoice($panel, $invoice['username'], $invoice['id_invoice'], '102');
    core043Check(!$unverified['status'] && !Rebecca::rebeccaClientIpIndex($panel['name_panel'])['status']
        && !Rebecca::rebeccaAccessInsightsPermissionStatus($panel['name_panel'])['status']
        && $wrongActor[0][1] === 'missing' && $wrongCard === null && $fixture->calls() === [],
        'Alias IP evidence and another actor are withheld before any request.');
    $fixture->set([$path => $wrong, $aliasPath => $wrong]);
    $bad = core050Telegram(ConfigurationDelivery::class, 'config_item', $invoice);
    core043Check(!str_contains(json_encode($bad, JSON_UNESCAPED_SLASHES), $foreign)
        && !str_contains(json_encode($bad), 'unrelated') && $fixture->calls() === [['GET', $path]],
        'Matching alias with the wrong numeric ID is withheld.');
    $fixture->clearCalls();
    $fixture->set([$path => [503, '{"detail":"unavailable"}'], $aliasPath => $wrong]);
    $offline = core050Telegram(ServiceDelivery::class, 'subscription', $invoice);
    core043Check($fixture->calls() === [['GET', $path]]
        && !str_contains(json_encode($offline, JSON_UNESCAPED_SLASHES), $foreign)
        && !str_contains(json_encode($offline, JSON_UNESCAPED_SLASHES), $link),
        'An unavailable by-ID read cannot deliver stale or alias credentials.');
    $fixture->clearCalls();
    $fixture->set($routes);

    $drift = core050Payment($pdo, $invoice, 'drifted-funding', 'confirmed', 999999);
    $driftedReport = $pdo->query("SELECT * FROM Payment_report WHERE id_order='drifted-funding'")->fetch(PDO::FETCH_ASSOC);
    $snapshot = core046PaymentState($pdo, 'drifted-funding');
    $pdo->denyDdl = false;
    $pdo->exec('ALTER TABLE Payment_report DROP INDEX idx_pr_id_order');
    $pdo->denyDdl = true;
    try {
        $blocked = CheckoutSettlement::gateFulfillment($pdo, $driftedReport, $drift['fulfillment']['token']);
        core043Check(($blocked['code'] ?? '') === 'fulfillment_schema_unavailable'
            && $credits() === 0 && $fixture->calls() === [] && core046PaymentState($pdo, 'drifted-funding') === $snapshot,
            'Checkout refusal under report index drift preserves the original claim and calls no provider.');
    } finally {
        $pdo->denyDdl = false;
        $pdo->exec('ALTER TABLE Payment_report ADD INDEX idx_pr_id_order (id_order)');
        $pdo->denyDdl = true;
    }

    $lease = bin2hex(random_bytes(16));
    $service = ReservationStore::serviceKey($invoice['id_invoice'], '', '');
    core043Check(ReservationStore::lockAcquireExisting($pdo, $service, $lease), 'Fixture holds an existing writer lease.');
    $busy = core050Payment($pdo, $invoice, 'busy-payment', 'cancelled');
    try {
        $busyQr = core050Telegram(ServiceDelivery::class, 'info_qr', $invoice);
        $result = core046Dispatch($pdo, $busy);
        core043Check(($result['status'] ?? '') === 'retryable' && $credits() === 0 && $fixture->calls() === []
            && !str_contains(json_encode($busyQr, JSON_UNESCAPED_SLASHES), $link), 'Competing writer prevents both observations and credit.');
    } finally {
        ReservationStore::lockRelease($pdo, $service, $lease);
    }
    $fresh = core050Payment($pdo, $invoice, 'fresh-denial', 'cancelled');
    $result = core046Dispatch($pdo, $fresh);
    core043Check(($result['status'] ?? '') === 'refunded' && $credits() === 1
        && core046PaymentState($pdo, 'fresh-denial')['state'] === 'failed' && $fixture->calls() === [['GET', $path]],
        'Fresh bound checkout denial uses the original refund. ' . json_encode($result));
    core046Dispatch($pdo, $fresh);
    core043Check($credits() === 1 && count($fixture->calls()) === 1, 'Replay cannot issue a second refund.');

    $fixture->clearCalls();
    $shortfall = core050Payment($pdo, $invoice, 'fresh-shortfall', 'confirmed', 999999);
    $result = core046Dispatch($pdo, $shortfall);
    core043Check(($result['resolved'] ?? '') === 'wallet_credit' && $credits() === 2
        && core046PaymentState($pdo, 'fresh-shortfall')['state'] === 'completed' && $fixture->calls() === [['GET', $path]],
        'A fresh verified shortfall keeps the existing typed credit path. ' . json_encode($result));
    core046Dispatch($pdo, $shortfall);
    core043Check($credits() === 2 && count($fixture->calls()) === 1, 'A shortfall credit also remains idempotent.');

    $fixture->clearCalls();
    $other = core050Payment($pdo, $invoice, 'wrong-payment-actor', 'cancelled');
    $pdo->exec("UPDATE Payment_report SET id_user='102' WHERE id_order='wrong-payment-actor'");
    $result = core046Dispatch($pdo, $other);
    core043Check(($result['status'] ?? '') === 'manual_review' && $credits() === 2 && $fixture->calls() === [],
        'The checkout dispatcher cannot credit a different payment actor.');

    $wrongCheckout = core050Payment($pdo, $invoice, 'wrong-checkout-panel', 'cancelled');
    $pdo->exec("UPDATE checkout_order SET meta=JSON_SET(meta,'$.invoice_panel','other panel') WHERE payment_order_id='wrong-checkout-panel'");
    $result = core046Dispatch($pdo, $wrongCheckout);
    core043Check(($result['status'] ?? '') === 'manual_review' && $credits() === 2 && $fixture->calls() === [],
        'Wrong checkout binding stops before the read and before money moves.');

    $missing = core050Payment($pdo, $invoice, 'missing-product-dispatch', 'confirmed');
    $result = core046Dispatch($pdo, $missing);
    core043Check(($result['status'] ?? '') === 'refunded' && ($result['reason'] ?? '') === 'renewal_product_unavailable'
        && $credits() === 3 && $fixture->calls() === [['GET', $path], ['GET', $path]],
        'The actual fresh dispatcher reaches the existing exact product-unavailable refund. ' . json_encode($result));
    $fixture->clearCalls();

    $prior = core050Payment($pdo, $invoice, 'prior-effect', 'confirmed', 999999);
    core050PriorEffect($pdo, $invoice, 'prior-effect');
    $result = core046Dispatch($pdo, $prior);
    core043Check(($result['status'] ?? '') === 'manual_review' && $credits() === 3
        && $fixture->calls() === [] && core046PaymentState($pdo, 'prior-effect')['target_state'] !== null,
        'An earlier uncertain write cannot enter wallet-shortfall resolution. ' . json_encode($result));
    $pdo->exec("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status) VALUES (2,'manual','legacy panel','Manualsale','active')");
    $pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status)
        VALUES ('legacy-order','101','legacy-service','legacy panel','active')");
    $legacy = core050Payment($pdo, core045Invoice($pdo, 'legacy-order'), 'legacy-denial', 'cancelled');
    $result = core046Dispatch($pdo, $legacy);
    core043Check(($result['status'] ?? '') === 'refunded' && $credits() === 4 && $fixture->calls() === [],
        'An ordinary legacy checkout denial retains its typed refund and makes no provider request.');
    echo "CORE-050 paid and credential boundaries passed\n";
} finally {
    chdir($originalDirectory);
    foreach (new FilesystemIterator($scratch) as $entry) {
        unlink($entry->getPathname());
    }
    rmdir($scratch);
    $fixture->stop();
}

}
