<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\RebeccaInventoryAdoption as Adoption;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Services\Panels\Drivers\Rebecca;

require_once __DIR__ . '/plat-032-rebecca-claim-review.php';
require_once __DIR__ . '/plat-036-rebecca-effect-review.php';

const FIXTURE_VERIFIED_DELIVERY = '1000000000000190';
const FIXTURE_UNCONFIRMED_DELIVERY = '1000000000000191';

final class InventoryFixtureManualProvider
{
    public function DataUser(string $panelName, string $username): array
    {
        if ($panelName !== 'ربکای آزمایشی' || $username !== 'zulu-staged') {
            throw new RuntimeException('Unexpected fixture account');
        }
        return Rebecca::rebeccaGetUserById($panelName, '90')['data']
            ?? ['status' => 'Unsuccessful', 'msg' => 'fixture read failed'];
    }
}

if (PHP_SAPI === 'cli-server') {
    http_response_code(200);
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || !is_file($root . '/.inventory-fixture')) {
        http_response_code(404);
        return;
    }
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) return false;
    $_SERVER['SCRIPT_NAME'] = $path;
    switch ($path) {
        case '/fixture-ready':
        case '/panel/login.php':
            http_response_code(204);
            break;
        case '/panel/ad_api.php':
            header('Content-Type: application/json');
            echo '{"ok":true,"ad":null}';
            break;
        case '/panel/fixture-login.php':
            require $root . '/src/bootstrap.php';
            require $root . '/config.php';
            Csrf::fx_session_start();
            $name = match ($_GET['role'] ?? '') {
                'owner' => 'fixture-owner',
                'admin' => 'fixture-admin',
                'support' => 'fixture-support',
                'seller' => 'fixture-seller',
                default => throw new RuntimeException('Unexpected role'),
            };
            PanelAccess::authenticate(WebAccess::findByUsername($pdo, $name));
            http_response_code(204);
            break;
        case '/panel/rebecca_inventory.php':
        case '/panel/manual_sales.php':
        case '/panel/manual_sales_people.php':
            ob_start();
            register_shutdown_function(static function (): void {
                $sql = $GLOBALS['pdo']->sql ?? [];
                $catalog = array_filter($sql, static fn (string $query): bool => str_contains($query, 'SELECT id, code_panel, name_panel, url_panel'));
                $bindings = array_filter($sql, static fn (string $query): bool =>
                    (str_contains($query, 'FROM admin_manual_subscription x') && str_contains($query, 'x.provider_id IN ('))
                    || str_contains($query, 'JSON_EXTRACT'));
                header('X-Inventory-Catalog-Reads: ' . count($catalog));
                header('X-Inventory-Binding-Reads: ' . count($bindings));
                $ddl = array_filter($sql, static fn (string $query): bool => preg_match('/\A(?:CREATE|ALTER|DROP)\b/i', trim($query)) === 1);
                header('X-Inventory-Schema-Writes: ' . count($ddl));
                $claimReads = array_filter($sql, static fn (string $query): bool => str_starts_with($query,
                    'SELECT owner_kind, owner_id, panel_id, binding'));
                header('X-Inventory-Claim-Reads: ' . count($claimReads));
                header('X-Inventory-SQL-Reads: ' . count($sql));
                $journalReads = array_filter($sql, static fn (string $query): bool => str_contains($query, 'c.TABLE_NAME, c.COLUMN_NAME'));
                header('X-Inventory-Journal-Reads: ' . count($journalReads));
            });
            if ($path === '/panel/manual_sales.php') {
                require $root . '/src/bootstrap.php';
                Csrf::fx_session_start();
                $_SESSION['__faoxima_schema_ok'] = true;
            }
            require $root . $path;
            break;
        default:
            http_response_code(404);
    }
    return;
}

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function inventoryWebStart(string $root): array
{
    $source = dirname(__DIR__, 2);
    mkdir($root, 0700);
    mkdir($root . '/panel', 0700);
    mkdir($root . '/sessions', 0700);
    foreach (['src', 'version', 'jdf.php', 'vendor'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    }
    foreach (['rebecca_inventory.php', 'manual_sales.php', 'manual_sales_people.php', 'header.php'] as $entry) {
        copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    }
    touch($root . '/.inventory-fixture');
    file_put_contents($root . '/config.php', "<?php\n\$pdo = inventoryDb();\n\$adminnumber = '101';\n");
    file_put_contents($root . '/panels.php', "<?php\nclass_alias(InventoryFixtureManualProvider::class, 'ManagePanel');\n");
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    if (!is_resource($probe)) throw new RuntimeException('Cannot reserve loopback port');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'display_errors=0',
        '-S', $address, '-t', $root, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'],
        2 => ['file', $root . '/server.log', 'a']], $pipes);
    if (!is_resource($server)) throw new RuntimeException('Cannot start loopback workspace');
    $origin = 'http://' . $address;
    for ($i = 0; $i < 50; $i++) {
        if (@file_get_contents($origin . '/fixture-ready') !== false) return [$origin, $server];
        usleep(30000);
    }
    proc_terminate($server);
    proc_close($server);
    throw new RuntimeException('Workspace did not start');
}

