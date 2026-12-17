<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesDossier as Dossier;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function requireDossier(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
requireDossier(!Dossier::available($pdo), 'A missing schema is unavailable');
$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
ManualSales::install($pdo);
foreach ([
    "CREATE TABLE admin_manual_person (
        id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, display_name VARCHAR(120) NOT NULL, created_at BIGINT UNSIGNED NOT NULL)",
    "CREATE TABLE admin_manual_subscription_person (
        subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        actor_id VARCHAR(32) NOT NULL, linked_at BIGINT UNSIGNED NOT NULL, KEY(person_id,subscription_id))",
    "CREATE TABLE admin_manual_order_debtor (
        order_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        actor_id VARCHAR(32) NOT NULL, linked_at BIGINT UNSIGNED NOT NULL, KEY(person_id,order_id))",
] as $sql) {
    $pdo->exec($sql . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}
requireDossier(Dossier::available($pdo), 'The person binding schema is present');

$debtor = 'b000000000000001';
$buyer = 'b000000000000002';
$shared = 'c000000000000001';
$other = 'c000000000000002';
$covered = 'c000000000000003';
$insert = $pdo->prepare('INSERT INTO admin_manual_person VALUES (?,?,1700000000)');
$insert->execute([$debtor, 'آزمایشی ۱۰۰%']);
$insert->execute([$buyer, 'آزمایشی ۱۰۰']);
$sub = $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
    VALUES (?,'r1','Rebecca Fixture',?,1700000000)");
$owner = $pdo->prepare("INSERT INTO admin_manual_subscription_person VALUES (?,?,'101',1700000000)");
foreach ([[$shared, $buyer, 'transferred'], [$other, $debtor, 'owned'], [$covered, $buyer, 'separate']] as [$id, $person, $label]) {
    $sub->execute([$id, $label]);
    $owner->execute([$id, $person]);
}
$order = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,paid_at,subscription_id,order_kind)
    VALUES (?,'101','r1','Rebecca Fixture','legacy-alias',10,10,?,2,?,1700000100,?,?,'renew')");
$bind = $pdo->prepare("INSERT INTO admin_manual_order_debtor VALUES (?,?,?,'101',1700000000)");
$order->execute(['d000000000000001', 780000, 'delivered', null, $shared]);
$bind->execute(['d000000000000001', $shared, $debtor]);
$order->execute(['d000000000000002', 420000, 'delivered', 1700000200, $shared]);
$bind->execute(['d000000000000002', $shared, $debtor]);
$order->execute(['d000000000000003', 55000, 'delivered', null, $shared]);
$order->execute(['d000000000000004', 120000, 'delivered', null, $covered]);
$bind->execute(['d000000000000004', $covered, $buyer]);
$order->execute(['d000000000000005', 900000, 'delivered', null, $shared]);
$bind->execute(['d000000000000005', $other, $debtor]);
$order->execute(['d000000000000006', 700000, 'review', null, $shared]);
$bind->execute(['d000000000000006', $shared, $debtor]);

$profile = Dossier::person($pdo, $debtor);
requireDossier($profile['totals']['booked'] === '1200000' && $profile['totals']['outstanding'] === '780000'
    && $profile['totals']['collected'] === '420000' && (int) $profile['totals']['orders'] === 2,
    'Totals include delivered, explicitly attributed orders only');
requireDossier(array_column($profile['orders']['items'], 'owner_id') === [$buyer, $buyer]
    && array_column($profile['subscriptions']['items'], 'id') === [$other], 'Transferred orders retain the historical debtor');
$otherProfile = Dossier::person($pdo, $buyer);
requireDossier($otherProfile['totals']['outstanding'] === '120000'
    && array_column($otherProfile['orders']['items'], 'id') === ['d000000000000004'], 'No transferred debt leaks into current owner totals');
