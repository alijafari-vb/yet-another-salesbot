<?php

declare(strict_types=1);

use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Panels\ManagePanel;

if (PHP_SAPI === 'cli-server') {
    $fixture = (string) getenv('CORE005_FIXTURE_STATE');
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-only'
        || (!preg_match('#^/api/user/(alice|legacy)$#D', $path) && $path !== '/api/users')) {
        http_response_code(400);
        return;
    }
    $state = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        file_put_contents($fixture . '.deleted', $path . PHP_EOL, FILE_APPEND);
        echo '{"status":true}';
        return;
    }
    if ($path === '/api/users') {
        echo json_encode(['users' => $state['listed'] ?? []], JSON_THROW_ON_ERROR);
        return;
    }
    http_response_code($state['code'] ?? 200);
    if (isset($state['after_read'])) {
        file_put_contents($fixture, json_encode($state['after_read'], JSON_THROW_ON_ERROR), LOCK_EX);
    }
    echo $state['raw'] ?? json_encode($state['body'], JSON_THROW_ON_ERROR);
    return;
}

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
if (!preg_match('/\Amysql:host=[a-z0-9.-]+;dbname=faoxima_core_005_[a-z0-9_]+;charset=utf8mb4\z/i', $dsn)) {
    throw new RuntimeException('Use an empty disposable faoxima_core_005_* database.');
}
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The refund evidence fixture requires an empty database.');
}
echo 'CORE-005 fixtures on PHP ', PHP_VERSION, ' / ', $pdo->query('SELECT VERSION()')->fetchColumn(), PHP_EOL;
$GLOBALS['setting'] = ['panel_curl_timeout' => 2];
$checks = 0;
$failures = [];
function check(bool $ok, string $test): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) {
        $failures[] = $test;
        fwrite(STDERR, "FAIL: $test\n");
    }
}

