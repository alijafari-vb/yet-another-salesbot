<?php

declare(strict_types=1);

use Faoxima\Telegram\Handlers\Tickets;
use Faoxima\Telegram\Support\TicketReplies;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function sendmessage($chat, $text, $keyboard = null, $format = null): array
{
    $GLOBALS['ticketCalls'][] = ['send', (string) $chat, $text, $keyboard];
    return ['ok' => true];
}

function Editmessagetext($chat, $message, $text, $keyboard = null, $format = null): array
{
    $GLOBALS['ticketCalls'][] = ['edit', (string) $chat, $text, $keyboard];
    return ['ok' => true];
}

function telegram(string $method, array $parameters): array
{
    $GLOBALS['ticketCalls'][] = [$method, (string) $parameters['chat_id'], $parameters];
    return ['ok' => true];
}

function jdate(string $format, mixed ...$unused): string
{
    return 'fixture time';
}

function expectTicket(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function ticketCall(PDO $pdo, string $route, string $owner, string $tracking = '', bool $miniApp = false): array
{
    $find = $pdo->prepare('SELECT * FROM user WHERE id = ?');
    $find->execute([$owner]);
    $user = $find->fetch(PDO::FETCH_ASSOC);
    $datain = $route;
    $mrow = $randomString = $stmt = null;
    $GLOBALS['ticketCalls'] = [];
    Tickets::handle(
        _rx_nav_styles: [], backuser: null, caption: '', dataget: [$route, $tracking], datain: $datain,
        datatextbot: ['dyn_tickets_not_available' => 'Ticket unavailable'], domainhosts: 'fixture.invalid',
        from_id: $owner, keyboard: null, list_departman: null, message_id: 1, mrow: $mrow, pdo: $pdo,
        photo: false, photoid: null, randomString: $randomString,
        setting: ['Channel_Report' => '', 'miniapp_ticket_mode' => $miniApp ? '1' : '0'],
        stmt: $stmt, supportoption: null, telegramRoute: $route, text: $route === 'ticket_submit' ? 'Fixture reply' : '',
        textbotlang: ['users' => ['backbtn' => 'Back']], tkCancelKb: null,
        update: $route === 'ticket_submit' ? ['message' => []] : ['callback_query' => []],
        user: $user, username: 'fixture', video: false, videoid: null,
    );
    return $GLOBALS['ticketCalls'];
}

$pdo = new PDO(
    getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty fixture database is required.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
);
$GLOBALS['pdo'] = $pdo;
$GLOBALS['setting'] = ['redis_enabled' => 'off'];
$pdo->exec("CREATE TABLE user (id VARCHAR(100) PRIMARY KEY, Processing_value TEXT, step VARCHAR(50), step_stack TEXT)");
$pdo->exec("INSERT INTO user VALUES ('101','0','home',NULL), ('202','0','home',NULL)");
$pdo->exec("CREATE TABLE topicid (idreport VARCHAR(100), report VARCHAR(100))");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(100), text TEXT)");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE support_message (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, Tracking VARCHAR(100) NOT NULL,
    idsupport VARCHAR(100) NOT NULL, iduser VARCHAR(100) NOT NULL, name_departman VARCHAR(100) NOT NULL,
    text TEXT NOT NULL, result TEXT NOT NULL, time VARCHAR(200) NOT NULL,
    status ENUM('Answered','Pending','Unseen','Customerresponse','close') NOT NULL,
    reply_to_id INT UNSIGNED, KEY idx_sm_tracking (Tracking), KEY idx_sm_iduser (iduser)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$add = $pdo->prepare("INSERT INTO support_message (id, Tracking, iduser, text, result, status, idsupport, name_departman, time)
    VALUES (?, ?, ?, ?, ?, ?, '303', 'fixture support', '2026-01-01 00:00:00')");
foreach ([
    [11, 'first', '101', "[[subj:First subject]]\nFirst question", 'user', 'Unseen'],
    [12, 'first', '101', "First admin reply\n[[photo:first_photo]]\n[[video:first_video]]", 'admin', 'Answered'],
    [21, 'second', '202', 'Second question', 'user', 'Unseen'],
    [22, 'second', '202', "Second admin reply\n[[photo:second_photo]]", 'admin', 'Answered'],
    [31, 'mixed', '101', 'Ambiguous customer row', 'user', 'Unseen'],
    [32, 'mixed', '202', "[[photo:mixed_photo]]", 'admin', 'Answered'],
    [41, 'closed', '101', 'Previously open', 'user', 'Unseen'],
    [42, 'closed', '101', 'Closed by support', 'admin', 'close'],
    [51, 'replaced', '101', 'Original ticket root', 'user', 'Unseen'],
    [61, 'later_closed', '101', 'Open during composition', 'user', 'Unseen'],
] as $row) {
    $add->execute($row);
}

$ticketRows = static fn () => $pdo->query('SELECT * FROM support_message ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$userRows = static fn () => $pdo->query('SELECT * FROM user ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$initialTickets = $ticketRows();
$initialUsers = $userRows();
foreach (['101' => ['first', 'second'], '202' => ['second', 'first']] as $owner => [$own, $foreign]) {
    $list = json_encode(ticketCall($pdo, 'ticket_list', (string) $owner));
    expectTicket(str_contains($list, 'ticketopen_' . $own)
        && !str_contains($list, 'ticketopen_' . $foreign) && !str_contains($list, 'ticketopen_mixed'), 'List included an unauthorized thread');
    foreach (['ticket_open', 'ticket_album', 'ticket_reply', 'ticket_close'] as $route) {
        $missing = [['send', (string) $owner, 'Ticket unavailable', null]];
        foreach ([$foreign, 'mixed', 'missing'] as $tracking) {
            expectTicket(ticketCall($pdo, $route, (string) $owner, $tracking) === $missing, 'Inaccessible ticket response differed');
        }
    }
}
expectTicket($ticketRows() === $initialTickets && $userRows() === $initialUsers, 'Rejected routes changed ticket or conversation data');

$detail = ticketCall($pdo, 'ticket_open', '101', 'first');
expectTicket($detail[0][0] === 'edit' && str_contains($detail[0][2], 'First admin reply')
    && !str_contains($detail[0][2], 'Second admin reply'), 'Normal owned thread lost its admin response');
$album = ticketCall($pdo, 'ticket_album', '101', 'first');
expectTicket(count($album) === 1 && $album[0] === ['sendMediaGroup', '101', [
    'chat_id' => '101',
    'media' => [['type' => 'photo', 'media' => 'first_photo'], ['type' => 'video', 'media' => 'first_video']],
]], 'Album did not contain exactly the owned media');
$closed = ticketCall($pdo, 'ticket_open', '101', 'closed');
expectTicket(!str_contains($closed[0][3], 'ticketmsg_'), 'Latest closed status did not hide reply navigation');
expectTicket($userRows() === $initialUsers, 'Read-only operations changed the reply draft');

$proc = $pdo->prepare("UPDATE user SET Processing_value = ?, step = 'tk_desc' WHERE id = '101'");
foreach ([
    ['ctx' => 'reply', 't' => 'second', 'root_id' => 21],
    ['ctx' => 'reply', 't' => 'mixed', 'root_id' => 31],
    ['ctx' => 'reply', 't' => 'first'],
] as $draft) {
    $proc->execute([json_encode($draft, JSON_THROW_ON_ERROR)]);
    $calls = ticketCall($pdo, 'ticket_submit', '101');
    expectTicket($calls === [['send', '101', 'Ticket unavailable', null]] && $ticketRows() === $initialTickets,
        'Invalid draft changed a ticket or notified staff');
}
ticketCall($pdo, 'ticket_reply', '101', 'replaced');
$pdo->exec("DELETE FROM support_message WHERE id = 51");
$add->execute([52, 'replaced', '101', 'Replacement ticket', 'user', 'Unseen']);
$before = $ticketRows();
expectTicket(ticketCall($pdo, 'ticket_submit', '101') === [['send', '101', 'Ticket unavailable', null]]
    && $ticketRows() === $before, 'Draft was replayed against a replacement root');

ticketCall($pdo, 'ticket_reply', '101', 'later_closed');
expectTicket(TicketReplies::close($pdo, 'later_closed', '101') !== null, 'Fixture close was not recorded');
$before = $ticketRows();
$calls = ticketCall($pdo, 'ticket_submit', '101');
expectTicket(count($calls) === 1 && $calls[0][1] === '101' && $ticketRows() === $before, 'Close during composition let reply mutate or notify staff');

$start = ticketCall($pdo, 'ticket_reply', '101', 'first');
expectTicket(str_contains($start[0][3], 'tk_media_no'), 'Valid reply navigation was lost');
$draft = json_decode($pdo->query("SELECT Processing_value FROM user WHERE id = '101'")->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
expectTicket($draft['root_id'] === 11, 'Reply entry did not bind the conversation to the root');
ticketCall($pdo, 'ticket_text_only', '101');
$calls = ticketCall($pdo, 'ticket_submit', '101');
expectTicket(count($calls) === 2 && $calls[0][1] === '303' && $calls[1][1] === '101', 'Valid reply did not notify staff and customer');
expectTicket($pdo->query("SELECT text FROM support_message WHERE Tracking = 'first' ORDER BY id DESC LIMIT 1")->fetchColumn() === 'Fixture reply',
    'Valid reply was not stored in the owned thread');

$calls = ticketCall($pdo, 'ticket_close', '101', 'first');
expectTicket(count($calls) === 2 && $calls[0][1] === '303' && $calls[1][1] === '101', 'Valid close did not notify the expected recipients');
expectTicket((int) $pdo->query("SELECT COUNT(*) FROM support_message WHERE Tracking = 'first' AND status = 'close'")->fetchColumn() === 3
    && $pdo->query("SELECT status FROM support_message WHERE id = 22")->fetchColumn() === 'Answered', 'Close modified the wrong thread');

$redirect = ticketCall($pdo, 'ticket_open', '101', 'first', true);
$redirectKeyboard = json_decode($redirect[0][3], true, flags: JSON_THROW_ON_ERROR);
expectTicket($redirect[0][0] === 'edit'
    && $redirectKeyboard['inline_keyboard'][0][0]['web_app']['url'] === 'https://fixture.invalid/app/#/tickets',
    'Mini App redirect changed');
echo "Direct Telegram ticket ownership, navigation, media, reply and close fixtures passed.\n";