$settled = 'b000000000000003';
$empty = 'b000000000000004';
$insert->execute([$settled, 'تسویه‌شده']);
$insert->execute([$empty, 'بدون سفارش تحویل‌شده']);
$legacyPaid = 'd000000000000020';
$order->execute([$legacyPaid, 5000, 'delivered', 1700000200, $covered]);
$bind->execute([$legacyPaid, $covered, $settled]);
$due = Dossier::people($pdo, '', 1, 'outstanding')['items'];
requireDossier(array_column($due, 'id') === [$debtor, $buyer]
    && array_column($due, 'outstanding') === [$profile['totals']['outstanding'], $otherProfile['totals']['outstanding']],
    'Outstanding customers use the same balance as the dossier, largest debt first');
requireDossier(array_column(Dossier::people($pdo, '', 1, 'settled')['items'], 'id') === [$settled]
    && (int) Dossier::people($pdo, $empty)['items'][0]['orders'] === 0
    && Dossier::people($pdo, '%', 1, 'settled')['items'] === [],
    'Settled requires a delivered order and combines with literal search');
requireDossier(count(Dossier::people($pdo, '', 1, 'unsupported')['items']) === 4,
    'An unknown balance filter falls back to all customers');
$pdo->exec('ALTER TABLE admin_manual_sale ADD COLUMN IF NOT EXISTS received_amount BIGINT UNSIGNED DEFAULT NULL');
$pdo->exec("UPDATE admin_manual_sale SET received_amount=680000 WHERE id='d000000000000001'");
$due = Dossier::people($pdo, '', 1, 'outstanding')['items'];
requireDossier(array_column($due, 'id') === [$buyer, $debtor] && $due[1]['outstanding'] === '100000',
    'A partial receipt changes the balance and rank without moving the historical debtor');
$pdo->exec("UPDATE admin_manual_sale SET received_amount=NULL WHERE id='d000000000000001'");
requireDossier(Dossier::person($pdo, 'nothing') === null && Dossier::person($pdo, 'e000000000000000') === null
    && array_column(Dossier::people($pdo, '%')['items'], 'id') === [$debtor]
    && array_column(Dossier::people($pdo, $buyer)['items'], 'id') === [$buyer],
    'Only exact valid IDs and literal search characters are accepted');
requireDossier(PanelAccess::allows(['rule' => 'administrator'], 'manual_sales_people.php')
    && !PanelAccess::allows(['rule' => 'support'], 'manual_sales_people.php'), 'Dossier is in the existing administrator boundary');
requireDossier(PanelAccess::afterLogin('manual_sales_people.php?person=' . $debtor,
    ['rule' => 'administrator'], null) === 'manual_sales_people.php?person=' . $debtor, 'Dossier links survive administrator login');

for ($i = 7; $i <= 13; $i++) {
    $id = sprintf('d%015x', $i);
    $order->execute([$id, 1, 'delivered', null, $shared]);
    $bind->execute([$id, $shared, $debtor]);
}
$first = Dossier::person($pdo, $debtor);
$second = Dossier::person($pdo, $debtor, 2);
requireDossier($first['orders']['more'] && count($first['orders']['items']) === 8 && count($second['orders']['items']) === 1
    && !$second['orders']['more'] && $first['totals'] === $second['totals']
    && $second['totals']['outstanding'] === '780007', 'Pagination keeps a stable total across pages');
for ($i = 5; $i <= 12; $i++) {
    $customer = sprintf('b%015x', $i);
    $id = sprintf('d%015x', $i + 33);
    $insert->execute([$customer, 'صفحه‌بندی']);
    $order->execute([$id, 10, 'delivered', null, $shared]);
    $bind->execute([$id, $shared, $customer]);
}
$firstDue = Dossier::people($pdo, 'صفحه‌بندی', 1, 'outstanding');
$secondDue = Dossier::people($pdo, '', 2, 'outstanding');
requireDossier(count($firstDue['items']) === 8 && !$firstDue['more']
    && array_column($secondDue['items'], 'id') === ['b00000000000000b', 'b00000000000000c'] && !$secondDue['more'],
    'Balance pagination is stable across equal names and balances');
$pdo->exec('ALTER TABLE admin_manual_order_debtor DROP PRIMARY KEY, ADD PRIMARY KEY (order_id, person_id)');
requireDossier(!Dossier::available($pdo), 'A non-unique order identifier cannot safely drive the projection');

echo "M01.3 dossier: schema guard, explicit attribution, receivables, exact totals and pagination passed.\n";