function inventoryRequest(string $origin, string $path, string &$cookie, ?array $post = null, array $extra = []): array
{
    $headers = ['Cookie: ' . $cookie, 'Origin: ' . $origin, ...$extra];
    if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $context = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST',
        'header' => $headers, 'content' => http_build_query($post ?? []), 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 8]]);
    $body = file_get_contents($origin . $path, false, $context);
    if ($body === false) throw new RuntimeException('Fixture HTTP failed');
    $status = (int) explode(' ', $http_response_header[0])[1];
    $response = [];
    foreach (array_slice($http_response_header, 1) as $header) {
        [$name, $value] = explode(': ', $header, 2);
        $response[strtolower($name)] = $value;
        if ($name === 'Set-Cookie') $cookie = explode(';', $value)[0];
    }
    return [$status, $body, $response];
}

function inventoryWebNative(string $origin, InventoryFixturePdo $pdo, Core041RebeccaFixture $provider): void
{
    $route = '/panel/rebecca_inventory.php?panel=main';
    $cookie = '';
    $before = inventorySnapshot($pdo);
    foreach (['guest' => 303, 'support' => 403, 'seller' => 403, 'owner' => 200, 'admin' => 200] as $role => $expected) {
        $cookie = '';
        if ($role !== 'guest') inventoryRequest($origin, '/panel/fixture-login.php?role=' . $role, $cookie);
        $provider->clearCalls();
        [$status, $body, $headers] = inventoryRequest($origin, $route, $cookie);
        inventorySame($status, $expected, 'Workspace access for ' . $role);
        if ($expected !== 200) {
            inventorySame([$headers['x-inventory-catalog-reads'], $provider->calls()], ['0', []], 'Denied before inventory queries or provider');
        }
    }
    inventorySame(str_contains($body, INVENTORY_BIG_ID) && str_contains($body, INVENTORY_LOCAL), true, 'Stable provider and local detail ID on the real page');
    inventorySame(preg_match('/fixture-only|private-fixture|synthetic-private/', $body), 0, 'Page does not expose private provider or cache data');
    inventorySame($headers['x-inventory-binding-reads'], '2', 'Actual route uses two bounded batch evidence queries');
    inventorySame($headers['x-inventory-schema-writes'], '0', 'Fresh administrator session does not run header readiness DDL');
    $provider->clearCalls();
    [$status, $review, $headers] = inventoryRequest($origin, $route . '&view=local&source=invoice&filter=unverified', $cookie);
    inventorySame([$status, $headers['x-inventory-catalog-reads'], $provider->calls()], [200, '1', []],
        'Local review resolves panel but never calls provider');
    inventorySame(str_contains($review, 'old-01') && !str_contains($review, 'invoice.php?q='), true,
        'Unlisted legacy row appears in local evidence without an association link');
    [$status, $detail] = inventoryRequest($origin, $route . '&account=' . INVENTORY_BIG_ID, $cookie);
    inventorySame([$status, str_contains($detail, 'جزئیات شناسهٔ حساب'), str_contains($detail, 'claim_id=' . INVENTORY_BIG_ID),
        preg_match('/synthetic-private-delivery/', $detail)], [200, true, true, 0], 'Exact detail projects only verified association');
    inventorySame($provider->calls(), [['GET', '/main/api/users/by-id/' . INVENTORY_BIG_ID]], 'Actual route calls exact ID only');
    [$status, $missing] = inventoryRequest($origin, $route . '&account=900', $cookie);
    inventorySame([$status, str_contains($missing, 'حساب در ربکا یافت نشد'), str_contains($missing, 'role="alert"')],
        [404, true, false], 'Typed absence is separate from failure');
    inventorySame(inventoryRequest($origin, $route . '&account=901', $cookie)[0], 503, 'Ambiguous provider 404 remains unavailable');
    $provider->clearCalls();
    inventorySame(inventoryRequest($origin, $route . '&account=0007', $cookie)[0], 422, 'Invalid exact ID rejected');
    inventorySame(inventoryRequest($origin, '/panel/rebecca_inventory.php?account=7', $cookie)[0], 422, 'Explicit panel required for ID search');
    inventorySame($provider->calls(), [], 'Invalid exact inputs rejected before provider');
    $provider->clearCalls();
    $post = ['_action' => 'preview', 'id' => '7', 'username' => 'golf-unbound'];
    inventorySame(inventoryRequest($origin, $route, $cookie, $post)[0], 403, 'CSRF required before preview');
    inventorySame($provider->calls(), [], 'CSRF refusal before provider read');
    preg_match('/name="_csrf" value="([^"]+)"/', $body, $csrf);
    $post['_csrf'] = $csrf[1] ?? '';
    [$status, , $headers] = inventoryRequest($origin, $route, $cookie, $post);
    inventorySame($status, 303, 'Preview is redirected to the server-bound selection');
    $previewUrl = '/panel/' . $headers['location'];
    [$status, $body] = inventoryRequest($origin, $previewUrl, $cookie);
    inventorySame($status, 200, 'Preview reload');
    inventorySame(str_contains($body, 'بازبینی ثبت بدون هزینه') && str_contains($body, 'ثبت بدون هزینه در این موقعیت در دسترس نیست'), true,
        'Exclusive identity boundary blocks confirmation even with no known local binding');
    inventorySame($provider->calls(), [['GET', '/main/api/users/by-id/7']], 'Exact ID re-read, reload performs no extra probe');
    $foreign = '';
    inventoryRequest($origin, '/panel/fixture-login.php?role=owner', $foreign);
    inventorySame(inventoryRequest($origin, $previewUrl, $foreign)[0], 409, 'Preview is bound to the authenticated session');
    $confirm = ['_action' => 'confirm', '_csrf' => $post['_csrf'], 'id' => '7'];
    for ($i = 0; $i < 2; $i++) inventorySame(inventoryRequest($origin, $route, $cookie, $confirm)[0], 409, 'Direct or repeated confirm refuses');
    inventorySame($provider->calls(), [['GET', '/main/api/users/by-id/7']], 'Direct confirm never attempts provider writes');
    $post['username'] = 'outdated-golf';
    [, , $headers] = inventoryRequest($origin, $route, $cookie, $post);
    inventorySame(inventoryRequest($origin, '/panel/' . $headers['location'], $cookie)[0], 409, 'Stale preview refused');
    inventorySame(inventoryRequest($origin, '/panel/rebecca_inventory.php?panel=empty', $cookie)[0], 200, 'Valid empty page');
    [$status, $body] = inventoryRequest($origin, '/panel/rebecca_inventory.php?panel=unavailable', $cookie);
    inventorySame([$status, str_contains($body, 'synthetic-private-provider-error')], [503, false], 'Neutral upstream failure');
    [$status, $body] = inventoryRequest($origin, $route, $cookie, extra: ['X-Inventory-Fault: local']);
    inventorySame([$status, str_contains($body, 'synthetic private SQL detail')], [503, false], 'Neutral local failure');
    inventorySame(inventorySnapshot($pdo), $before, 'Inventory workspace, preview and refused writes keep all source bytes intact');
    inventorySame((int) $pdo->query('SELECT COUNT(*) FROM admin_manual_rebecca_adoption')->fetchColumn(), 1, 'No marker added by workspace');
}

