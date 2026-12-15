<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;
use Faoxima\Services\Subscriptions\SubscriptionAccess;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionCleanup;

require_once __DIR__ . '/core-043-manual-subscription-rename.php';
require_once __DIR__ . '/rel-038-install-upgrade-rehearsal.php';

const LEGACY_CLAIMS_SCHEMA = 'faoxima_rebecca_legacy_claims';

$pdo = core043Pdo(LEGACY_CLAIMS_SCHEMA);
requireFixture($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Legacy fixture database must be empty.');
$root = dirname(__DIR__, 2);
$stage = sys_get_temp_dir() . '/legacy-claims-' . bin2hex(random_bytes(6));
requireFixture(mkdir($stage, 0700), 'Could not stage legacy fixture.');
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
$fixture = new Core041RebeccaFixture();
try {
    stageInstaller($root, $stage);
    $db = ['name' => LEGACY_CLAIMS_SCHEMA, 'host' => '127.0.0.1', 'username' => (string) getenv('FAOXIMA_TEST_DB_USER'),
        'password' => (string) getenv('FAOXIMA_TEST_DB_PASSWORD')];
    $install = migrate($stage, $db);
    requireFixture($install['ok'] && $install['exit'] === 0, 'Legacy fixture schema installation failed: ' . $install['message']);
    requireFixture(mkdir($stage . '/scripts', 0700), 'Could not stage the maintenance scripts.');
    foreach (['rebecca-claims-maintenance.php', 'rebecca-legacy-claims.php', 'rebecca-legacy-backup.php',
        'rebecca-legacy-manual-diagnostic.php', 'rebecca-legacy-holds.php'] as $file) {
        copyFixture("$root/scripts/$file", "$stage/scripts/$file");
    }
    requireFixture(mkdir("$stage/sub", 0700), 'Could not stage the subscription endpoint.');
    copyFixture("$root/sub/index.php", "$stage/sub/index.php");
    copyFixture("$root/panels.php", "$stage/panels.php");
    $pdo->prepare("INSERT INTO marzban_panel (code_panel,name_panel,type,status,url_panel,api_key,on_hold_test)
        VALUES ('legacy','Legacy Rebecca','rebecca','active',?,'fixture-only','0')")->execute([$fixture->origin]);
    $panel = $pdo->query("SELECT * FROM marzban_panel WHERE code_panel='legacy'")->fetch(PDO::FETCH_ASSOC);
    Claims::install($pdo);
    SubscriptionAccess::ensureTokenColumn($pdo);
    $config = "<?php\n";
    foreach (['dbname' => 'name', 'dbhost' => 'host', 'usernamedb' => 'username', 'passworddb' => 'password'] as $var => $key) {
        $config .= '$' . $var . ' = ' . var_export($db[$key], true) . ";\n";
    }
    file_put_contents("$stage/config.php", $config . <<<'PHP'
$pdo = new PDO("mysql:host=$dbhost;dbname=$dbname;charset=utf8mb4", $usernamedb, $passworddb, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
PHP);
    $run = static function (string $mode, int $exit, ?string $status = null, array $extra = []) use ($stage): array {
        $audit = in_array($mode, ['--legacy-audit', '--legacy-manual-delivery-audit'], true)
            || str_starts_with($mode, '--legacy-backup-audit=') || str_starts_with($mode, '--legacy-manual-delivery-audit=');
        $args = $audit ? [$mode] : ['--expected-schema=' . LEGACY_CLAIMS_SCHEMA, $mode];
        $proc = proc_open([PHP_BINARY, "$stage/scripts/rebecca-claims-maintenance.php", ...$args, ...$extra],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $stage);
        requireFixture(is_resource($proc), 'Could not launch the maintenance fixture.');
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $result = proc_close($proc);
        $report = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        requireFixture($result === $exit && ($report['status'] ?? null) === $status,
            'Unexpected maintenance status: ' . $out . ' stderr: ' . $errors);
        requireFixture(!str_contains($out, 'fixture-only') && !str_contains($out, 'invoice-legacy')
            && !str_contains($out, 'http') && !str_contains($out, '9007199254740993'), 'Report leaked private evidence.');
        return $report;
    };
    $link = static fn (string $name, string $token): string => "https://sub.example.test/sub/$name/$token";
    $a = '23ca823fd1c44073b812e01ac5f78fc2';
    $b = 'd2e6d83089984e87bad14905177259fb';
    $c = 'a73ca1f4cb9c44edb0d1b3d17930bf3d';
    $save = $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,notifctions,user_info,price_product,time_sell)
        VALUES (?,'101',?,'Legacy Rebecca',?,'{}',?,'00200','1700000000')");
    $cache = ['subscription_url' => $link('invoice-legacy', $a), 'other' => ['kept' => true]];
    $save->execute(['A-legacy', 'invoice-legacy', 'active', json_encode($cache, JSON_THROW_ON_ERROR)]);
    $save->execute(['B-legacy', 'second-legacy', 'disabledn', json_encode(['panel_user_id' => '44',
        'subscription_url' => "https://sub.example.test/custom/prefix/$b"], JSON_THROW_ON_ERROR)]);
    $save->execute(['C-retired', 'history-only', 'removebyadmin', '']);
    $save->execute(['D-cleaned', 'time-cleaned', 'removeTime', '']);
    $save->execute(['E-cleaned', 'volume-cleaned', 'removevolume', '']);
    $save->execute(['F-draft', 'empty-draft', 'Unpaid', '']);
    core043Seed($pdo, '1111111111111111', '45', 'manual-legacy');
    $pdo->prepare("UPDATE admin_manual_subscription SET panel_code='legacy',panel_name='Legacy Rebecca',link=? WHERE id='1111111111111111'")
        ->execute(["https://sub.example.test/custom/$c"]);
    $pdo->exec("UPDATE admin_manual_sale SET panel_code='legacy',panel_name='Legacy Rebecca' WHERE id='1111111111111111'");
    $pdo->exec("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,source_invoice,created_at)
        VALUES ('2222222222222222','legacy','Legacy Rebecca','invoice-legacy','A-legacy',1)");

    $remote = static fn (string $id, string $name, string $credential): array => ['id' => $id, 'username' => $name,
        'status' => 'active', 'expire' => 2100000000, 'data_limit' => 10485760, 'used_traffic' => 0, 'created_at' => '2023-11-14T22:13:20Z',
        'subscription_urls' => ['username-key' => "/sub/$name/$credential"]];
    $routes = [
        '/api/user/empty-draft' => [404, '{"detail":"User not found"}'],
        '/api/user/invoice-legacy' => [200, json_encode($remote('9007199254740993', 'invoice-legacy', $a), JSON_THROW_ON_ERROR)],
        '/api/users/by-id/9007199254740993' => [200, json_encode($remote('9007199254740993', 'invoice-legacy', $a), JSON_THROW_ON_ERROR)],
        '/api/users/by-id/44' => [200, json_encode($remote('44', 'second-legacy', $b), JSON_THROW_ON_ERROR)],
        '/api/users/by-id/45' => [200, json_encode($remote('45', 'manual-legacy', $a) + ['subadress' => $c], JSON_THROW_ON_ERROR)],
    ];
    $fixture->set($routes);
    $snapshot = static fn (string $table, string $id): array =>
        $pdo->query("SELECT * FROM $table ORDER BY $id")->fetchAll(PDO::FETCH_ASSOC);
    $invoice = static fn (): array => $pdo->query("SELECT * FROM invoice WHERE id_invoice='A-legacy'")->fetch(PDO::FETCH_ASSOC);
    $openingInvoices = $snapshot('invoice', 'id_invoice');
    $claims = Claims::forInvoice($pdo, $invoice());
    requireFixture($claims !== null, 'Existing empty claim table must activate the real V1 guard.');
    try {
        $claims->presentationUser($invoice());
        throw new RuntimeException('An empty ledger unexpectedly permitted a legacy invoice.');
    } catch (InvalidArgumentException $error) {
        requireFixture($error->getMessage() === 'rebecca_claim_unverified', 'Expected the original empty-ledger failure.');
    }

    $plan = $run('--legacy-plan', 5, 'ready');
    requireFixture($plan['outcomes'] === ['confirmed' => 0, 'ready' => 3, 'historical' => 3, 'unfunded_drafts' => 1, 'blocked' => 0]
        && $plan['total'] === ['invoice' => 6, 'manual' => 1, 'linked_manual' => 1], 'Incorrect historical partition.');
    requireFixture($run('--legacy-audit', 0) === ['migratable' => 3, 'already_confirmed' => 0, 'historical' => 3,
        'unfunded_drafts' => 1, 'blocked_reasons' => []], 'Audit must expose only aggregate evidence.');
    $run('--legacy-audit --apply', 2, 'invalid_arguments');
    requireFixture($snapshot('rebecca_account_claim', 'owner_id') === [] && $snapshot('invoice', 'id_invoice') === $openingInvoices,
        'Read-only plan changed installed rows.');
    $run('--legacy-apply=' . str_repeat('0', 64), 3, 'plan_changed');

    $normalPlan = $plan;
    $aliasPath = '/api/user/invoice-legacy';
    $linkedPath = '/api/users/by-id/9007199254740993';
    $routes[$aliasPath] = [409, '{"detail":"Username has been reassigned. Use the user ID."}'];
    $fixture->set($routes);
    requireFixture($run('--legacy-plan', 3, 'blocked')['reasons'] === ['provider_read_failed' => 1],
        'An alias conflict alone must not migrate an invoice.');

    $pdo->exec("UPDATE admin_manual_subscription SET provider_id='9007199254740993' WHERE id='2222222222222222'");
    $pdo->exec("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
        VALUES ('2222222222222222','2222222222222222','101','legacy','Legacy Rebecca','invoice-legacy',5,30,123,0,'delivered',1000,1000)");
    $openingSales = $snapshot('admin_manual_sale', 'id');
    $openingManual = $snapshot('admin_manual_subscription', 'id');
    $fixture->set(array_replace($routes, [$aliasPath => [409, '{"detail":"Other conflict"}']]));
    $fixture->clearCalls();
    requireFixture($run('--legacy-plan', 3, 'blocked')['reasons'] === ['provider_read_failed' => 1]
        && !in_array(['GET', $linkedPath], $fixture->calls(), true),
        'An unrecognized provider response must not trigger the linked delivery path.');

    $fixture->set($routes);
    $plan = $run('--legacy-plan', 5, 'ready');
    requireFixture($plan['outcomes'] === $normalPlan['outcomes'] && $plan['digest'] !== $normalPlan['digest'],
        'The verified delivery must be included in the migration plan evidence.');
    $run('--legacy-apply=' . $normalPlan['digest'], 3, 'plan_changed');

    $fixture->set(array_replace($routes, [$linkedPath =>
        [200, json_encode($remote('9007199254740993', 'invoice-legacy', $c), JSON_THROW_ON_ERROR)]]));
    $blocked = $run('--legacy-apply=' . $plan['digest'], 3, 'blocked');
    requireFixture($blocked['reasons'] === ['historical_credential_conflict' => 1], 'A changed provider credential must block the whole batch.');
    requireFixture($snapshot('rebecca_account_claim', 'owner_id') === [], 'Rejected batch wrote a claim.');
    $recreated = array_replace($remote('9007199254740993', 'invoice-legacy', $a), ['created_at' => '2024-01-01T00:00:00Z']);
    $fixture->set(array_replace($routes, ['/api/users/by-id/9007199254740993' => [200, json_encode($recreated, JSON_THROW_ON_ERROR)]]));
    requireFixture($run('--legacy-plan', 3, 'blocked')['reasons'] === ['historical_creation_unverified' => 1],
        'A newer provider account must not inherit the legacy owner.');
    $fixture->set($routes);

    $pdo->exec("CREATE TRIGGER fixture_fail_legacy_claim BEFORE INSERT ON rebecca_account_claim
        FOR EACH ROW BEGIN IF NEW.provider_id='44' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END");
    $run('--legacy-apply=' . $plan['digest'], 4, 'maintenance_failed');
    $pdo->exec("DROP TRIGGER fixture_fail_legacy_claim");
    requireFixture($snapshot('rebecca_account_claim', 'owner_id') === [] && $snapshot('invoice', 'id_invoice') === $openingInvoices,
        'A partial claim write or projection survived transaction rollback.');

    $holds = [];
    for ($i = 1; $i <= 5; $i++) {
        $name = "hold-review-$i";
        $id = "hold-fixture-$i";
        $absent = $i === 5;
        $trialRetired = $i >= 3;
        $save->execute([$id, $name, $trialRetired ? ($i === 4 ? 'send_on_hold' : 'disabled') : 'active', $absent ? json_encode(['panel_user_id' => '75',
            'subscription_url' => $link($name, $a)], JSON_THROW_ON_ERROR) : '{}']);
        $holds[] = ['invoice_id' => $id, 'customer_id' => '101', 'panel_id' => (string) $panel['id'], 'username' => $name,
            'reason' => $absent ? 'provider_account_not_found' : 'historical_credential_missing',
            'continuity' => $trialRetired ? 'retired_trial' : 'existing_direct_connection',
            'receipt_sha256' => hash('sha256', "receipt-$i")];
        if ($trialRetired) {
            $pdo->prepare("UPDATE invoice SET price_product='0' WHERE id_invoice=?")->execute([$id]);
            $pdo->prepare("INSERT INTO test_account_reservation
                (user_id,code_panel,quota_mode,state,id_invoice,username,source,created_at,updated_at)
                VALUES ('101','legacy','unlimited','delivered',?,?,'bot',1700000000,1700000001)")->execute([$id,$name]);
        }
    }
    $absent = [404, '{"detail":"User not found"}'];
    $disabledTrial = array_replace($remote('74', 'hold-review-4', $a), ['status' => 'disabled']);
    $stageRoutes = $routes + ['/api/user/hold-review-3' => $absent, '/api/user/hold-review-5' => $absent, '/api/users/by-id/75' => $absent,
        '/api/user/hold-review-4' => [200, json_encode($disabledTrial, JSON_THROW_ON_ERROR)]];
    $fixture->set($stageRoutes);
    $beforeStage = $snapshot('invoice', 'id_invoice');
    $manifestPath = "$stage/continuity.json";
    $stageArgs = ['--legacy-hold-file=' . $manifestPath];
    $writeManifest = static function (array $invoices) use ($manifestPath): void {
        file_put_contents($manifestPath, json_encode(['format' => 'yasb-rebecca-continuity-v1', 'schema' => LEGACY_CLAIMS_SCHEMA,
            'invoices' => $invoices], JSON_THROW_ON_ERROR));
        chmod($manifestPath, 0600);
    };
    $writeManifest(array_slice($holds, 0, 4));
    requireFixture($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons'] === ['provider_account_not_found' => 1],
        'A missing continuity receipt must block the whole stage.');
    $wrongOwner = $holds;
    $wrongOwner[0]['customer_id'] = '999';
    $writeManifest($wrongOwner);
    requireFixture($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons'] ===
        ['historical_credential_missing' => 1, 'hold_manifest_not_matched' => 1],
        'A continuity receipt must bind to the exact customer and invoice.');
    $writeManifest($holds);
    chmod($manifestPath, 0644);
    $run('--legacy-plan', 2, 'hold_manifest_not_private', $stageArgs);
    chmod($manifestPath, 0600);
    $pdo->exec("UPDATE invoice SET price_product='100' WHERE id_invoice='hold-fixture-4'");
    requireFixture(isset($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons']['hold_manifest_not_matched']),
        'A positive recorded trial price must block a retirement disposition.');
    $pdo->exec("UPDATE invoice SET price_product='0' WHERE id_invoice='hold-fixture-4'");
    $pdo->exec("INSERT INTO Payment_report (id_user,id_order,id_invoice,price,Payment_Method,payment_Status,source)
        VALUES ('101','trial-paid-fixture','hold-fixture-4','100','wallet','paid','bot')");
    requireFixture(isset($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons']['hold_manifest_not_matched']),
        'A trial with recorded payment evidence must block retirement even if its price is zero.');
    $pdo->exec("DELETE FROM Payment_report WHERE id_order='trial-paid-fixture'");
    $pdo->exec("UPDATE test_account_reservation SET code_panel='wrong' WHERE id_invoice='hold-fixture-4'");
    requireFixture(isset($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons']['hold_manifest_not_matched']),
        'A mismatched trial reservation must block a retirement disposition.');
    $pdo->exec("UPDATE test_account_reservation SET code_panel='legacy' WHERE id_invoice='hold-fixture-4'");
    $fixture->set(array_replace($stageRoutes, ['/api/user/hold-review-4' => [200,
        json_encode(array_replace($disabledTrial, ['status' => 'on_hold']), JSON_THROW_ON_ERROR)]]));
    requireFixture(isset($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons']['hold_manifest_not_matched']),
        'A live held provider account must not be retired by the migration.');
    $fixture->set(array_replace($stageRoutes, ['/api/user/hold-review-3' => [409,
        '{"detail":"Username has been reassigned. Use the user ID."}']]));
    requireFixture(isset($run('--legacy-plan', 3, 'blocked', $stageArgs)['reasons']['hold_manifest_not_matched']),
        'A reused trial alias must not be accepted as lifecycle evidence.');
    $fixture->set($stageRoutes);
    $stagedPlan = $run('--legacy-plan', 5, 'staged_ready', $stageArgs);
    requireFixture($stagedPlan['outcomes']['held'] === 5 && $stagedPlan['outcomes']['ready'] === 3
        && ($stagedPlan['held_dispositions']['retired_trial'] ?? null) === 3
        && !str_contains(json_encode($stagedPlan, JSON_THROW_ON_ERROR), 'hold-fixture-'),
        'The staged plan must count but never expose the held invoices.');
    $changedReceipt = $holds;
    $changedReceipt[0]['receipt_sha256'] = hash('sha256', 'changed test receipt');
    $writeManifest($changedReceipt);
    $run('--legacy-apply=' . $stagedPlan['digest'], 3, 'plan_changed', $stageArgs);
    $writeManifest($holds);
    $fixture->set(array_replace($stageRoutes, ['/api/user/hold-review-5' => [200, json_encode($remote('76', 'hold-review-5', $a))]]));
    requireFixture(isset($run('--legacy-apply=' . $stagedPlan['digest'], 3, 'blocked', $stageArgs)['reasons']['hold_manifest_not_matched'])
        && $snapshot('rebecca_account_claim', 'owner_id') === [] && $beforeStage === $snapshot('invoice', 'id_invoice'),
        'Changed provider evidence must block the stage before writes.');
    $fixture->set($stageRoutes);
    $fixture->clearCalls();
    $applied = $run('--legacy-apply=' . $stagedPlan['digest'], 0, 'staged_applied', $stageArgs);
    requireFixture($applied['migrated'] === 3 && $applied['outcomes']['held'] === 5
        && array_filter($fixture->calls(), static fn (array $call): bool => $call[0] !== 'GET') === [],
        'Stage apply must only write verified claims locally and avoid all provider mutations.');
    requireFixture($run('--legacy-plan', 0, 'staged_covered', $stageArgs)['outcomes']['confirmed'] === 3,
        'Staged coverage must reconcile verified and held invoices after apply.');
    $heldAfter = array_values(array_filter($snapshot('invoice', 'id_invoice'), static fn (array $row): bool => str_starts_with($row['id_invoice'], 'hold-')));
    $heldBefore = array_values(array_filter($beforeStage, static fn (array $row): bool => str_starts_with($row['id_invoice'], 'hold-')));
    requireFixture($heldAfter === $heldBefore && count($snapshot('rebecca_account_claim', 'owner_id')) === 3,
        'A held invoice was changed or acquired a claim.');

    $feed = static function (string $token) use ($stage): array {
        $code = <<<'PHP'
$_SERVER['REQUEST_URI'] = '/sub/' . $argv[1];
$_SERVER['SCRIPT_NAME'] = '/sub/index.php';
ob_start();
require 'sub/index.php';
$body = ob_get_clean();
echo json_encode(['status' => http_response_code(), 'body' => $body], JSON_THROW_ON_ERROR);
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $code, $token],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $stage);
        requireFixture(is_resource($proc), 'Could not launch the subscription endpoint fixture.');
        $out = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        requireFixture(proc_close($proc) === 0 && $error === '', 'Subscription endpoint failed: ' . $error);
        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    };
    $fixture->clearCalls();
    requireFixture($feed('hold-fixture-1') === ['status' => 503, 'body' => '']
        && $feed('missing-fixture') === ['status' => 404, 'body' => ''] && $fixture->calls() === [],
        'A held or missing invoice must produce no provider request or credential.');
    requireFixture((SubscriptionInvoice::stagedPresentation($pdo, $heldAfter[0], $panel)['ownership_review'] ?? null) === true
        && SubscriptionCleanup::process($pdo, new \stdClass(), $heldAfter[0], 'rebecca', [], []) === 'skipped'
        && $fixture->calls() === [], 'Held invoices must retain local details and be skipped before cleanup.');
    $rawFeed = $remote('9007199254740993', 'invoice-legacy', $a) + ['links' => ['vless://fixture-link']];
    $infoPath = '/sub/invoice-legacy/' . $a . '/info';
    $configFile = 'https://fixture.test/ovpn/fake.ovpn';
    $fixture->set(array_replace($stageRoutes, [$linkedPath => [200, json_encode($rawFeed, JSON_THROW_ON_ERROR)],
        $infoPath => [200, json_encode(['openvpn' => ['profiles' => [['download_url' => $configFile]]]], JSON_THROW_ON_ERROR)]]));
    requireFixture($feed('A-legacy') === ['status' => 200, 'body' => "vless://fixture-link\r\r" . $configFile . '#OpenVPN']
        && $fixture->calls() === [['GET', $linkedPath], ['GET', $infoPath]],
        'Existing feed links must preserve provider configurations without username lookup.');
    $rotatedToken = 'fx_' . str_repeat('a', 44);
    $pdo->prepare("UPDATE invoice SET subscription_token=? WHERE id_invoice='A-legacy'")->execute([$rotatedToken]);
    $fixture->clearCalls();
    requireFixture($feed('A-legacy') === ['status' => 404, 'body' => ''] && $fixture->calls() === []
        && $feed($rotatedToken)['status'] === 200, 'A rotated token must revoke the historical feed URL.');
    $pdo->exec("UPDATE invoice SET subscription_token=NULL WHERE id_invoice='A-legacy'");
    $pdo->exec("DELETE FROM test_account_reservation WHERE id_invoice LIKE 'hold-fixture-%'");
    $pdo->exec("DELETE FROM invoice WHERE id_invoice LIKE 'hold-fixture-%'");
    $fixture->set($routes);

    requireFixture($run('--legacy-plan', 0, 'covered')['outcomes']['confirmed'] === 3, 'Post-migration coverage check failed.');
    $run('--legacy-apply=' . $plan['digest'], 3, 'plan_changed');
    $fixture->clearCalls();
    $evidence = $claims->invoiceEvidence($invoice());
    $presented = $claims->presentationUser($invoice());
    requireFixture($evidence['actor'] === '101' && $evidence['id'] === '9007199254740993'
        && $presented['panel_user_id'] === $evidence['id'] && $fixture->calls() === [['GET', $linkedPath]],
        'Runtime failed to resolve the migrated invoice by ID without the ambiguous alias.');
    $manual = $snapshot('admin_manual_subscription', 'id')[0];
    requireFixture(Claims::forPanel($pdo, $panel)->manualEvidence($manual)['id'] === '45', 'Runtime could not resolve the manual owner.');
    requireFixture($claims->presentationIds([$invoice()]) === ['A-legacy' => '9007199254740993'], 'Listing cannot show the exact migrated ID.');
    $closingInvoices = $snapshot('invoice', 'id_invoice');
    $newCache = json_decode($closingInvoices[0]['user_info'], true, flags: JSON_THROW_ON_ERROR);
    requireFixture(array_intersect_key($newCache, $cache) === $cache, 'Prior cache fields were lost.');
    foreach ($closingInvoices as $index => &$row) {
        $row['user_info'] = $openingInvoices[$index]['user_info'];
    }
    unset($row);
    requireFixture($closingInvoices === $openingInvoices && $snapshot('admin_manual_sale', 'id') === $openingSales
        && $snapshot('admin_manual_subscription', 'id') === $openingManual,
        'Migration changed financial, historical or other unrelated invoice data.');

    $save->execute(['Z-name-only', 'name-only', 'active', '{"panel_user_id":"46"}']);
    $blocked = $run('--legacy-plan', 3, 'blocked');
    requireFixture($blocked['reasons'] === ['historical_credential_missing' => 1] && !isset($blocked['digest']),
        'Name or cached ID alone must not qualify as historical proof.');
    $save->execute(['Y-processing', 'processing-only', 'processing', '']);
    $save->execute(['P-unpaid', 'payment-present', 'unpaid', '']);
    $pdo->exec("INSERT INTO Payment_report (id_user, id_order, id_invoice, price, Payment_Method, payment_Status, source)
        VALUES ('101','legacy-pending-order','getconfigafterpay|payment-present','200','wallet','pending','bot')");
    $save->execute(['Q-unpaid', 'checkout-present', 'unpaid', '']);
    $pdo->exec("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,target,meta,created_at,updated_at)
        VALUES ('fixture-checkout','101','getconfigafterpay','getconfigafterpay|checkout-present','checkout-present','{}',1,1)");
    $save->execute(['R-unpaid', 'stock-history', 'unpaid', '']);
    $pdo->exec("INSERT INTO nm_config_stock_log (id_user,id_invoice,action) VALUES ('101','R-unpaid','delivered')");
    $save->execute(['S-unpaid', 'checkout-closed', 'unpaid', '']);
    $pdo->exec("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,target,meta,created_at,updated_at,status)
        VALUES ('closed-checkout','101','getconfigafterpay','getconfigafterpay|checkout-closed','checkout-closed','{}',1,1,'expired')");
    $save->execute(['T-unpaid', 'checkout-debited', 'unpaid', '']);
    $pdo->exec("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,target,meta,created_at,updated_at,status)
        VALUES ('debited-checkout','101','getconfigafterpay','getconfigafterpay|checkout-debited','checkout-debited','{}',1,1,'expired')");
    $pdo->exec("INSERT INTO wallet_ledger (id_user,direction,amount,category,ref_table,ref_id)
        VALUES ('101','debit',100,'checkout','checkout_order','debited-checkout')");
    $save->execute(['X-unpaid', 'remote-present', 'unpaid', '']);
    $fixture->set(array_replace($routes, [
        '/api/users/by-id/44' => [404, '{"detail":"User not found"}'],
        '/api/user/second-legacy' => [200, json_encode($remote('47', 'second-legacy', $b), JSON_THROW_ON_ERROR)],
        '/api/users/by-id/45' => [503, '{"detail":"Fixture unavailable"}'],
        '/api/users/by-id/46' => [200, json_encode($remote('46', 'name-only', $a), JSON_THROW_ON_ERROR)],
        '/api/user/payment-present' => [404, '{"detail":"User not found"}'],
        '/api/user/checkout-present' => [404, '{"detail":"User not found"}'],
        '/api/user/checkout-closed' => [404, '{"detail":"User not found"}'],
        '/api/user/checkout-debited' => [404, '{"detail":"User not found"}'],
        '/api/user/stock-history' => [404, '{"detail":"User not found"}'],
        '/api/user/remote-present' => [200, json_encode($remote('54', 'remote-present', $c), JSON_THROW_ON_ERROR)],
    ]));
    $audit = $run('--legacy-audit', 0);
    requireFixture($audit === ['migratable' => 0, 'already_confirmed' => 1, 'historical' => 3,
        'unfunded_drafts' => 2,
        'blocked_reasons' => ['historical_credential_missing' => 1, 'invoice_status_requires_review_processing' => 1,
            'provider_account_not_found' => 1, 'provider_read_failed' => 1, 'unpaid_local_evidence_requires_review' => 4,
            'unpaid_provider_absence_unverified' => 1],
        'review' => [
            ['reason' => 'historical_credential_missing', 'evidence' => ['local_provider_id_present', 'historical_link_absent', 'by_id_identity_visible'], 'count' => 1],
            ['reason' => 'provider_account_not_found', 'evidence' => ['local_provider_id_present', 'by_id_absent', 'by_alias_different_id'], 'count' => 1],
            ['reason' => 'provider_read_failed', 'evidence' => ['local_provider_id_present', 'by_id_upstream_failed'], 'count' => 1],
            ['reason' => 'unpaid_local_evidence_requires_review', 'evidence' => ['checkout_open_or_linked', 'local_provider_id_unavailable', 'by_alias_absent'], 'count' => 2],
            ['reason' => 'unpaid_local_evidence_requires_review', 'evidence' => ['payment_open_or_unclassified', 'local_provider_id_unavailable', 'by_alias_absent'], 'count' => 1],
            ['reason' => 'unpaid_local_evidence_requires_review', 'evidence' => ['stock_history', 'local_provider_id_unavailable', 'by_alias_absent'], 'count' => 1],
        ]], 'Audit must report safe aggregate causes for blocked orders and provider identities: ' . json_encode($audit));
    requireFixture(array_filter($fixture->calls(), static fn (array $call): bool => $call[0] !== 'GET'
        || $call[1] === '/api/user/name-only') === [],
        'Migration used an unexpected Rebecca call.');

    $backup = "$stage/private-backup";
    requireFixture(mkdir($backup, 0700), 'Could not create fixture backup directory.');
    $pastCache = json_encode(['panel_user_id' => '46', 'subscription_url' => $link('name-only', $a),
        'private_note' => "fixture quote ' and escaped \\ field"], JSON_THROW_ON_ERROR);
    $tuple = static fn (array $values): string => '(' . implode(',', array_map($pdo->quote(...), $values)) . ')';
    $sql = "CREATE TABLE `invoice` (\n  `id_invoice` varchar(200),\n  `id_user` varchar(200),\n"
        . "  `username` varchar(300),\n  `Service_location` varchar(300),\n  `time_sell` varchar(200),\n  `user_info` text\n);\n"
        . 'INSERT INTO `invoice` VALUES ' . $tuple(['irrelevant', '102', 'irrelevant', 'Legacy Rebecca', '1700000000', '{}'])
        . ',' . $tuple(['Z-name-only', '101', 'name-only', 'Legacy Rebecca', '1700000000', $pastCache]) . ";\n";
    file_put_contents("$backup/snapshot.sql.gz", gzencode($sql));
    $beforeBackup = $snapshot('rebecca_account_claim', 'owner_id');
    $beforeInvoices = $snapshot('invoice', 'id_invoice');
    $observed = $run('--legacy-backup-audit=' . $backup, 0);
    requireFixture($observed['backup_review']['snapshot'] === 'backup_scanned' && $observed['backup_review']['cases'] === 3
        && in_array('backup_credential_verified_read_only', $observed['backup_review']['findings'][0]['evidence'], true)
        && $observed['blocked_reasons'] === $audit['blocked_reasons'] && !str_contains(json_encode($observed), $a),
        'A private backup can prove an old credential without adopting it or exposing it: ' . json_encode($observed));
    requireFixture($beforeBackup === $snapshot('rebecca_account_claim', 'owner_id')
        && $beforeInvoices === $snapshot('invoice', 'id_invoice'), 'Backup audit changed installed data.');

    $save->execute(['M-manual-delivered', 'linked-delivery', 'active', $link('linked-delivery', $c)]);
    core043Seed($pdo, '3333333333333333', '57', 'linked-delivery');
    $pdo->exec("UPDATE admin_manual_subscription SET panel_code='legacy',panel_name='Legacy Rebecca',
        source_invoice='M-manual-delivered' WHERE id='3333333333333333'");
    $pdo->exec("UPDATE admin_manual_sale SET panel_code='legacy',panel_name='Legacy Rebecca' WHERE id='3333333333333333'");
    $manualAccount = $remote('57', 'linked-delivery', $c);
    $listPath = '/api/users?limit=2&links=false&username=linked-delivery&offset=0';
    $aliasPath = '/api/user/linked-delivery';
    $byIdPath = '/api/users/by-id/57';
    $diagRoutes = [
        $aliasPath => [404, '{"detail":"Not Found"}'],
        $listPath => [200, json_encode(['total' => 1, 'users' => [$manualAccount]], JSON_THROW_ON_ERROR)],
        $byIdPath => [200, json_encode($manualAccount, JSON_THROW_ON_ERROR)],
    ];
    $fixture->set($diagRoutes);
    $fixture->clearCalls();
    $beforeDiagnostic = $snapshot('invoice', 'id_invoice');
    $beforeManual = $snapshot('admin_manual_subscription', 'id');
    $result = $run('--legacy-manual-delivery-audit', 0, 'unexpected_response_reproduced');
    requireFixture($result['candidates'] === 1 && $result['by_alias'] === ['result' => 'generic_route_not_found',
        'status_code' => 404, 'body_shape' => 'json_object', 'curl_errno' => 0]
        && $result['exact_list']['result'] === 'exact_account_visible' && $result['by_id']['result'] === 'exact_account_visible'
        && $result['by_id_source'] === 'linked_delivery' && $result['linked_id_vs_list_id'] === 'same'
        && $result['invoice_credential_vs_by_id'] === 'matches'
        && !str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'linked-delivery'),
        'The targeted probe must distinguish a route 404 from an absent account: ' . json_encode($result));
    requireFixture($fixture->calls() === [['GET', $aliasPath], ['GET', $listPath], ['GET', $byIdPath]],
        'The manual delivery probe requested an unrelated account or a write.');
    $fixture->set(array_replace($diagRoutes, [$aliasPath => [307, '<html>private fixture</html>']]));
    $redirect = $run('--legacy-manual-delivery-audit', 0, 'unexpected_response_reproduced')['by_alias'];
    requireFixture($redirect === ['result' => 'redirect', 'status_code' => 307, 'body_shape' => 'html', 'curl_errno' => 0],
        'The report must identify redirects without printing the response body.');
    $conflict = [409, '{"detail":"Username has been reassigned. Use the user ID."}'];
    $fixture->set(array_replace($diagRoutes, [$aliasPath => $conflict, $listPath => $conflict]));
    $result = $run('--legacy-manual-delivery-audit', 0, 'unexpected_response_reproduced');
    requireFixture($result['by_alias']['result'] === 'username_reassigned' && $result['exact_list']['result'] === 'username_reassigned'
        && $result['by_id']['result'] === 'exact_account_visible' && $result['by_id_source'] === 'linked_delivery',
        'The pinned username reassignment response must be distinguishable from other conflicts.');
    requireFixture($beforeDiagnostic === $snapshot('invoice', 'id_invoice') && $beforeManual === $snapshot('admin_manual_subscription', 'id')
        && $beforeBackup === $snapshot('rebecca_account_claim', 'owner_id'), 'Diagnostic changed installed data.');
    $pdo->exec("UPDATE admin_manual_subscription SET provider_id=NULL WHERE id='3333333333333333'");
    $pastCache = json_encode(['panel_user_id' => '57', 'subscription_url' => $link('linked-delivery', $c)], JSON_THROW_ON_ERROR);
    file_put_contents("$backup/snapshot.sql.gz", gzencode($sql
        . 'INSERT INTO `invoice` VALUES ' . $tuple(['M-manual-delivered', '101', 'linked-delivery', 'Legacy Rebecca', '1700000000', $pastCache]) . ";\n"));
    $result = $run('--legacy-manual-delivery-audit=' . $backup, 0, 'unexpected_response_reproduced');
    requireFixture($result['by_id_source'] === 'matching_backup_invoice' && $result['backup_id_status'] === 'matching_backup_id_found'
        && $result['invoice_credential_vs_by_id'] === 'matches', 'A matching private backup must provide the diagnostic ID when needed.');
    echo "Legacy Rebecca migration passed.\n";
} finally {
    $fixture->stop();
    foreach ($files as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($stage);
}
