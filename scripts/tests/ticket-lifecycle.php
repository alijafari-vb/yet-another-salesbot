<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Telegram\Support\TicketInbox;
use Faoxima\Telegram\Support\TicketReplies;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = [getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]];
$pdo = new PDO(...$connection);
$pdo->exec("CREATE TABLE support_message (
    id INT AUTO_INCREMENT PRIMARY KEY, Tracking VARCHAR(100), idsupport VARCHAR(100), iduser VARCHAR(100),
    name_departman VARCHAR(100), text TEXT, result TEXT, time VARCHAR(200), reply_to_id INT,
    status ENUM('Answered','Pending','Unseen','Customerresponse','close'), INDEX (Tracking)
) ENGINE=InnoDB");
$pdo->exec("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,status) VALUES
    ('case-one','90','10','Fixture','Question','user','Unseen'),
    ('case-two','90','20','Fixture','Another question','user','Unseen')");

$staff = ['id_admin' => '90', 'rule' => 'support'];
$customer = ['id_admin' => '10', 'rule' => 'user'];
verify(PanelAccess::allows($staff, 'tickets.php', 'POST', '99', 'reply')
    && PanelAccess::allows($staff, 'tickets.php', 'POST', '99', 'close')
    && PanelAccess::allows($staff, 'tickets.php', 'POST', '99', 'reopen')
    && !PanelAccess::allows($staff, 'tickets.php', 'POST', '99', 'delete')
    && !PanelAccess::allows($customer, 'tickets.php', 'POST', '99', 'reply'), 'Panel authorization preserves the support role boundary');

verify(TicketReplies::close($pdo, 'case-one', '20') === 'missing', 'A different customer cannot change the thread');
verify(TicketReplies::reopen($pdo, 'case-one', '10') === 'unchanged', 'Reopen does not change an unanswered open ticket');
verify(TicketReplies::close($pdo, 'case-one', '10') === 'changed'
    && TicketReplies::close($pdo, 'case-one', '10') === 'unchanged', 'Only the first close is eligible for a notification');
verify(TicketReplies::record($pdo, 'case-one', '10', 'Customer reply while closed') === 'closed', 'Closed ticket rejects a customer reply');

$pdo->exec("CREATE TRIGGER reject_ticket_transition BEFORE UPDATE ON support_message FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture rejects status updates'");
try {
    TicketReplies::recordStaff($pdo, 'case-one', '10', 'Fixture failed staff reply', 1);
    throw new RuntimeException('The fixture must fail the thread status update');
} catch (PDOException $error) {
    verify($error->getCode() === '45000', 'The simulated database failure was reached');
} finally {
    $pdo->exec('DROP TRIGGER reject_ticket_transition');
}
verify((int) $pdo->query("SELECT COUNT(*) FROM support_message WHERE Tracking='case-one'")->fetchColumn() === 1
    && $pdo->query('SELECT status FROM support_message WHERE id=1')->fetchColumn() === 'close', 'A failed status update rolls the staff reply back');

$guard = new PDO(...$connection);
$guard->beginTransaction();
try {
    $guard->query('SELECT id FROM support_message WHERE id=1 FOR UPDATE')->fetchColumn();
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
    try {
        TicketReplies::recordStaff($pdo, 'case-one', '10', 'Waits for the shared lock', 1);
        throw new RuntimeException('Expected the staff writer to wait on the root message');
    } catch (PDOException $error) {
        verify((int) ($error->errorInfo[1] ?? 0) === 1205, 'The same lock serializes support and customer writes');
    }
} finally {
    $guard->rollBack();
}

verify(TicketReplies::reopen($pdo, 'case-one', '10') === 'changed'
    && TicketReplies::reopen($pdo, 'case-one', '10') === 'unchanged', 'Only the first reopening is eligible for a notification');
verify(TicketReplies::record($pdo, 'case-one', '10', 'Another customer reply', 1) === 'recorded', 'A reopened ticket accepts the owner reply');
verify(TicketReplies::recordStaff($pdo, 'case-one', '10', 'Support follows up', 2), 'Staff reply is recorded');
$latest = $pdo->query("SELECT result,status,reply_to_id FROM support_message WHERE Tracking='case-one' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
verify($latest === ['result' => 'admin', 'status' => 'Answered', 'reply_to_id' => null], 'The reply is answered without a cross-thread quote');
verify($pdo->query('SELECT status FROM support_message WHERE id=2')->fetchColumn() === 'Unseen', 'The unrelated ticket stays untouched');
verify(TicketReplies::close($pdo, 'case-one', '10') === 'changed'
    && TicketReplies::recordStaff($pdo, 'case-one', '10', 'Support reopens by answering', 1)
    && TicketReplies::record($pdo, 'case-one', '10', 'Customer continues') === 'recorded',
    'An authorized staff reply reopens a closed ticket for the same customer');

$pdo->exec("INSERT INTO support_message (Tracking,idsupport,iduser,name_departman,text,result,status) VALUES
    ('legacy-mixed','90','10','Fixture','Older closed message','user','close'),
    ('legacy-mixed','90','10','Fixture','Current staff reply','admin','Answered')");
$legacy = TicketInbox::forCustomer($pdo, '10', 1);
verify(count($legacy) === 1 && $legacy[0]['Tracking'] === 'legacy-mixed'
    && $legacy[0]['status'] === 'Answered' && (int) $legacy[0]['cnt'] === 2,
    'The latest message determines the status of an upgraded thread with mixed statuses');
$nextPage = TicketInbox::forCustomer($pdo, '10', 1, 1);
verify(count($nextPage) === 1 && $nextPage[0]['Tracking'] === 'case-one'
    && TicketInbox::forCustomer($pdo, '10', 1, 2) === [], 'Customer pagination preserves ordering');
$otherCustomer = TicketInbox::forCustomer($pdo, '20', 20);
verify(count($otherCustomer) === 1 && $otherCustomer[0]['Tracking'] === 'case-two', 'Customer lists only include owned threads');

echo "Ticket roles, transitions, rollback, root lock, reply ownership and legacy inbox regressions passed.\n";