function claimReviewWebNative(string $origin, InventoryFixturePdo $pdo, Core041RebeccaFixture $provider, array $people): void
{
    $route = '/panel/rebecca_inventory.php?panel=main&view=claims';
    $before = claimReviewSnapshot($pdo);
    $provider->clearCalls();
    foreach (['guest' => 303, 'support' => 403, 'seller' => 403, 'owner' => 200, 'admin' => 200] as $role => $expected) {
        $cookie = '';
        if ($role !== 'guest') inventoryRequest($origin, '/panel/fixture-login.php?role=' . $role, $cookie);
        [$status, , $headers] = inventoryRequest($origin, $route, $cookie);
        inventorySame([$status, $headers['x-inventory-claim-reads'], $headers['x-inventory-schema-writes']],
            [$expected, $expected === 200 ? '1' : '0', '0'], 'Claim reads happen only after admin access for ' . $role);
    }
    [$status, $exact] = inventoryRequest($origin, $route . '&claim_id=' . INVENTORY_BIG_ID, $cookie);
    inventorySame([$status, str_contains($exact, INVENTORY_BIG_ID), str_contains($exact, 'reference=' . CLAIM_ORDER),
        str_contains($exact, 'بازخوانی در ربکا')], [200, true, true, true], 'Exact local lookup offers explicit upstream action');
    [$status, $order] = inventoryRequest($origin, $route . '&reference=' . CLAIM_ORDER, $cookie);
    inventorySame([$status, str_contains($order, CLAIM_AMOUNT), str_contains($order, 'order=' . CLAIM_ORDER),
        str_contains($order, '?person=' . $people['current']), str_contains($order, '?person=' . $people['debtor'] . '&amp;order=' . CLAIM_ORDER)],
        [200, true, true, true, true], 'Exact order exposes recorded amount, current person and historical debtor separately');
    inventorySame(preg_match('/fixture-only|synthetic-private|Synthetic current name|Synthetic historical name|' . $people['binding'] . '/',
        $exact . $order), 0, 'No configuration, digest, delivery values or names exposed');
    [, $foreign] = inventoryRequest($origin, '/panel/rebecca_inventory.php?view=claims&panel=other&reference=' . CLAIM_ORDER, $cookie);
    inventorySame([str_contains($foreign, CLAIM_AMOUNT), str_contains($foreign, 'manual_sales_people.php?person='),
        str_contains($foreign, 'مرجع با موقعیت انتخاب‌شده منطبق نیست')], [false, false, true], 'Foreign scope withholds financial and person evidence');
    [, $absent] = inventoryRequest($origin, $route . '&claim_id=7', $cookie);
    [, $ambiguous] = inventoryRequest($origin, $route . '&claim_id=901', $cookie);
    [, $retired] = inventoryRequest($origin, $route . '&claim_id=11', $cookie);
    inventorySame([str_contains($absent, 'رکورد منطبق یافت نشد'), str_contains($ambiguous, 'نتیجهٔ هویت نامشخص'),
        str_contains($retired, 'سابقهٔ بازنشسته')], [true, true, true], 'Distinct local absent, ambiguous and retired states');
    [$status, $body] = inventoryRequest($origin, $route . '&source=invoice&reference=bot-2', $cookie, extra: ['X-Inventory-Fault: local']);
    inventorySame([$status, str_contains($body, 'synthetic private SQL detail')], [503, false], 'Neutral claim review read failure keeps its result distinct');
    inventorySame(inventoryRequest($origin, $route . '&claim_id=0007', $cookie)[0], 422, 'Invalid claim search fails closed');
    inventorySame(inventoryRequest($origin, $route . '&claim_id=7&reference=' . CLAIM_ORDER, $cookie)[0], 422, 'No mixed exact selectors');
    inventorySame(inventoryRequest($origin, $route, $cookie, ['_action' => 'confirm'])[0], 403, 'CSRF protects the route before refusal');
    inventorySame($provider->calls(), [], 'Claim page and all local searches avoid implicit provider reads');
    inventorySame(inventoryRequest($origin, $route . '&account=' . INVENTORY_BIG_ID, $cookie)[0], 200, 'Explicit provider detail');
    inventorySame($provider->calls(), [['GET', '/main/api/users/by-id/' . INVENTORY_BIG_ID]], 'Explicit detail makes one stable-ID GET');
    inventorySame(claimReviewSnapshot($pdo), $before, 'Actual claim workspace does not alter any source table');
}

