<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;

require_once __DIR__ . '/exp-041-manual-sales-workspace.php';

function workflowSnapshot(PDO $pdo): array
{
    $result = [];
    foreach (['admin_manual_subscription' => 'id', 'admin_manual_sale' => 'id', 'admin_manual_sale_payment' => 'id',
        'admin_manual_sale_price' => 'sale_id, revision', 'invoice' => 'id_invoice'] as $table => $order) {
        $result[$table] = $pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $result;
}

function workflowCsrf(string $html): string
{
    workspaceCheck(preg_match('/name="_csrf" value="([a-f0-9]{64})"/', $html, $matches) === 1, 'Expected CSRF field');
    return $matches[1];
}

function workflowPreview(string $origin, string $endpoint, string &$cookie, string $kind, array $fields): array
{
    [$status, $html] = workspaceRequest($origin, $endpoint, $cookie);
    workspaceCheck($status === 200, 'Assignment target should be eligible');
    $csrf = workflowCsrf($html);
    [$status, , $location] = workspaceRequest($origin, $endpoint, $cookie,
        ['_csrf' => $csrf, '_action' => 'preview', 'kind' => $kind] + $fields);
    workspaceCheck($status === 303 && preg_match('/^manual_sales_people\.php\?preview=([a-f0-9]{48})$/D', $location, $match) === 1,
        'Expected POST -> local preview redirect');
    return ['_csrf' => $csrf, '_action' => 'confirm', 'intent' => $match[1]];
}

$pdo = workspaceDb();
$accounts = workspaceSeed($pdo);
$root = sys_get_temp_dir() . '/yasb-plat033-' . bin2hex(random_bytes(6));
$server = null;
$sales = '/panel/manual_sales.php';
$people = '/panel/manual_sales_people.php';
$firstOrder = '9090909090909090';
$large = '18446744073709551615';
try {
    [$server, $origin] = workspaceServe($root, dirname(__DIR__, 2), $accounts);
    $admin = $owner = '';
    workspaceRequest($origin, '/panel/fixture-login.php?role=admin', $admin);
    workspaceRequest($origin, '/panel/fixture-login.php?role=owner', $owner);
    $bindFirst = $people . '?assign=subscription&subscription=' . MANUAL_KNOWN;
    workspaceCheck(workspaceRequest($origin, $bindFirst, $admin)[0] === 503, 'Absent optional schema is unavailable');
    workspaceCheck($pdo->query("SHOW TABLES LIKE 'admin_manual_person'")->fetchColumn() === false, 'No request-installed schema');
    People::install($pdo);
    $current = People::createPerson($pdo, 'شخص فعلی آزمایشی');
    $debtor = People::createPerson($pdo, 'بدهکار تاریخی آزمایشی');
    $pdo->prepare("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
        VALUES (?,?,'101','w1','موقعیت آزمایشی','known-fixture',1,30,?,2,'delivered',100,100)")
        ->execute([$firstOrder, MANUAL_KNOWN, $large]);
    $base = workflowSnapshot($pdo);
    $provider = file_get_contents($root . '/fixture-accounts.json');

    $bindOrder = $people . '?assign=debtor&subscription=' . MANUAL_KNOWN . '&order=' . $firstOrder;
    $orderDetail = $sales . '?order=' . $firstOrder;
    [$status, $before] = workspaceRequest($origin, $orderDetail, $admin);
    workspaceCheck($status === 200 && str_contains($before, '۱۸,۴۴۶,۷۴۴,۰۷۳,۷۰۹,۵۵۱,۶۱۵')
        && str_contains($before, 'انتخاب بدهکار تاریخی سفارش'), 'Exact amount and active order entry point');
    foreach (['support', 'seller'] as $role) {
        $cookie = '';
        workspaceRequest($origin, '/panel/fixture-login.php?role=' . $role, $cookie);
        workspaceCheck(workspaceRequest($origin, $bindOrder, $cookie)[0] === 403, 'Restricted role must fail before reading assignment');
    }
    workspaceCheck(workspaceRequest($origin, $bindOrder, $admin, ['_action' => 'preview', 'kind' => 'debtor', 'person' => $debtor])[0] === 403,
        'CSRF refusal');
    workspaceCheck(workspaceRequest($origin, $people . '?assign=debtor&subscription=' . MANUAL_FREE . '&order=' . $firstOrder, $admin)[0] === 404,
        'An exact foreign order/subscription pair is refused');
    workspaceCheck(workspaceRequest($origin, $people . '?assign=debtor&subscription=' . MANUAL_REVIEW . '&order=' . MANUAL_REVIEW, $admin)[0] === 404,
        'Ambiguous operation does not accept a historical assignment');

    $wrongSchema = workflowPreview($origin, $bindFirst, $admin, 'subscription', ['person' => $current]);
    $pdo->exec('ALTER TABLE admin_manual_person ADD COLUMN fixture_incompatible INT');
    try {
        workspaceCheck(workspaceRequest($origin, $people, $admin, $wrongSchema)[0] === 303
            && People::workflowEvidence($pdo, MANUAL_KNOWN)['current_id'] === null, 'Incompatible metadata refuses confirmation');
    } finally {
        $pdo->exec('ALTER TABLE admin_manual_person DROP COLUMN fixture_incompatible');
    }

    $left = workflowPreview($origin, $bindFirst, $admin, 'subscription', ['person' => $current]);
    $right = workflowPreview($origin, $bindFirst, $owner, 'subscription', ['person' => $debtor]);
    [, $ownerHtml] = workspaceRequest($origin, $people . '?preview=' . $right['intent'], $owner);
    workspaceCheck(workspaceRequest($origin, $people . '?preview=' . $left['intent'], $owner)[0] === 404, 'Other sessions cannot read a review token');
    [$status, , $location] = workspaceRequest($origin, $people, $admin, $left);
    workspaceCheck($status === 303 && $location === 'manual_sales.php?subscription=' . MANUAL_KNOWN, 'Confirmation returns to exact subscription');
    workspaceRequest($origin, $people, $owner, $right);
    workspaceRequest($origin, $people, $admin, $left);
    workspaceCheck(People::workflowEvidence($pdo, MANUAL_KNOWN)['current_id'] === $current
        && People::workflowEvidence($pdo, MANUAL_KNOWN, $firstOrder)['debtor_state'] === 'unassigned'
        && str_contains($ownerHtml, $debtor), 'First confirmation wins, replay and conflicting preview preserve bindings');

    $next = workflowPreview($origin, $people . '?assign=subscription&subscription=' . MANUAL_FREE, $admin, 'subscription', ['person' => $current]);
    $pdo->exec("UPDATE admin_manual_subscription SET username='updated-fixture' WHERE id='" . MANUAL_FREE . "'");
    workspaceRequest($origin, $people, $admin, $next);
    workspaceCheck(People::workflowEvidence($pdo, MANUAL_FREE)['current_id'] === null, 'Stale preview cannot bind changed subscription');
    $pdo->exec("UPDATE admin_manual_subscription SET username='free-fixture' WHERE id='" . MANUAL_FREE . "'");
    workspaceRequest($origin, $people, $admin, $next);
    workspaceCheck(People::workflowEvidence($pdo, MANUAL_FREE)['current_id'] === null, 'Restoring the source does not revive consumed preview');
    $another = workflowPreview($origin, $people . '?assign=subscription&subscription=' . MANUAL_FREE, $admin, 'subscription', ['person' => $current]);
    workspaceRequest($origin, $people, $admin, $another);
    workspaceCheck(array_column(People::subscriptions($pdo, $current), 'subscription_id') === [MANUAL_KNOWN, MANUAL_FREE],
        'Multiple subscriptions are independently selected and confirmed');

    $confirmation = workflowPreview($origin, $bindOrder, $admin, 'debtor', ['person' => $debtor]);
    [$status, , $location] = workspaceRequest($origin, $people, $admin, $confirmation + ['person' => $current, 'order' => MANUAL_FREE]);
    $facts = People::workflowEvidence($pdo, MANUAL_KNOWN, $firstOrder);
    workspaceCheck($status === 303 && $location === 'manual_sales.php?order=' . $firstOrder && $facts['current_id'] === $current
        && $facts['debtor_id'] === $debtor && $facts['amount'] === $large, 'Server preview binds both IDs and preserves amount');
    [$status, $details] = workspaceRequest($origin, $orderDetail, $admin);
    workspaceCheck($status === 200 && str_contains($details, '?person=' . $current) && str_contains($details, '?person=' . $debtor . '&amp;order=' . $firstOrder),
        'Both independent dossiers available from the exact order');
    $dossier = People::dossier($pdo, $debtor);
    workspaceCheck($dossier['active']['outstanding'] === $large && $dossier['active']['paid'] === '0', 'Exact historical debtor totals');
    workspaceCheck(workflowSnapshot($pdo) === $base && file_get_contents($root . '/fixture-accounts.json') === $provider,
        'Binding and read paths preserve source financial/provider bytes');
    $trace = json_decode(file_get_contents($origin . '/fixture-last.json'), true, flags: JSON_THROW_ON_ERROR);
    workspaceCheck($trace['identityReads'] === 1 && $trace['schemaWrites'] === 0 && $trace['provider'] === [], 'One detail read, zero DDL and provider traffic');
    echo "PLAT-033 native actual workflow: role/CSRF, exact links and money, conflicting/replayed/stale previews, independent bindings and source parity passed.\n";
} catch (Throwable $failure) {
    if (is_file($root . '/server.log')) fwrite(STDERR, substr(file_get_contents($root . '/server.log'), -7000));
    throw $failure;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_dir($root)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
