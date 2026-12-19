<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesAssignments as Assignments;
use Faoxima\Admin\Reporting\ManualSalesDossier as Dossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema as Schema;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function check(bool $valid, string $reason): void
{
    if (!$valid) {
        throw new RuntimeException($reason);
    }
}

function rejects(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception instanceof $class) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException("Expected $class.");
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

if (($argv[1] ?? '') === 'submit-dossier-form') {
    [$order, $person, $token] = array_slice($argv, 2);
    $actorId = '101';
    $personId = $search = '';
    $_GET = ['assign' => 'debtor', 'id' => $order];
    $_POST = ['_action' => 'assign_person', 'assignment_token' => $token, 'person_id' => $person, 'reason' => 'ثبت از فرم پرونده'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['fx_dossier_forms'][$token] = [
        'target' => Assignments::target($pdo, 'debtor', $order),
        'candidates' => array_column(Dossier::people($pdo, $person)['items'], null, 'id'),
        'actor' => $actorId, 'args' => $_GET, 'until' => time() + 60,
    ];
    $input = static fn (string $key): string => $_GET[$key] ?? '';
    $post = static fn (string $key): string => $_POST[$key] ?? '';
    $url = static fn (array $args): string => 'manual_sales_people.php?' . http_build_query($args);
    require dirname(__DIR__, 2) . '/panel/lib/manual-sales-assignment.php';
    throw new RuntimeException('The successful assignment handler must redirect.');
}

$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
ManualSales::install($pdo);
check(Schema::inspect($pdo)['legacy_ready'] && count(Schema::inspect($pdo)['missing']) === 4, 'Absent tables are detected');
$pdo->exec('CREATE TABLE admin_manual_order_debtor (order_id INT PRIMARY KEY) ENGINE=InnoDB');
rejects(RuntimeException::class, fn () => Schema::install($pdo));
check(count(Schema::inspect($pdo)['missing']) === 3, 'Preflight refuses incompatible snapshots before performing DDL');
$pdo->exec('DROP TABLE admin_manual_order_debtor');
Schema::install($pdo);
check(Schema::writable($pdo) && Dossier::available($pdo), 'A clean install supports read and write');
$pdo->exec('DROP TABLE admin_manual_person_event');

$legacyPerson = 'b000000000000001';
$pdo->prepare('INSERT INTO admin_manual_person (id,display_name,created_at) VALUES (?,?,1700000000)')->execute([$legacyPerson, 'مشتری هم‌نام']);
check(Schema::inspect($pdo)['missing'] === ['admin_manual_person_event'] && !Schema::writable($pdo), 'A partial upgrade keeps the write gate closed');
Schema::install($pdo);
Schema::install($pdo);
check(Dossier::person($pdo, $legacyPerson)['person']['display_name'] === 'مشتری هم‌نام'
    && Assignments::history($pdo, $legacyPerson) === [], 'Idempotent upgrades preserve old people without fabricating events');

$event = static fn (): string => bin2hex(random_bytes(16));
$create = $event();
$newPerson = Assignments::createPerson($pdo, 'مشتری هم‌نام', '101', $create);
rejects(PDOException::class, fn () => Assignments::createPerson($pdo, 'مشتری هم‌نام', '101', $create));
check($newPerson !== $legacyPerson && count(Dossier::people($pdo, 'مشتری هم‌نام')['items']) === 2,
    'Homonyms stay distinct and replayed creation rolls back');

$sub = 'c000000000000001';
$otherSub = 'c000000000000002';
$order = 'd000000000000001';
$otherOrder = 'd000000000000002';
check(PanelAccess::afterLogin('manual_sales_people.php?assign=debtor&id=' . $order,
    ['rule' => 'administrator'], null) === 'manual_sales_people.php?assign=debtor&id=' . $order,
    'Login resumes the reviewed assignment destination');
$addSub = $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
    VALUES (?,'r1','Fixture',?,1700000000)");
$addSub->execute([$sub, 'first-fixture']);
$addSub->execute([$otherSub, 'second-fixture']);
$addOrder = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,subscription_id,order_kind)
    VALUES (?,'101','r1','Fixture','fixture',10,10,780000,2,'delivered',1700000100,?,'renew')");