function effectReviewWebNative(string $origin, InventoryFixturePdo $pdo, Core041RebeccaFixture $provider, array $people): void
{
    $start = '/panel/rebecca_inventory.php?view=claims&panel=main';
    $provider->clearCalls();
    $snapshot = effectReviewSnapshot($pdo);
    $cookie = '';
    inventoryRequest($origin, '/panel/fixture-login.php?role=admin', $cookie);
    [$status, $order, $headers] = inventoryRequest($origin, $start . '&reference=' . EFFECT_HISTORICAL_ORDER, $cookie);
    inventorySame([$status, $headers['x-inventory-schema-writes'], $headers['x-inventory-journal-reads'],
        str_contains($order, CLAIM_AMOUNT), str_contains($order, 'بدهکار تاریخی سفارش'), str_contains($order, 'دریافت ابطال‌شده'),
        str_contains($order, EFFECT_PRIVATE)], [200, '0', '1', true, true, true, false], 'Historical evidence uses one metadata probe and no secret');
    $href = 'rebecca_inventory.php?view=claims&amp;panel=main&amp;source=manual&amp;reference=' . EFFECT_HISTORICAL_ORDER;
    foreach (['/panel/manual_sales.php?order=' . EFFECT_HISTORICAL_ORDER,
        '/panel/manual_sales_people.php?person=' . $people['debtor'] . '&order=' . EFFECT_HISTORICAL_ORDER] as $source) {
        [$status, $html] = inventoryRequest($origin, $source, $cookie);
        inventorySame([$status, str_contains($html, $href)], [200, true], 'Actual order and historical debtor routes offer an exact local review');
    }
    [$status, $invoice, $invoiceHeaders] = inventoryRequest($origin, $start . '&source=invoice&reference=bot-2', $cookie);
    inventorySame([$status, $invoiceHeaders['x-inventory-journal-reads'], str_contains($invoice, 'data-effect="archive"'),
        str_contains($invoice, EFFECT_PRIVATE)], [200, '1', true, false], 'Real invoice review renders journal evidence without payloads');
    inventorySame($provider->calls(), [], 'Actual historical order, dossier and claim routes have zero provider calls');
    inventorySame(effectReviewSnapshot($pdo), $snapshot, 'Actual read-only workspace preserves all effect and source rows');
    printf("PLAT-036 HTTP historical sql=%s html=%d invoice sql=%s html=%d\n",
        $headers['x-inventory-sql-reads'], strlen($order), $invoiceHeaders['x-inventory-sql-reads'], strlen($invoice));
}