$socket = stream_socket_server('tcp://127.0.0.1:0');
$stateFile = tempnam(sys_get_temp_dir(), 'core005-');
if ($socket === false || $stateFile === false) {
    throw new RuntimeException('Unable to allocate Rebecca fixture.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$log = $stateFile . '.log';
$server = proc_open([PHP_BINARY, '-S', $address, __FILE__], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes, null, array_replace(getenv(), ['CORE005_FIXTURE_STATE' => $stateFile]));
if (!is_resource($server)) {
    unlink($stateFile);
    throw new RuntimeException('Unable to start Rebecca HTTP fixture.');
}
try {
    fclose($pipes[0]);
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $ready = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($ready !== false) {
            fclose($ready);
            break;
        }
        usleep(20000);
    }
    if ($attempt === 50) {
        throw new RuntimeException('Rebecca fixture did not start.');
    }

    $pdo->exec("CREATE TABLE marzban_panel (name_panel VARCHAR(40) PRIMARY KEY, type VARCHAR(20), url_panel VARCHAR(200), api_key VARCHAR(40))");
    $pdo->prepare("INSERT INTO marzban_panel VALUES ('fixture-panel', 'rebecca', ?, 'fixture-only')")->execute(['http://' . $address]);
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(40), Status VARCHAR(40),
        name_product VARCHAR(40), Service_location VARCHAR(40), Service_time VARCHAR(10), price_product INT,
        time_sell VARCHAR(40) DEFAULT '1700000000', discount_amount VARCHAR(40), discount_code VARCHAR(40), user_info TEXT)
        ENGINE=InnoDB DEFAULT COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40),
        username VARCHAR(40), description TEXT, status VARCHAR(25)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(40),
        status VARCHAR(20), type VARCHAR(30), value TEXT, price INT, time VARCHAR(40), output TEXT) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE wallet_ledger (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10),
        amount INT, balance_after INT, category VARCHAR(40), description TEXT, id_order VARCHAR(40), ref_table VARCHAR(40), ref_id VARCHAR(40))
        ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE nm_config_stock (assigned_invoice VARCHAR(40)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(20))");
    $pdo->exec("INSERT INTO setting VALUES ('off')");
    $pdo->exec("INSERT INTO user VALUES ('10', 1000)");
    $pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,Service_location,Service_time,price_product) VALUES
        ('new', '10', 'alice', 'active', 'plan', 'fixture-panel', '30', 100000),
        ('legacy', '10', 'legacy', 'active', 'plan', 'fixture-panel', '30', 80000)");
    $pdo->prepare("UPDATE invoice SET user_info = ? WHERE id_invoice = 'new'")
        ->execute([json_encode(['username' => 'alice', 'panel_user_id' => '46'], JSON_THROW_ON_ERROR)]);

    $provider = new ManagePanel();
    $invoice = SubscriptionRefunds::invoice($pdo, 'new');
    $id = SubscriptionRefunds::register($pdo, 'new', '10', 'fixture', '46')['id'];
    $valid = ['username' => 'alice', 'id' => 46, 'status' => 'active', 'data_limit' => 1000, 'used_traffic' => 250, 'expire' => time() + 16 * 86400];
    $set = static function (array $state) use ($stateFile): void {
        file_put_contents($stateFile, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    };
    $quote = static fn (): ?int => SubscriptionRefunds::automaticQuote($pdo, $invoice, SubscriptionRefunds::panelState($pdo, $provider, $invoice));

    $set(['body' => $valid]);
    $live = SubscriptionRefunds::panelState($pdo, $provider, $invoice);
    check(($live['rebecca_refund_evidence']['usage_bytes'] ?? null) === 250 && $live['used_traffic'] === 250,
        'DataUser carries positive usage evidence alongside its legacy display value');
    $amount = $quote();
    check(is_int($amount) && $amount >= 40000 && $amount < 40010, 'Verified positive usage keeps the existing traffic/time formula');

    $cases = [
        'missing usage' => ['body' => array_diff_key($valid, ['used_traffic' => true])],
        'zero or masked usage' => ['body' => array_replace($valid, ['used_traffic' => 0, 'lifetime_used_traffic' => 0])],
        'string usage' => ['body' => array_replace($valid, ['used_traffic' => '250'])],
        'negative usage' => ['body' => array_replace($valid, ['used_traffic' => -2])],
        'missing quota' => ['body' => array_diff_key($valid, ['data_limit' => true])],
        'malformed quota' => ['body' => array_replace($valid, ['data_limit' => '1000'])],
        'missing time' => ['body' => array_diff_key($valid, ['expire' => true])],
        'malformed time' => ['body' => array_replace($valid, ['expire' => 2.5])],
        'already expired without usage' => ['body' => array_replace($valid, ['expire' => time() - 10, 'used_traffic' => 0])],
        'on hold without untouched proof' => ['body' => array_replace($valid, ['status' => 'on_hold', 'used_traffic' => 0])],
        'wrong account' => ['body' => array_replace($valid, ['username' => 'Alice'])],
        'different account ID' => ['body' => array_replace($valid, ['id' => 47])],
        'no account ID' => ['body' => array_diff_key($valid, ['id' => true])],
        'malformed read' => ['raw' => '<fixture>'],
    ];
    foreach ($cases as $label => $case) {
        $set($case);
        check($quote() === null, "Unknown evidence requires a manual quote: $label");
        // Approving zero must be just as safe as approving a stale positive amount.
        $result = SubscriptionRefunds::approve($pdo, $provider, $id, $label === 'already expired without usage' ? 0 : (int) $amount, true);
        check(in_array($result['status'], ['manual_amount_required', 'review_required'], true), "Fresh approval refuses: $label");
    }
    check(SubscriptionRefunds::request($pdo, $id)['status'] === 'waiting'
        && SubscriptionRefunds::request($pdo, $id)['refund_amount'] === null
        && !file_exists($stateFile . '.deleted') && (int) $pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 0
        && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 1000, 'Unknown evidence makes no mutation, claim or ledger entry');

    $unstable = array_replace($valid, ['expire' => null]);
    $set(['body' => $unstable, 'after_read' => ['body' => array_replace($unstable, ['used_traffic' => 0])]]);
    check(SubscriptionRefunds::approve($pdo, $provider, $id, 75000, true)['status'] === 'manual_amount_required'
        && SubscriptionRefunds::request($pdo, $id)['status'] === 'waiting'
        && SubscriptionRefunds::request($pdo, $id)['refund_amount'] === null
        && !file_exists($stateFile . '.deleted'), 'Evidence lost after the initial check restores the unstarted request');

    // Modern Rebecca omits ID on the detail read. Its exact account can be looked up by the existing live list path.
    $set(['body' => array_replace(array_diff_key($valid, ['id' => true]), ['expire' => null]),
        'listed' => [['username' => 'alice', 'id' => 46]]]);
    $amount = $quote();
    $outcome = SubscriptionRefunds::approve($pdo, $provider, $id, (int) $amount, true);
    check(is_int($amount) && $outcome['status'] === 'refunded' && ($outcome['amount'] ?? null) === $amount,
        'Real approval settles once with verified usage and a live exact account ID');
    check(SubscriptionRefunds::approve($pdo, $provider, $id, (int) $amount, true)['status'] === 'closed'
        && (int) $pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 1,
        'Duplicate approval remains closed and posts at most one ledger entry');

    $legacy = SubscriptionRefunds::register($pdo, 'legacy', '10', 'fixture legacy', null)['id'];
    $set(['body' => array_replace($valid, ['username' => 'legacy', 'id' => 51])]);
    check(SubscriptionRefunds::approve($pdo, $provider, $legacy, 32000, true)['status'] === 'review_required'
        && SubscriptionRefunds::request($pdo, $legacy)['status'] === 'waiting',
        'An automatic approval cannot bind an unverified legacy request to a newly discovered account');
    $pdo->prepare("UPDATE cancel_service SET status = 'processing', refund_amount = 12345, panel_user_id = '51' WHERE id = ?")->execute([$legacy]);
    check(SubscriptionRefunds::approve($pdo, $provider, $legacy, 0)['status'] === 'review_required'
        && (int) SubscriptionRefunds::request($pdo, $legacy)['refund_amount'] === 12345,
        'Live legacy processing request requires review without retrying deletion or changing the stored amount');
    $set(['code' => 404, 'body' => ['detail' => 'Not found']]);
    check(SubscriptionRefunds::approve($pdo, $provider, $legacy, 0)['status'] === 'review_required',
        'A generic 404 cannot authorize legacy recovery');
    $set(['code' => 404, 'body' => ['detail' => 'User not found']]);
    $recovered = SubscriptionRefunds::approve($pdo, $provider, $legacy, 0);
    check($recovered['status'] === 'refunded' && ($recovered['amount'] ?? null) === 12345
        && (int) $pdo->query("SELECT amount FROM wallet_ledger WHERE ref_id = 'legacy'")->fetchColumn() === 12345,
        'Confirmed absent legacy account reconciles once at the recorded amount');
    check(file($stateFile . '.deleted', FILE_IGNORE_NEW_LINES) === ['/api/user/alice'],
        'Only the freshly approved account was remotely removed');
} finally {
    proc_terminate($server);
    proc_close($server);
    foreach ([$stateFile, $stateFile . '.deleted', $log] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

if ($failures !== []) {
    throw new RuntimeException(count($failures) . " of $checks refund evidence assertions failed.");
}
echo "CORE-005 refund evidence and approval passed ($checks assertions).\n";
