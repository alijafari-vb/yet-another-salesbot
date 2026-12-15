<?php

declare(strict_types=1);

namespace Faoxima\Services\Fulfillment {
    function sendmessage(...$args): array
    {
        $GLOBALS['plat039Notifications'][] = $args[1];
        return ['ok' => !getenv('PLAT039_LOST_ACK')];
    }
}

namespace {

use Faoxima\Api\Handlers\PurchaseHandler;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Fulfillment\InventoryProvisioning as Stock;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Fulfillment\StockPresentation;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

require_once __DIR__ . '/plat-038-staged-stock-boundaries.php';
require_once __DIR__ . '/core-046-rebecca-upstream-recovery.php';

const PLAT039_DATABASE = 'faoxima_plat_039_installed_stock_boundary';
const PLAT039_PRODUCT = ['code_product' => 'fixture-plan', 'name_product' => 'Fixture',
    'Volume_constraint' => 1, 'Service_time' => 30, 'price_product' => 1300];

final class Plat039Db extends PDO
{
    public bool $denyDdl = false;
    public int $ddlAttempts = 0;
    public int $readStatements = 0;
    public int $writeStatements = 0;
    public ?Closure $beforePrepare = null;

    public function exec(string $statement): int|false
    {
        $this->recordSql($statement);
        return parent::exec($statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->recordSql($query);
        if ($this->beforePrepare !== null) {
            ($this->beforePrepare)($query);
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->recordSql($query);
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    private function recordSql(string $statement): void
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

function plat039Db(string $user, string $password): Plat039Db
{
    return new Plat039Db((string) getenv('FAOXIMA_TEST_DSN'), $user, $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function plat039Worker(array $login, string $action, string $ref = '', bool $lostAck = false): array
{
    $environment = getenv();
    unset($environment['FAOXIMA_TEST_DB_USER'], $environment['FAOXIMA_TEST_DB_PASSWORD']);
    $environment['PLAT039_DB_USER'] = $login[0];
    $environment['PLAT039_DB_PASSWORD'] = $login[1];
    $environment['PLAT039_LOST_ACK'] = $lostAck ? '1' : '';
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $action, $ref],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', 'php://stderr', 'a']], $pipes, env_vars: $environment);
    core043Check(is_resource($process), 'Start a fresh isolated PHP worker.');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($process) === 0, 'Worker must finish cleanly.');
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function plat039Paid(PDO $pdo, string $order, string $invoice, array $panel, int $wallet = 0, string $status = 'confirmed',
    bool $prior = false, bool $recordStockMode = true): void
{
    plat038Invoice($pdo, $invoice, $panel);
    $finalPrice = 1300 + $wallet;
    $pdo->prepare('UPDATE invoice SET price_product=? WHERE id_invoice=?')->execute([$finalPrice, $invoice]);
    $tag = 'getconfigafterpay|alias-' . $invoice;
    $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,direct_payment_done)
        VALUES (?,'101',?,'processing',0)")->execute([$order, $tag]);
    $meta = json_encode(['invoice_id' => $invoice, 'invoice_panel' => $panel['name_panel']]
        + ($recordStockMode ? ['national_stock' => true] : []), JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_amount,external_amount,status,
        payment_order_id,meta,expires_at,created_at,updated_at) VALUES (?,'101','getconfigafterpay',?,?,?,1300,?,?,?,?,?,?)")
        ->execute([$invoice, $tag, $finalPrice, $wallet, $status, $order, $meta, time() + 300, time(), time()]);
    if ($prior) {
        $pdo->prepare("INSERT INTO payment_fulfillment (id_order,operation_type,state,target_state,created_at,updated_at)
            VALUES (?,'getconfigafterpay','reconciling',?,10,10)")
            ->execute([$order, json_encode(['national_stock' => true, 'invoice_id' => $invoice], JSON_THROW_ON_ERROR)]);
    }
}

function plat039Effects(PDO $pdo): array
{
    $snapshot = [];
    foreach (['invoice' => 'id_invoice', 'user' => 'id', 'nm_config_stock' => 'id', 'nm_config_stock_log' => 'id',
        'service_other' => 'id', 'wallet_ledger' => 'id', 'checkout_order' => 'id'] as $table => $order) {
        $snapshot[$table] = $pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
    $snapshot['payments'] = $pdo->query('SELECT id,id_order,id_user,id_invoice,price,direct_payment_done,dec_not_confirmed
        FROM Payment_report ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    return $snapshot;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}
core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=' . PLAT039_DATABASE . ';charset=utf8mb4\z/',
    (string) getenv('FAOXIMA_TEST_DSN')) === 1, 'Use only the exact disposable PLAT-039 loopback database.');

if (($argv[1] ?? '') === '--worker') {
    $pdo = plat039Db((string) getenv('PLAT039_DB_USER'), (string) getenv('PLAT039_DB_PASSWORD'));
    $pdo->denyDdl = true;
    define('RX_APP_RUNTIME_LOADED', true);
    $GLOBALS['ManagePanel'] = new ManagePanel();
    $GLOBALS['textbotlang'] = [];
    $GLOBALS['datatextbot'] = [];
    $action = $argv[2];
    $ref = $argv[3];
    if ($action === 'mini-app-partial') {
        register_shutdown_function(static function () use ($pdo): void {
            if ($pdo->ddlAttempts !== 0 || $pdo->writeStatements !== 0 || http_response_code() !== 409) {
                fwrite(STDERR, "Mini App stock refusal must return 409 without requesting DDL or writes.\n");
                exit(1);
            }
        });
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $actor = ['id' => '101', 'Balance' => 100000, 'agent' => 'f', 'maxbuyagent' => '0'];
        (new PurchaseHandler($actor, ['country_id' => 'legacy']))->handle();
        exit(1);
    }
    $start = hrtime(true);
    if ($action === 'read') {
        $result = Inventory::nmStockCounts($pdo, 'legacy');
    } elseif (in_array($action, ['paid', 'checkout-race', 'after-checkout-race'], true)) {
        if ($action !== 'paid') {
            $boundary = $action === 'checkout-race' ? 'SELECT * FROM checkout_order WHERE payment_order_id = ? AND id_user = ?'
                : 'SELECT * FROM invoice WHERE id_user = ? AND BINARY username = ? AND Status IN';
            $pdo->beforePrepare = static function (string $sql) use ($pdo, $boundary): void {
                if (str_starts_with($sql, $boundary)) {
                    $pdo->beforePrepare = null;
                    $other = plat039Db((string) getenv('PLAT039_DB_USER'), (string) getenv('PLAT039_DB_PASSWORD'));
                    $other->exec("UPDATE marzban_panel SET national_net_status='off_national_net' WHERE id=2");
                }
            };
        }
        $result = core046Dispatch($pdo, ['payment' => ['order_id' => $ref], 'fulfillment' => ['token' => null],
            'presentation' => ['language' => ['users' => ['selectoption' => 'menu']], 'renewal_keyboard' => null,
                'keyboard' => null, 'request_user' => '101', 'templates' => []]]);
        $result = array_intersect_key($result, array_flip(['status', 'reason', 'refund']));
    } else {
        core043Check($action === 'inventory', 'Unknown worker operation.');
        $panel = plat038Panel($pdo, 2);
        $invoice = core045Invoice($pdo, $ref);
        $stock = Inventory::nmStockReserveForProduct($pdo, $panel, PLAT039_PRODUCT, '101', $ref, holdUnverified: true);
        core043Check(is_array($stock) && Inventory::nmStockForInvoice($pdo, $invoice) === false, 'Reservation does not publish credentials.');
        $forged = array_replace($stock, ['assigned_user' => '102']);
        core043Check(!Inventory::nmStockReleaseReservation($pdo, $forged) && !Inventory::nmStockMarkDelivered($pdo, $stock['id'], '102', $ref),
            'A different owner cannot release or mark the reservation.');
        core043Check(Inventory::nmStockReleaseReservation($pdo, $stock), 'The owner can release an exact reserved row.');
        $stock = Inventory::nmStockReserveForProduct($pdo, $panel, PLAT039_PRODUCT, '101', $ref, holdUnverified: true);
        core043Check(StockPresentation::nmStockDeliverConfig($stock, $invoice) && !StockPresentation::nmStockDeliverConfig($stock, $invoice),
            'Actual Telegram stock delivery has one publishing transition and no resend.');
        core043Check(Inventory::nmStockForInvoice($pdo, $invoice)['content'] === $stock['content']
            && Inventory::nmStockForInvoice($pdo, array_replace($invoice, ['id_user' => '102'])) === false,
            'Only the exact delivered invoice owner can read credentials.');
        $result = ['delivered' => true];
    }
    echo json_encode(['result' => $result, 'ddl' => $pdo->ddlAttempts, 'reads' => $pdo->readStatements, 'writes' => $pdo->writeStatements,
        'notices' => count($GLOBALS['plat039Notifications'] ?? []), 'ms' => (hrtime(true) - $start) / 1e6], JSON_THROW_ON_ERROR) . "\n";
    return;
}

$mode = $argv[1] ?? '';
core043Check(in_array($mode, ['', '--read-baseline', '--checkout-race-evidence'], true), 'Expected suite, read baseline or checkout race evidence.');
$pdo = plat039Db((string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'));
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$fixture = new Core041RebeccaFixture();
$account = null;
try {
    core045Setup($pdo, $fixture->origin);
    $pdo->exec('DROP TABLE nm_config_stock');
    core043Check(Inventory::nmStockEnsureSchema($pdo), 'Run existing stock installation outside runtime.');
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT, ADD at_updated VARCHAR(200)");
    $pdo->exec("ALTER TABLE product ADD Location VARCHAR(64) DEFAULT '/all', ADD agent VARCHAR(32) DEFAULT 'all'");
    $pdo->exec(CheckoutSchema::tableDdl());
    core046SetupDispatcher($pdo);
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,national_net_status)
        VALUES (2,'legacy','Legacy stock','marzban','active',?,'on_national_net')")->execute([$fixture->origin]);
    $pdo->exec("UPDATE marzban_panel SET national_net_status='on_national_net' WHERE id=1");
    $legacy = plat038Panel($pdo, 2);
    $staged = plat038Panel($pdo, 1);
    $pdo->exec("INSERT INTO nm_config_stock (codepanel,codeproduct,tier,content) VALUES
        ('legacy','fixture-plan','10-10','https://fixture.invalid/one'),
        ('legacy','fixture-plan','10-10','https://fixture.invalid/two'),
        ('legacy','fixture-plan','10-10','https://fixture.invalid/three')");
    $login = ['p039_' . bin2hex(random_bytes(5)), bin2hex(random_bytes(18))];
    $account = $pdo->quote($login[0]) . "@'%'";
    $pdo->exec("CREATE USER $account IDENTIFIED BY " . $pdo->quote($login[1]));
    $pdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE ON ' . PLAT039_DATABASE . ".* TO $account");
    $runtime = plat039Db(...$login);
    try {
        $runtime->exec('CREATE TABLE plat039_no_create (id INT)');
        throw new RuntimeException('Runtime principal unexpectedly has DDL access.');
    } catch (PDOException $error) {
        core043Check((int) $error->errorInfo[1] === 1142, 'The DML-only principal has no CREATE privilege.');
    }
    $reads = [];
    $readDdl = 0;
    for ($i = 0; $i < 9; $i++) {
        $read = plat039Worker($login, 'read');
        $readDdl += $read['ddl'];
        $reads[] = $read['ms'];
    }
    sort($reads, SORT_NUMERIC);
    printf("PLAT-039 cold lookup PHP %s / %s: %d attempts, %d DDL, %d reads/worker, available %d, median %.3f ms\n",
        PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn(), count($reads), $readDdl, $read['reads'], (int) ($read['result'][0]['cnt'] ?? 0), $reads[4]);
    if ($mode === '--read-baseline') {
        return;
    }
    core043Check($readDdl === 0 && (int) $read['result'][0]['cnt'] === 3, 'Cold installed lookup succeeds without DDL.');
    $races = ['checkout-race' => ['confirmed', true], 'legacy-checkout-race' => ['confirmed', false],
        'cancelled-checkout-race' => ['cancelled', true]];
    foreach ($races as $order => [$status, $recordStockMode]) {
        plat039Paid($pdo, $order, 'inv-' . $order, $legacy, 300, $status, recordStockMode: $recordStockMode);
        $before = plat039Effects($pdo);
        $outcome = plat039Worker($login, 'checkout-race', $order);
        core043Check($outcome['result'] === ['status' => 'manual_review', 'reason' => 'checkout_purchase_eligibility_unverified']
            && $outcome['notices'] === 0 && $outcome['ddl'] === 0 && $fixture->calls() === [] && plat039Effects($pdo) === $before
            && $pdo->query("SELECT national_net_status FROM marzban_panel WHERE id=2")->fetchColumn() === 'off_national_net',
            "Checkout drift on $order leaves no checkout, stock, provider or financial effect. " . json_encode($outcome));
        echo 'PLAT-039 checkout drift observation ' . json_encode(['order' => $order, 'ledger' => $before['wallet_ledger'],
            'worker' => $outcome], JSON_THROW_ON_ERROR) . "\n";
        $pdo->exec("UPDATE marzban_panel SET national_net_status='on_national_net' WHERE id=2");
    }
    plat039Paid($pdo, 'after-checkout-race', 'inv-after-checkout-race', $legacy, recordStockMode: false);
    $before = plat039Effects($pdo);
    $outcome = plat039Worker($login, 'after-checkout-race', 'after-checkout-race');
    $after = plat039Effects($pdo);
    $checkoutStatus = $pdo->query("SELECT status FROM checkout_order WHERE payment_order_id='after-checkout-race'")->fetchColumn();
    unset($before['checkout_order'], $after['checkout_order']);
    core043Check($outcome['result'] === ['status' => 'manual_review', 'reason' => Stock::REVIEW_REQUIRED]
        && $outcome['notices'] === 0 && $outcome['ddl'] === 0 && $fixture->calls() === [] && $after === $before
        && $checkoutStatus === 'awaiting_payment'
        && $pdo->query("SELECT national_net_status FROM marzban_panel WHERE id=2")->fetchColumn() === 'off_national_net',
        'The observed legacy stock mode survives checkout and prevents provider fallback after a later flag change. ' . json_encode($outcome));
    echo 'PLAT-039 after-checkout drift observation ' . json_encode(['checkout_status' => $checkoutStatus,
        'worker' => $outcome], JSON_THROW_ON_ERROR) . "\n";
    $pdo->exec("UPDATE marzban_panel SET national_net_status='on_national_net' WHERE id=2");
    $stockFixture = $pdo->prepare("INSERT INTO nm_config_stock (id,codepanel,codeproduct,tier,content) VALUES
        (?,'legacy','fixture-plan',?,?)");
    // Imported empty content may sort ahead of a usable row on a shelf.
    $stockFixture->execute([900, '10-10', " \t\n "]);
    $shelf = $pdo->prepare("INSERT INTO nm_stock_shelves (name,stock_codepanel,codeproduct,status) VALUES ('Fixture shelf','legacy','fixture-plan','active')");
    $shelf->execute();
    $pdo->prepare('UPDATE nm_config_stock SET shelf_id=? WHERE id=900')->execute([$pdo->lastInsertId()]);
    $stockFixture->execute([901, '50-60', 'https://fixture.invalid/another-tier']);
    core043Check(Inventory::nmStockHasAvailableForProduct($runtime, $legacy, PLAT039_PRODUCT), 'Usable inventory is visible alongside unsuitable rows.');
    if ($mode === '--checkout-race-evidence') {
        return;
    }

    $pdo->exec("ALTER TABLE nm_config_stock_log CHANGE payload broken_payload MEDIUMTEXT NULL");
    plat039Paid($pdo, 'partial', 'invoice-partial', $legacy, 300);
    $before = plat039Effects($pdo);
    $runtime->denyDdl = true;
    $actor = ['id' => '101', 'Balance' => 100000, 'agent' => 'f', 'maxbuyagent' => '0'];
    core043Check(plat039Worker($login, 'mini-app-partial') === [
        'status' => false, 'msg' => Stock::PURCHASE_UNAVAILABLE, 'obj' => [],
    ], 'Partial stock schema returns the typed refusal at the actual Mini App entry.');
    core043Check(Purchase::fundWalletInvoice($runtime, $actor, 'invoice-partial', $legacy['name_panel'],
        'alias-invoice-partial', 1600, '', 'fixture') === ['ok' => false, 'reason' => Stock::REVIEW_REQUIRED]
        && $runtime->ddlAttempts === 0 && $runtime->writeStatements === 0,
        'Partial stock schema stops direct funding before wallet effects.');
    plat038Hold(static fn () => Inventory::nmStockReserveForProduct($runtime, $legacy, PLAT039_PRODUCT, '101',
        'invoice-partial', 'paid_extend_national_stock'));
    $partial = plat039Worker($login, 'paid', 'partial');
    core043Check($partial['result']['status'] === 'manual_review' && $partial['ddl'] === 0 && $partial['notices'] === 0
        && plat039Effects($pdo) === $before && core046PaymentState($pdo, 'partial')['state'] === 'manual_review',
        'Partial stock schema holds mixed payment before checkout debit or delivery. ' . json_encode($partial));
    $pdo->exec("ALTER TABLE nm_config_stock_log CHANGE broken_payload payload MEDIUMTEXT NULL");
    $pdo->exec("ALTER TABLE nm_config_stock_log ENGINE=MyISAM");
    core043Check(!Inventory::verifyInstalled($runtime) && Inventory::nmStockCounts($runtime) === [], 'Incompatible engine blocks cold stock.');
    $pdo->exec("ALTER TABLE nm_config_stock_log ENGINE=InnoDB");
    $pdo->exec('RENAME TABLE nm_stock_shelves TO fixture_missing_shelves');
    try {
        plat039Paid($pdo, 'missing', 'invoice-missing', $legacy, 300);
        $before = plat039Effects($pdo);
        $missing = plat039Worker($login, 'paid', 'missing');
        core043Check($missing['result']['status'] === 'manual_review' && $missing['ddl'] === 0 && $missing['notices'] === 0
            && plat039Effects($pdo) === $before, 'Absent shelf definition holds the actual paid entry.');
    } finally {
        $pdo->exec('RENAME TABLE fixture_missing_shelves TO nm_stock_shelves');
    }

    RebeccaAccountClaims::install($pdo);
    foreach (['staged' => $staged, 'uncertain' => $legacy, 'changed' => $legacy] as $case => $panel) {
        plat039Paid($pdo, $case, 'invoice-' . $case, $panel, 300, $case === 'staged' ? 'cancelled' : 'confirmed', $case === 'uncertain');
    }
    $pdo->exec("UPDATE marzban_panel SET national_net_status='off_national_net' WHERE id=2");
    $before = plat039Effects($pdo);
    foreach (['staged', 'uncertain', 'changed'] as $case) {
        $held = plat039Worker($login, 'paid', $case);
        core043Check($held['result']['status'] === 'manual_review' && $held['ddl'] === 0 && $held['notices'] === 0
            && plat039Effects($pdo) === $before, 'Staged or previously uncertain paid stock keeps the original payment and checkout untouched.');
    }
    $pdo->exec("UPDATE marzban_panel SET national_net_status='on_national_net' WHERE id=2");
    plat038Invoice($pdo, 'inventory-order', $legacy, 'active');
    $pdo->exec("UPDATE invoice SET user_info='https://fixture.invalid/one',source_panel_code='legacy' WHERE id_invoice='inventory-order'");
    $direct = plat039Worker($login, 'inventory', 'inventory-order');
    core043Check($direct['result']['delivered'] && $direct['ddl'] === 0 && $direct['notices'] === 1, 'Direct lookup, reserve, release, deliver and replay run cold.');

    plat039Paid($pdo, 'paid-success', 'invoice-success', $legacy, 300);
    $success = plat039Worker($login, 'paid', 'paid-success');
    core043Check($success['result']['status'] === 'completed' && $success['ddl'] === 0 && $success['notices'] === 2
        && core045Invoice($pdo, 'invoice-success')['user_info'] === 'https://fixture.invalid/two',
        'Installed mixed paid stock delivers once and preserves its invoice.');
    $before = plat039Effects($pdo);
    $replay = plat039Worker($login, 'paid', 'paid-success');
    core043Check($replay['result']['status'] === 'already_completed' && $replay['notices'] === 0 && plat039Effects($pdo) === $before,
        'Completed replay leaves invoice, stock, checkout and financial history intact.');

    plat039Paid($pdo, 'lost-ack', 'invoice-lost-ack', $legacy);
    $lost = plat039Worker($login, 'paid', 'lost-ack', true);
    core043Check($lost['result']['status'] === 'manual_review' && $lost['notices'] === 1 && $lost['ddl'] === 0,
        'Lost notification acknowledgement keeps the allocated invoice for review without sending again.');
    $before = plat039Effects($pdo);
    $again = plat039Worker($login, 'paid', 'lost-ack', true);
    core043Check($again['notices'] === 0 && plat039Effects($pdo) === $before, 'Uncertain replay has no stock, wallet or notification effect.');

    plat039Paid($pdo, 'empty-stock', 'invoice-empty-stock', $legacy);
    core043Check(!Inventory::nmStockHasAvailableForProduct($runtime, $legacy, PLAT039_PRODUCT),
        'A different volume tier and an unfinished import do not advertise availability.');
    $refund = plat039Worker($login, 'paid', 'empty-stock');
    core043Check($refund['result']['status'] === 'refunded' && $refund['ddl'] === 0,
        'An installed but empty pool returns the existing single known refund.');
    $before = plat039Effects($pdo);
    plat039Worker($login, 'paid', 'empty-stock');
    core043Check(plat039Effects($pdo) === $before && $fixture->calls() === [], 'No provider calls or repeated financial effects.');
    $ledger = $pdo->query("SELECT direction, CAST(amount AS CHAR), id_order FROM wallet_ledger ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    core043Check($ledger === [['debit', '300', 'paid-success'], ['credit', '1300', 'empty-stock']],
        'Exactly one mixed wallet debit and one legacy empty-pool credit retain their original order IDs.');
    core043Check($pdo->query('SELECT status FROM nm_config_stock WHERE id IN (900,901) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
        === ['active', 'active'], 'Unsuitable rows stay in inventory without a reservation effect.');
    printf("PLAT-039 passed: paid %.3f ms / %d reads / %d writes completed, %.3f ms / %d reads / %d writes partial, 1 debit, 1 credit, 0 provider calls\n",
        $success['ms'], $success['reads'], $success['writes'], $partial['ms'], $partial['reads'], $partial['writes']);
} finally {
    if ($account !== null) {
        $pdo->exec("DROP USER IF EXISTS $account");
    }
    $fixture->stop();
}
}