function inventoryDeliveryCases(PDO $pdo, Core041RebeccaFixture $fixture): void
{
    $panelCode = 'z-delivery';
    $panelName = 'Rebecca verified delivery fixture';
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,api_key) VALUES (5,?,?,'rebecca','active',?,'fixture-only')")
        ->execute([$panelCode, $panelName, $fixture->origin]);
    $binding = hash('sha256', json_encode(['5', $panelCode, $panelName, $fixture->origin], JSON_THROW_ON_ERROR));
    $subscription = $pdo->prepare('INSERT INTO admin_manual_subscription
        (id,panel_code,panel_name,username,provider_id,link,link_hash,created_at) VALUES (?,?,?,?,?,?,?,100)');
    $claim = $pdo->prepare("INSERT INTO rebecca_account_claim
        (owner_kind,owner_id,panel_id,binding,alias,username,provider_id,state,attempted_at,created_at,updated_at)
        VALUES ('manual',?,5,?,?,?,?,'confirmed',100,90,120)");
    foreach ([FIXTURE_VERIFIED_DELIVERY => '190', FIXTURE_UNCONFIRMED_DELIVERY => '191'] as $id => $remoteId) {
        $name = 'delivery-' . $remoteId;
        $old = 'https://manual-fixture.invalid/saved-' . $remoteId;
        $subscription->execute([(string) $id, $panelCode, $panelName, $name, $remoteId, $old, ManualSales::linkHash($old)]);
        $claim->execute([(string) $id, $binding, $name, $name, $remoteId]);
    }
}

function inventoryDeliveryNative(string $origin, Core041RebeccaFixture $fixture, string &$cookie): void
{
    $fixture->clearCalls();
    $route = '/panel/manual_sales.php?delivery=1&subscription=';
    [$status, $confirmed, $headers] = inventoryRequest($origin, $route . FIXTURE_VERIFIED_DELIVERY, $cookie);
    inventorySame([$status, $headers['cache-control'] ?? '', $fixture->calls()],
        [200, 'no-store', [['GET', '/api/users/by-id/190']]], 'Verified delivery performs one fresh authenticated read');
    inventorySame(str_contains($confirmed, 'id="subscription-url"') && str_contains($confirmed, '/verified-fresh')
        && !str_contains($confirmed, 'saved-190'), true, 'Explicit delivery uses the refreshed link');
    $fixture->clearCalls();
    [$status, $unconfirmed, $headers] = inventoryRequest($origin, $route . FIXTURE_UNCONFIRMED_DELIVERY, $cookie);
    inventorySame([$status, $headers['cache-control'] ?? '', $fixture->calls()],
        [200, 'no-store', [['GET', '/api/users/by-id/191']]], 'Unconfirmed delivery has one read and no mutation or retry');
    inventorySame(str_contains($unconfirmed, 'لینک فعلی اشتراک در دسترس نیست')
        && !str_contains($unconfirmed, 'saved-191') && !str_contains($unconfirmed, 'id="subscription-url"')
        && !str_contains($unconfirmed, 'alt="QR لینک اتصال اشتراک"'), true, 'Missing verified link exposes no saved credentials or QR');
    echo "EXP-050 native verified and unavailable Rebecca delivery HTTP controls passed.\n";
}

$fixture = new Core041RebeccaFixture();
$root = sys_get_temp_dir() . '/plat031-web-' . bin2hex(random_bytes(6));
$server = null;
try {
    $fixture->set(inventoryRoutes() + [
        '/main/api/users/by-id/90' => [200, '{"id":90,"username":"zulu-staged","status":"active","data_limit":1073741824,"used_traffic":0,"expire":2000000000}'],
        '/api/users/by-id/190' => [200, '{"id":190,"username":"delivery-190","status":"active","data_limit":1073741824,
            "used_traffic":0,"expire":2000000000,"subscription_url":"/verified-fresh"}'],
        '/api/users/by-id/191' => [200, '{"id":191,"username":"delivery-191","status":"active","data_limit":1073741824,
            "used_traffic":0,"expire":2000000000}'],
    ]);
    $pdo = inventoryDb();
    inventorySeed($pdo, $fixture->origin);
    $people = claimReviewSeed($pdo, $fixture->origin);
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT)");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','administrator','synthetic',NULL,0,0),
        ('102','fixture-admin','administrator','synthetic',NULL,0,0), ('103','fixture-support','support','synthetic',NULL,0,0),
        ('104','fixture-seller','seller','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30))");
    Adoption::install($pdo);
    $pdo->prepare("INSERT INTO admin_manual_rebecca_adoption VALUES (?,'main','90','fixture',100)")->execute([INVENTORY_STAGED]);
    effectReviewSeed($pdo, $people);
    [$origin, $server] = inventoryWebStart($root);
    inventoryWebNative($origin, $pdo, $fixture);
    claimReviewWebNative($origin, $pdo, $fixture, $people);
    effectReviewWebNative($origin, $pdo, $fixture, $people);
    $cookie = '';
    inventoryRequest($origin, '/panel/fixture-login.php?role=admin', $cookie);
    [$status, $localOrder] = inventoryRequest($origin, '/panel/rebecca_inventory.php?panel=main&view=claims&source=manual&reference=' . EFFECT_HISTORICAL_ORDER, $cookie);
    inventorySame($status === 200 && str_contains($localOrder, 'بازگشت به سوابق هویت')
        && str_contains($localOrder, 'manual_sales_people.php'), true, 'Exact review has read-only workspace return paths');
    [$status, $manual] = inventoryRequest($origin, '/panel/manual_sales.php?subscription=' . INVENTORY_STAGED, $cookie);
    inventorySame($status, 200, 'Existing subscription detail is reachable for a staged zero-order record');
    inventorySame(str_contains($manual, 'zulu-staged') && str_contains($manual, 'tab=renew')
        && str_contains($manual, 'tab=attach'), true, 'Detail still links to existing renewal and debt navigation');
    inventorySame(str_contains($manual, 'manual_subscription_rename.php?subscription=' . INVENTORY_STAGED), true,
        'A scoped Rebecca subscription exposes the existing exact rename review route');
    inventorySame((int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn(), 2, 'No order was created by direct detail');
    inventoryDeliveryCases($pdo, $fixture);
    inventoryDeliveryNative($origin, $fixture, $cookie);
    if (in_array('--browser', $argv, true)) {
        $env = getenv();
        $env['PLAT031_URL'] = $origin;
        $browser = proc_open(['node', __DIR__ . '/plat-031-rebecca-inventory-workspace.cjs'],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $env);
        inventorySame(is_resource($browser) && proc_close($browser) === 0, true, 'Inventory browser fixture');
    } elseif (($argv[1] ?? '') === '--serve') {
        echo 'PLAT031_URL=' . $origin . "\n";
        fflush(STDOUT);
        for ($i = 0; $i < 6000; $i++) usleep(100000);
    }
    echo "PLAT-031/032 native administrator workspace, role/CSRF, stale and refused confirmation, manual detail and historical claim reconciliation passed.\n";
} catch (Throwable $error) {
    if (is_file($root . '/server.log')) {
        fwrite(STDERR, implode('', array_slice(file($root . '/server.log'), -20)));
    }
    throw $error;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $fixture->stop();
    if (is_dir($root)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname());
            else rmdir($entry->getPathname());
        }
        rmdir($root);
    }
}
