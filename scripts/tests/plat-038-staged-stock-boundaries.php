<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Handlers {
    function sendmessage(...$args): array
    {
        $GLOBALS['plat038Messages'][] = $args[1];
        return ['ok' => true];
    }

    function rxRemoveMessageKeyboard(string $chat, int $message): void
    {
        $GLOBALS['plat038RemovedKeyboards'][] = [$chat, $message];
    }
}

namespace {

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Api\Handlers\PurchaseHandler;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Fulfillment\InventoryProvisioning as Stock;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Telegram\Handlers\ConfirmBulkPurchase;
use Faoxima\Telegram\Handlers\ConfirmPurchase;

require_once __DIR__ . '/core-045-rebecca-writer-boundaries.php';

final class Plat038Db extends PDO
{
    public bool $denyDdl = false;
    public int $ddlAttempts = 0;
    public int $readStatements = 0;
    public int $writeStatements = 0;
    public ?Closure $beforePrepare = null;

    public function exec(string $statement): int|false
    {
        $this->checkDdl($statement);
        return parent::exec($statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->checkDdl($query);
        if ($this->beforePrepare !== null) {
            ($this->beforePrepare)($query);
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->checkDdl($query);
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    private function checkDdl(string $statement): void
    {
        if (!$this->denyDdl) {
            return;
        }
        if (preg_match('/\A\s*(?:CREATE|ALTER|DROP|TRUNCATE|RENAME)\b/i', $statement)) {
            ++$this->ddlAttempts;
            throw new RuntimeException('Request attempted DDL.');
        }
        $this->readStatements += (int) preg_match('/\A\s*(?:SELECT|SHOW)\b/i', $statement);
        $this->writeStatements += (int) preg_match('/\A\s*(?:INSERT|UPDATE|DELETE)\b/i', $statement);
    }
}

function plat038Invoice(PDO $pdo, string $id, array $panel, string $state = 'unpaid'): void
{
    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,name_product,price_product,
        time_sell,Volume,Service_time,discount_amount,notifctions) VALUES (?,'101',?,?,?,'Fixture',1000,100,1,30,0,'{}')")
        ->execute([$id, 'alias-' . $id, $panel['name_panel'], $state]);
}

function plat038Snapshot(PDO $pdo): array
{
    $result = [];
    foreach (['user' => 'id', 'wallet_ledger' => 'id_user,ref_id', 'invoice' => 'id_invoice', 'service_other' => 'id',
        'nm_config_stock' => 'id', 'nm_config_stock_log' => 'id', 'admin_manual_sale' => 'id',
        'admin_manual_order_debtor' => 'order_id', 'admin_manual_subscription_person' => 'subscription_id'] as $table => $order) {
        $result[$table] = $pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $result;
}

function plat038Hold(callable $operation): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        core043Check($error->getMessage() === Stock::REVIEW_REQUIRED, 'Stock settlement must retain an unverified order for review.');
        return;
    }
    throw new RuntimeException('Unverified operation reached the settlement boundary.');
}

function plat038LegacyContract(PDO $pdo, Core041RebeccaFixture $fixture, array $panel, array $user): void
{
    $product = ['code_product' => 'fixture', 'name_product' => 'Fixture', 'Volume_constraint' => 1, 'Service_time' => 30, 'price_product' => 1000];
    foreach (['legacy-present', 'legacy-empty'] as $id) {
        plat038Invoice($pdo, $id, $panel);
    }
    $pdo->denyDdl = true;
    $fund = static fn (string $id): array => Purchase::fundWalletInvoice($pdo, $user, $id, $panel['name_panel'],
        'alias-' . $id, 1000, '', 'fixture', 'bulk:' . $id, [], $panel);
    core043Check(!empty($fund('legacy-present')['ok']), 'Legacy stock funding succeeds.');
    $stock = Purchase::settleWalletStock($pdo, '101', 'legacy-present', $panel, $product, 'national_buy');
    core043Check($stock['content'] === 'https://fixture.invalid/legacy', 'Successful legacy delivery keeps the exact stock payload.');
    core043Check(!empty($fund('legacy-empty')['ok'])
        && Purchase::settleWalletStock($pdo, '101', 'legacy-empty', $panel, $product, 'national_buy') === null,
        'A genuinely empty legacy pool retains the typed no-stock branch.');
    $refund = Purchase::refundWalletInvoice($pdo, '101', 'legacy-empty', 1000, '', 'fixture');
    $again = Purchase::refundWalletInvoice($pdo, '101', 'legacy-empty', 1000, '', 'fixture');
    $ledger = $pdo->query('SELECT direction, CAST(amount AS CHAR) AS amount, ref_id FROM wallet_ledger ORDER BY ref_id,direction')
        ->fetchAll(PDO::FETCH_ASSOC);
    core043Check($refund === 'refunded' && count($ledger) === 3 && $fixture->calls() === [] && $pdo->ddlAttempts === 0,
        'Legacy empty-stock refund credits once and stock delivery never reaches the provider.');
    echo json_encode(['invoices' => $pdo->query('SELECT id_invoice,Status,user_info,source_panel_code FROM invoice ORDER BY id_invoice')->fetchAll(PDO::FETCH_ASSOC),
        'ledger' => $ledger, 'balance' => (string) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn(),
        'assignment' => $pdo->query("SELECT status,assigned_user,assigned_invoice FROM nm_config_stock WHERE codepanel='legacy'")->fetch(PDO::FETCH_ASSOC),
        'refund' => [$refund, $again], 'provider' => $fixture->calls(), 'ddl' => $pdo->ddlAttempts],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_plat_038_staged_stock_boundaries;charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated PLAT-038 loopback database.');
$pdo = new Plat038Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$user = ['id' => '101', 'Balance' => 100000, 'agent' => 'f', 'maxbuyagent' => '0'];
$mode = $argv[1] ?? '';
if (in_array($mode, ['--mini-app-fresh', '--mini-app-replay'], true)) {
    $pdo->denyDdl = true;
    register_shutdown_function(static function () use ($pdo): void {
        if ($pdo->ddlAttempts !== 0 || http_response_code() !== 409) {
            fwrite(STDERR, "Mini App refusal must return 409 without requesting DDL.\n");
            exit(1);
        }
    });
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $request = ['country_id' => ($argv[2] ?? '') === 'legacy' ? 'legacy' : 'r1'];
    if ($mode === '--mini-app-replay') {
        $request['operation_id'] = 'prior_stock_fixture';
    }
    (new PurchaseHandler($user, $request))->handle();
    exit(1);
}

$fixture = new Core041RebeccaFixture();
try {
    core045Setup($pdo, $fixture->origin);
    $pdo->exec('DROP TABLE nm_config_stock');
    core043Check(Inventory::nmStockEnsureSchema($pdo), 'Install inventory explicitly before requests.');
    $pdo->exec("CREATE TABLE setting (botname VARCHAR(60))");
    $pdo->exec("INSERT INTO setting VALUES ('synthetic')");
    $pdo->exec('CREATE TABLE topicid (report VARCHAR(32), idreport VARCHAR(64))');
    $pdo->exec("ALTER TABLE product ADD Location VARCHAR(64) DEFAULT '/all', ADD agent VARCHAR(32) DEFAULT 'all'");
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT");
    $pdo->exec('ALTER TABLE wallet_ledger ADD id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY');
    $pdo->exec(Schema::tableDdl());
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,national_net_status)
        VALUES (2,'legacy','Legacy stock','marzban','active',?,'on_national_net')")->execute([$fixture->origin]);
    $pdo->exec("UPDATE marzban_panel SET national_net_status='on_national_net' WHERE id=1");
    $staged = plat038Panel($pdo, 1);
    $legacy = plat038Panel($pdo, 2);
    $pdo->exec("INSERT INTO nm_config_stock (codepanel,codeproduct,tier,content,status,assigned_user,assigned_invoice) VALUES
        ('r1','fixture','10-10','https://fixture.invalid/staged','active',NULL,NULL),
        ('legacy','fixture','10-10','https://fixture.invalid/legacy','active',NULL,NULL),
        ('r1','fixture','10-10','https://fixture.invalid/prior','reserved','101','prior-stock')");
    if (($argv[1] ?? '') === '--legacy-contract') {
        plat038LegacyContract($pdo, $fixture, $legacy, $user);
        return;
    }
    core043Check(!Stock::stockPurchaseBlocked($pdo, $staged), 'Rebecca with optional claims genuinely absent retains the legacy gate.');
    $pdo->exec('CREATE TABLE rebecca_account_claim (invalid_column INT) ENGINE=InnoDB');
    core043Check(Stock::stockPurchaseBlocked($pdo, $staged), 'An incompatible claim table does not restore legacy stock.');
    $pdo->exec('DROP TABLE rebecca_account_claim');
    RebeccaAccountClaims::install($pdo);
    ManualSalesPeople::install($pdo);
    $manual = 'ab38000000000001';
    core043Seed($pdo, $manual, '9007199254741002', 'manual-history');
    $pdo->prepare('UPDATE admin_manual_sale SET amount=18446744073709551615 WHERE id=?')->execute([$manual]);
    ManualSalesPeople::linkSubscription($pdo, $manual, ManualSalesPeople::createPerson($pdo, 'Synthetic current owner'), '101');
    ManualSalesPeople::linkOrderDebtor($pdo, $manual, $manual, ManualSalesPeople::createPerson($pdo, 'Synthetic historical debtor'), '101');
    plat038Invoice($pdo, 'fresh-stock', $staged);
    plat038Invoice($pdo, 'prior-stock', $staged, 'processing');
    plat038Invoice($pdo, 'paid-stock', $staged);
    plat038Invoice($pdo, 'legacy-one', $legacy);
    plat038Invoice($pdo, 'legacy-two', $legacy);
    $pdo->exec("INSERT INTO service_other (id_user,username,value,type,time,price,status,output) VALUES
        ('101','miniapp:prior_stock_fixture','prior-stock','wallet_purchase','fixture',1000,'pending','{}')");
    $pdo->exec("INSERT INTO Payment_report (id_order,id_user,payment_Status) VALUES ('paid-stock','101','processing')");
    $token = str_repeat('b', 32);
    $pdo->prepare("INSERT INTO payment_fulfillment (id_order,operation_type,state,processing_token,created_at,updated_at)
        VALUES ('paid-stock','getconfigafterpay','claimed',?,100,100)")->execute([$token]);
    $pdo->denyDdl = true;
    $product = ['code_product' => 'fixture', 'name_product' => 'Fixture', 'Volume_constraint' => 1, 'Service_time' => 30, 'price_product' => 1000];
    $before = plat038Snapshot($pdo);
    $provider = new ManagePanel();
    $unused = null;
    $single = $user + ['Processing_value' => '{"name_panel":"staged Rebecca"}',
        'Processing_value_one' => 'fixture_1000', 'Processing_value_four' => ''];
    foreach ([0, 318] as $messageId) {
        ConfirmPurchase::handle(ManagePanel: $provider, Response: $unused, _rx_nav_styles: null, admin_ids: [],
            backuser: null, buyreport: null, connect: null, datain: null, dataoutput: $unused, datatextbot: $unused,
            error: $unused, errorreport: null, first_name: null, from_id: '101', fund: null, info_product: $unused,
            invoice: $unused, keyboard: null, marzban_list_get: $panelOutput, message_id: $messageId, paymentom: null, pdo: $pdo,
            porsantreport: null, priceproduct: $unused, randomString: $unused, result: $unused, setting: [],
            stmt: $unused, telegramRoute: 'purchase_confirm', text_inline: null, textbotlang: [], user: $single,
            userdate: $parsedUser, username: '', username_ac: $unused, value: $unused);
    }
    ConfirmBulkPurchase::handle($provider, null, $unused, null, $unused, $unused, null, null, '101', $unused, null,
        $unused, 0, null, $pdo, $unused, $unused, $unused, [], null, $unused, 'bulk_confirm', null, [],
        $user + ['Processing_value' => 'staged Rebecca'], '', $unused, $unused);
    core043Check(($GLOBALS['plat038Messages'] ?? []) === array_fill(0, 3, Stock::PURCHASE_UNAVAILABLE)
        && ($GLOBALS['plat038RemovedKeyboards'] ?? []) === [['101', 0]],
        'Actual Telegram confirmation handlers return the stock refusal before checkout, quote or provider calls.');
    foreach (['--mini-app-fresh' => [], '--mini-app-replay' => ['operation_id' => 'prior-stock']] as $scenario => $reference) {
        $api = proc_open([PHP_BINARY, __FILE__, $scenario],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', 'php://stderr', 'a']], $pipes);
        core043Check(is_resource($api), 'Start the Mini App handler with a synthetic authenticated actor.');
        $body = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        core043Check(proc_close($api) === 0 && json_decode($body, true, flags: JSON_THROW_ON_ERROR) === [
            'status' => false, 'msg' => Stock::PURCHASE_UNAVAILABLE, 'obj' => $reference],
            'Actual Mini App handler refuses staged purchases and keeps any original owned operation reference.');
    }

    $pdo->denyDdl = false;
    $pdo->exec('ALTER TABLE nm_config_stock_log CHANGE payload broken_payload MEDIUMTEXT NULL');
    try {
        $pdo->denyDdl = true;
        $partial = proc_open([PHP_BINARY, __FILE__, '--mini-app-fresh', 'legacy'],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', 'php://stderr', 'a']], $pipes);
        core043Check(is_resource($partial), 'Start the Mini App with a nonstaged stock location on partial schema.');
        $body = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        core043Check(proc_close($partial) === 0 && json_decode($body, true, flags: JSON_THROW_ON_ERROR) === [
            'status' => false, 'msg' => Stock::PURCHASE_UNAVAILABLE, 'obj' => []],
            'Partial stock schema returns the typed refusal at the actual Mini App entry.');
        core043Check(Purchase::fundWalletInvoice($pdo, $user, 'legacy-one', $legacy['name_panel'], 'alias-legacy-one', 1000, '', 'fixture')
            === ['ok' => false, 'reason' => Stock::REVIEW_REQUIRED], 'Partial stock schema stops direct funding before wallet effects.');
    } finally {
        $pdo->denyDdl = false;
        $pdo->exec('ALTER TABLE nm_config_stock_log CHANGE broken_payload payload MEDIUMTEXT NULL');
        $pdo->denyDdl = true;
    }

    $fund = static fn (string $id, array $panel) => Purchase::fundWalletInvoice($pdo, $user, $id, $panel['name_panel'],
        'alias-' . $id, 1000, '', 'fixture', 'bulk:' . $id, [], $panel);
    core043Check($fund('fresh-stock', $staged) === ['ok' => false, 'reason' => Stock::REVIEW_REQUIRED], 'Funding independently blocks staged stock.');
    core043Check(Purchase::fundWalletInvoice($pdo, $user, 'fresh-stock', $staged['name_panel'], 'alias-fresh-stock', 1000, '', 'fixture')
        === ['ok' => false, 'reason' => Stock::REVIEW_REQUIRED], 'Funding resolves the stored stock gate without a caller panel snapshot.');
    $key = ReservationStore::serviceKey('prior-stock', '', '');
    $lease = bin2hex(random_bytes(16));
    core043Check(ReservationStore::lockAcquireExisting($pdo, $key, $lease), 'Install a competing service lease in the fixture.');
    try {
        plat038Hold(static fn () => Purchase::settleWalletStock($pdo, '101', 'prior-stock', $staged, $product, 'national_buy'));
        plat038Hold(static fn () => Purchase::settleWalletStock($pdo, '102', 'prior-stock', $staged, $product, 'national_buy'));
        core043Check(ReservationStore::lockOwned($pdo, $key, $lease, 1), 'Stock refusal leaves the competing lease owned.');
    } finally {
        ReservationStore::lockRelease($pdo, $key, $lease);
    }
    $prior = core045Invoice($pdo, 'prior-stock');
    core043Check(!Purchase::recoverWalletInvoice($pdo, '101', 'prior-stock', $provider, $staged)
        && Stock::nmStockFallbackForInvoice($pdo, $prior, $product) === false
        && Stock::nmStockConvertInvoiceToPanelService($provider, null, null, $pdo, [], '101', $user, $prior, $staged, $product) === false,
        'Stock-backed recovery, replacement and conversion leave the old order held.');
    plat038Hold(static fn () => Stock::nmStockCompleteBuyFromInventory($pdo, '101', $user, $staged, $product,
        'prior-stock', 'alias-prior-stock', false, 'paid_national_buy', holdUnverified: true));
    $paid = Purchase::purchase([
        'payment' => ['order_id' => 'paid-stock', 'report' => ['id_user' => '101', 'price' => 1000],
            'invoice_tag' => ['getconfigafterpay', 'alias-paid-stock'], 'customer' => $user, 'checkout' => null],
        'fulfillment' => ['token' => $token, 'phase' => 'fresh', 'before' => null, 'target' => null],
        'provider' => ['database' => $pdo, 'panel' => $provider],
        'presentation' => ['settings' => [], 'language' => [], 'templates' => [], 'keyboard' => null, 'image' => null,
            'price_display' => 1000, 'payment_note' => '', 'receipt' => null],
        'reporting' => ['administrators' => [], 'purchase' => '', 'general' => '', 'error' => '', 'affiliate' => ''],
    ]);
    core043Check($paid['status'] === 'manual_review'
        && $pdo->query("SELECT state FROM payment_fulfillment WHERE id_order='paid-stock'")->fetchColumn() === 'manual_review'
        && (int) $pdo->query("SELECT direct_payment_done FROM Payment_report WHERE id_order='paid-stock'")->fetchColumn() === 0,
        'The actual paid purchase use case holds staged stock under the original payment without settlement.');
    core043Check(plat038Snapshot($pdo) === $before && $fixture->calls() === [] && $pdo->ddlAttempts === 0,
        'No invoice, payment, stock, provider, debtor or DDL effect on all staged refusals.');

    $times = [];
    for ($i = 0; $i < 25; ++$i) {
        $start = hrtime(true);
        core043Check(Stock::stockPurchaseBlocked($pdo, $staged), 'Staged national flag remains rejected.');
        if ($i >= 5) {
            $times[] = (hrtime(true) - $start) / 1e6;
        }
    }
    sort($times, SORT_NUMERIC);

    core043Check(!empty($fund('legacy-one', $legacy)['ok']), 'First grouped legacy row funds normally.');
    $stock = Purchase::settleWalletStock($pdo, '101', 'legacy-one', $legacy, $product, 'national_buy');
    core043Check($stock['content'] === 'https://fixture.invalid/legacy'
        && core045Invoice($pdo, 'legacy-one')['Status'] === 'active'
        && $pdo->query("SELECT assigned_invoice FROM nm_config_stock WHERE codepanel='legacy'")->fetchColumn() === 'legacy-one',
        'Legacy settlement uses one original stock row and activates the funded invoice.');
    $pdo->exec("UPDATE marzban_panel SET type='rebecca' WHERE id=2");
    $midBatch = plat038Snapshot($pdo);
    core043Check($fund('legacy-two', $legacy) === ['ok' => false, 'reason' => Stock::REVIEW_REQUIRED]
        && $fund('legacy-two', plat038Panel($pdo, 2)) === ['ok' => false, 'reason' => Stock::REVIEW_REQUIRED],
        'A later grouped row stops after a panel change using either the cached or refreshed snapshot.');
    core043Check(plat038Snapshot($pdo) === $midBatch && $fixture->calls() === [] && $pdo->ddlAttempts === 0
        && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='debit' AND ref_id='legacy-one'")->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 1,
        'A partial bulk failure neither undoes the first row nor leaves a second debit, stock row or credit.');
    printf("PLAT-038 passed PHP %s / %s: 6 handler cases, 1 legacy debit, 0 staged effects, guard median %.3f ms (20 samples)\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), ($times[9] + $times[10]) / 2);
} finally {
    $fixture->stop();
}

function plat038Panel(PDO $pdo, int $id): array
{
    $query = $pdo->prepare('SELECT * FROM marzban_panel WHERE id=?');
    $query->execute([$id]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Missing panel fixture.');
}
}