$addOrder->execute([$order, $sub]);
$addOrder->execute([$otherOrder, $otherSub]);
$oldOwner = Assignments::preview($pdo, 'owner', $sub, $legacyPerson, 'تطبیق پروندهٔ اصلی');
Assignments::confirm($pdo, $oldOwner, '101', $event());
$oldDebtor = Assignments::preview($pdo, 'debtor', $order, $legacyPerson, 'تطبیق رسید سفارش');
check($oldDebtor['target']['subscription_id'] === $sub && $oldDebtor['customer']['id'] === $legacyPerson, 'Preview binds exact due order, subscription and person');
$pdo->exec("UPDATE admin_manual_sale SET payment_revision=1 WHERE id='d000000000000001'");
rejects(InvalidArgumentException::class, fn () => Assignments::confirm($pdo, $oldDebtor, '101', $event()));
check(Dossier::person($pdo, $legacyPerson)['totals']['outstanding'] === '0', 'A stale preview leaves the dossier untouched');
$review = Assignments::preview($pdo, 'debtor', $order, $legacyPerson, 'تطبیق دوباره سفارش');
$assignmentEvent = $event();
Assignments::confirm($pdo, $review, '101', $assignmentEvent);
rejects(InvalidArgumentException::class, fn () => Assignments::confirm($pdo, $review, '101', $assignmentEvent));
rejects(InvalidArgumentException::class, fn () => Assignments::preview($pdo, 'debtor', $order, $newPerson, 'تغییر بدهکار ثبت‌شده'));

$unrelated = Assignments::preview($pdo, 'debtor', $otherOrder, $newPerson, 'سفارش دوم');
rejects(PDOException::class, fn () => Assignments::confirm($pdo, $unrelated, '101', $assignmentEvent));
check(Assignments::target($pdo, 'debtor', $otherOrder)['person_id'] === null, 'A failed audit write rolls back its binding');
$owner = Assignments::preview($pdo, 'owner', $sub, $newPerson, 'انتقال ثبت‌شده در پرونده');
Assignments::confirm($pdo, $owner, '102', $event());
$from = Dossier::person($pdo, $legacyPerson);
$to = Dossier::person($pdo, $newPerson);
check($from['totals']['outstanding'] === '780000' && $to['totals']['outstanding'] === '0'
    && array_column($to['subscriptions']['items'], 'id') === [$sub]
    && $from['orders']['items'][0]['owner_id'] === $newPerson, 'Ownership transfer preserves the debtor and money');
$events = Assignments::history($pdo, $newPerson);
$transfer = array_values(array_filter($events, static fn (array $row): bool => $row['operation'] === 'owner'))[0];
check($transfer['actor_id'] === '102' && $transfer['reason'] === 'انتقال ثبت‌شده در پرونده'
    && $transfer['previous_person_id'] === $legacyPerson, 'Transfer audit records actor, explanation and previous owner');
$form = proc_open([PHP_BINARY, __FILE__, 'submit-dossier-form', $otherOrder, $newPerson, $event()],
    [1 => STDOUT, 2 => STDERR], $pipes);
check(is_resource($form) && proc_close($form) === 0, 'Submitting the reviewed directory result succeeds');
check(Assignments::target($pdo, 'debtor', $otherOrder)['person_id'] === $newPerson,
    'Directory totals are display fields and do not prevent form assignment');
check((string) $pdo->query('SELECT SUM(amount) FROM admin_manual_sale')->fetchColumn() === '1560000'
    && (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale_payment')->fetchColumn() === 0,
    'Assignments do not write to the legacy payment ledger');

echo "M01.4 dossier: schema preflight, compatible upgrade, homonyms, reviewed assignments, stale and replay rejection, audit rollback and owner isolation passed.\n";
