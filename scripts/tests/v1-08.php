<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualReceiptControl;
use Faoxima\Admin\Reporting\ManualSaleReceipts;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesAssignments;
use Faoxima\Admin\Reporting\ManualSalesDossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Admin\Telegram\Handlers\ManualSaleConversation;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));

function checkV108(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function sendmessage($owner, $message, $keyboard = null, ...$args): array
{
    $GLOBALS['v108Replies'][] = [$owner, $message, $keyboard];
    return ['ok' => true];
}

function telegram($method, $args): array
{
    $GLOBALS['v108Telegram'][] = [$method, $args];
    return ['ok' => true];
}

function Editmessagetext($owner, $messageId, $message, $keyboard, ...$args): array
{
    return sendmessage($owner, $message, $keyboard);
}

function deletemessage($chat, $message): array
{
    return ['ok' => true];
}

function sendphoto($owner, CURLFile $photo, string $caption, ?array &$delivery = null): array
{
    $delivery = ['delivery_status' => 'completed'];
    return [
        'ok' => true
    ];
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$pdo->exec("CREATE TABLE user (id VARCHAR(32) PRIMARY KEY, step VARCHAR(50) DEFAULT 'home', Processing_value TEXT)");
$pdo->exec("INSERT INTO user (id,step,Processing_value) VALUES ('10','home','0'),('11','home','0')");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10), keyboardmain TEXT, Channel_Report VARCHAR(32),
    inlinebtnmain VARCHAR(16), roll_Status VARCHAR(16), Bot_Status VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off','','-100123','oninline','rolleoff','botstatuson')");
$pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(32), value VARCHAR(32))");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(32), rule VARCHAR(20))");
$pdo->exec("INSERT INTO admin VALUES ('10','administrator'),('11','support')");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(32), text TEXT)");
$pdo->exec("CREATE TABLE channels (link VARCHAR(32))");
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)");
$pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(64), name_panel VARCHAR(300), type VARCHAR(32), status VARCHAR(16))");
$pdo->exec("INSERT INTO marzban_panel VALUES (1,'r1','Rebecca Fixture','rebecca','active')");

ManualSales::install($pdo);
ManualSalesDossierSchema::install($pdo);
ManualSaleReceipts::install($pdo);
ManualReceiptControl::setAccepting($pdo, true);

$now = time();
$s1 = 'aaaaaaaaaaaaaaa1';
$s2 = 'aaaaaaaaaaaaaaa2';
$o1 = 'bbbbbbbbbbbbbbb1';
$o2 = 'bbbbbbbbbbbbbbb2';
$addSub = $pdo->prepare('INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,snapshot,created_at)
    VALUES (?,?,?,?,?,?)');
$snapshot = json_encode(['status' => 'active', 'expire' => $now + 30 * 86400, 'data_limit' => 10 * RX_PF_GIB,
    'used_traffic' => 0, 'observed_at' => $now]);
$addSub->execute([$s1, 'r1', 'Rebecca Fixture', 'sub-debt', $snapshot, $now]);
$addSub->execute([$s2, 'r2', 'Rebecca Fixture', 'sub-settled', $snapshot, $now]);
$addSale = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,paid_at,payment_revision,subscription_id,order_kind)
    VALUES (?,'10','r1','Rebecca Fixture',?,10,10,?,2,'delivered',?,?,?,?,?)");
$addSale->execute([$o1, 'sub-debt', 100000, $now, null, 0, $s1, 'sale']);
$addSale->execute([$o2, 'sub-settled', 50000, $now, $now, 1, $s2, 'sale']);

$GLOBALS['v108Replies'] = [];
$GLOBALS['v108Telegram'] = [];
$GLOBALS['callback_query_id'] = '';
$GLOBALS['message_id'] = 1;
$GLOBALS['from_id'] = '10';
$GLOBALS['setting'] = [];
$access = TelegramAccess::forSender('10', ['10', '11']);
$staffAccess = TelegramAccess::forSender('11', ['10', '11']);

$send = static function (string $input, bool $callback = true, string $role = 'administrator', string $chatType = 'private',
    ?array $overrideUser = null) use ($pdo, $access, $staffAccess): bool {
    $sender = $role === 'support' ? '11' : '10';
    $chat = ['id' => $chatType === 'private' ? $sender : '-100123', 'type' => $chatType];
    $update = $callback ? ['callback_query' => ['data' => $input, 'message' => ['chat' => $chat], 'id' => 'v108']]
        : ['message' => ['chat' => $chat, 'text' => $input]];
    $user = $overrideUser;
    if ($user === null) {
        $statement = $pdo->prepare('SELECT * FROM user WHERE id=?');
        $statement->execute([$sender]);
        $user = $statement->fetch(PDO::FETCH_ASSOC);
    }
    $GLOBALS['v108Replies'] = [];
    $GLOBALS['v108Telegram'] = [];
    $GLOBALS['callback_query_id'] = '';
    return ManualSaleConversation::handle($pdo, $role === 'support' ? $staffAccess : $access, $role, $update, $user);
};
$last = static fn (): array => end($GLOBALS['v108Replies']) ?: [];
$said = static function (string $needle): bool {
    foreach ($GLOBALS['v108Replies'] as $reply) {
        if (str_contains((string) ($reply[1] ?? ''), $needle)) {
            return true;
        }
    }
    return false;
};
$buttons = static function (?array $reply = null) use ($last): array {
    $reply ??= $last();
    $rows = $reply[2]['inline_keyboard'] ?? [];
    $flat = [];
    foreach ($rows as $row) {
        foreach ($row as $button) {
            $flat[] = $button;
        }
    }
    return $flat;
};
$callbackFor = static function (string $prefix, ?array $reply = null) use ($buttons): ?string {
    foreach ($buttons($reply) as $button) {
        if (str_starts_with((string) ($button['callback_data'] ?? ''), $prefix)) {
            return (string) $button['callback_data'];
        }
    }
    return null;
};
$draft = static function (string $admin = '10') use ($pdo): array {
    $query = $pdo->prepare('SELECT step,Processing_value FROM user WHERE id=?');
    $query->execute([$admin]);
    $row = $query->fetch(PDO::FETCH_ASSOC) ?: [];
    $value = json_decode((string) ($row['Processing_value'] ?? ''), true);
    return is_array($value) ? $value : [];
};
$receipts = static fn (string $order): int => (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_sale_receipt WHERE sale_id="
    . $pdo->quote($order))->fetchColumn();
$payments = static fn (string $order): int => (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_sale_payment WHERE sale_id="
    . $pdo->quote($order))->fetchColumn();

// Create a customer dossier through the bot menu.
checkV108($send('adminsale:personnew') && str_contains($last()[1], 'نام پرونده'), 'Creating a person prompts for a name');
checkV108($send('مشتری اول', false), 'Person name is accepted');
$person1 = $pdo->query("SELECT id FROM admin_manual_person WHERE display_name='مشتری اول'")->fetchColumn();
checkV108(is_string($person1) && ManualSales::validId($person1) && str_contains($last()[1], 'ایجاد شد'),
    'The bot creates the person through ManualSalesAssignments');

// Assign the order debtor with an explicit preview and confirmation, then replay the confirm callback.
$send('adminsale:assign:debtor:' . $o1);
checkV108(($draft()['stage'] ?? '') === 'assign_search', 'Debtor assignment starts with a dossier search');
$send('مشتری اول', false);
$pick = $callbackFor('adminsale:assigpick:');
checkV108($pick !== null && str_contains(implode(' ', array_column($buttons(), 'text')), 'مشتری اول'),
    'Matching dossiers are shown for selection');
$send($pick);
checkV108(($draft()['stage'] ?? '') === 'assign_reason', 'Selecting a dossier requests the assignment reason');
$send('تطبیق رسید اول', false);
$confirm = $callbackFor('adminsale:assignok:');
checkV108($confirm !== null && str_contains($last()[1], 'پیش‌نمایش انتساب')
    && str_contains($last()[1], 'مشتری اول') && ManualSalesAssignments::target($pdo, 'debtor', $o1)['person_id'] === null,
    'Preview does not bind the debtor before confirmation');
$send($confirm);
checkV108(ManualSalesAssignments::target($pdo, 'debtor', $o1)['person_id'] === $person1
    && str_contains($last()[1], 'بدهکار سفارش ثبت شد'), 'Confirming binds the debtor through ManualSalesAssignments');
$send($confirm);
checkV108(ManualSalesAssignments::target($pdo, 'debtor', $o1)['person_id'] === $person1
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_person_event WHERE order_id=" . $pdo->quote($o1))->fetchColumn() === 1,
    'Replaying the confirm callback creates no second audit or binding');

// Explicitly opt the reconciled unpaid order into the partial receipt ledger.
ManualSaleReceipts::enable($pdo, $o1);
$send('adminsale:view:' . $o1);
$detailKeys = array_column($buttons(), 'callback_data');
checkV108(in_array('adminsale:rcv:' . $o1, $detailKeys, true)
    && !in_array('adminsale:pay:' . $o1, $detailKeys, true) && !in_array('adminsale:amount:' . $o1, $detailKeys, true)
    && !str_contains($last()[1], 'در پنل وب انجام می‌شود'), 'Managed orders expose the bot receipt action only');

// Partial receipt from the bot, then exact duplicate update replay with the same stale draft/user.
$send('adminsale:rcv:' . $o1);
checkV108(($draft()['stage'] ?? '') === 'receipt_amount' && ($draft()['command'] ?? '') !== '',
    'Receipt flow captures revision, generation and command key');
$send('30000', false);
$methodButton = $callbackFor('adminsale:rcvm:transfer:');
checkV108($methodButton !== null && ($draft()['stage'] ?? '') === 'receipt_method', 'Amount advances to the shared method choices');
$send($methodButton);
checkV108(($draft()['stage'] ?? '') === 'receipt_reason', 'Method selection advances to the reason prompt');
$staleUser = (static function () use ($pdo): array {
    $query = $pdo->prepare("SELECT * FROM user WHERE id='10'");
    $query->execute();
    return $query->fetch(PDO::FETCH_ASSOC);
})();
$reasonUpdate = ['message' => ['chat' => ['id' => '10', 'type' => 'private'], 'text' => 'Bank ref 1']];
$replayed = false;
$GLOBALS['v108Replies'] = [];
$GLOBALS['callback_query_id'] = '';
$replayed = ManualSaleConversation::handle($pdo, $access, 'administrator', $reasonUpdate, $staleUser);
$firstReceiptReply = end($GLOBALS['v108Replies']) ?: [];
$order = ManualSales::find($pdo, $o1);
checkV108($replayed && ManualSales::collected($order) === 30000 && $receipts($o1) === 1 && $payments($o1) === 1
    && ManualSales::status($order) === 'دریافت جزئی', 'Bot partial receipt updates the shared order projection');
$GLOBALS['v108Replies'] = [];
$GLOBALS['callback_query_id'] = '';
$replayHandled = ManualSaleConversation::handle($pdo, $access, 'administrator', $reasonUpdate, $staleUser);
checkV108($replayHandled && ManualSales::collected(ManualSales::find($pdo, $o1)) === 30000
    && $receipts($o1) === 1 && $payments($o1) === 1,
    'Replaying the same text update with the same command key has no second effect');
$send($methodButton);
checkV108(ManualSales::collected(ManualSales::find($pdo, $o1)) === 30000
    && $receipts($o1) === 1 && $payments($o1) === 1,
    'Replaying the receipt callback after completion has no second effect');
$send('adminsale:amount:' . $o1);
$send('adminsale:pay:' . $o1);
checkV108((int) ManualSales::find($pdo, $o1)['amount'] === 100000 && ManualSales::collected(ManualSales::find($pdo, $o1)) === 30000,
    'Managed receipt orders reject legacy amount/payment callbacks');

// History shows method, document/receipt identifiers and a reversal action.
$send('adminsale:history:' . $o1 . ':0');
$historyText = $last()[1];
$reverseButton = $callbackFor('adminsale:rev:' . $o1 . ':');
checkV108(str_contains($historyText, 'واریز بانکی') && str_contains($historyText, 'سند #1')
    && str_contains($historyText, 'Bank ref 1') && $reverseButton !== null,
    'Receipt history exposes method, revision and reversible action like the web');

// Reverse the receipt through the bot and replay the same reason text.
$send($reverseButton);
checkV108(($draft()['stage'] ?? '') === 'reverse_reason', 'Reversal asks for the same reason required by the web');
$reverseText = 'Duplicate bank transfer';
$send($reverseText, false);
$order = ManualSales::find($pdo, $o1);
checkV108(ManualSales::collected($order) === 0 && $order['paid_at'] === null && $receipts($o1) === 2
    && $payments($o1) === 2 && $said('ابطال دریافت ثبت شد'), 'Bot reversal reopens the exact receipt amount');
$send($reverseText, false);
checkV108(ManualSales::collected(ManualSales::find($pdo, $o1)) === 0 && $receipts($o1) === 2 && $payments($o1) === 2,
    'Replaying the reversal text after completion is ignored');
$send('adminsale:history:' . $o1 . ':0');
checkV108(str_contains($last()[1], 'ابطال دریافت 30,000 تومان') && str_contains($last()[1], 'دریافت #1')
    && str_contains($last()[1], 'واریز بانکی') && str_contains($last()[1], $reverseText),
    'Reversal history keeps the original receipt method and identifier');

// Stale generation from a paused/resumed ledger is rejected without a second write.
$send('adminsale:rcv:' . $o1);
$send('10000', false);
$send($callbackFor('adminsale:rcvm:card:'));
ManualReceiptControl::setAccepting($pdo, false);
ManualReceiptControl::setAccepting($pdo, true);
$send('Stale form', false);
checkV108(ManualSales::collected(ManualSales::find($pdo, $o1)) === 0 && $receipts($o1) === 2
    && str_contains($last()[1], 'بازگشایی دفتر'), 'Stale receipt generation is refused before any write');

// Paused panes remain readable but expose no receipt or reversal action.
ManualReceiptControl::setAccepting($pdo, false);
$send('adminsale:view:' . $o1);
$pausedKeys = array_column($buttons(), 'callback_data');
checkV108(!in_array('adminsale:rcv:' . $o1, $pausedKeys, true) && str_contains($last()[1], 'متوقف'),
    'Paused ledger hides the receipt action and explains the pause');
$send('adminsale:history:' . $o1 . ':0');
checkV108(!str_contains(implode(' ', array_column($buttons(), 'callback_data')), 'adminsale:rev:')
    && str_contains($last()[1], 'متوقف'), 'Paused ledger hides reversal actions');
$send('adminsale:rcv:' . $o1);
checkV108($receipts($o1) === 2 && str_contains($last()[1], 'متوقف'), 'Paused ledger refuses a direct receipt callback');
ManualReceiptControl::setAccepting($pdo, true);

// Owner assignment can create a new dossier inside the flow, then transfer to an existing dossier.
$send('adminsale:assign:owner:' . $s2);
$send('مشتری دوم', false);
$newPersonButton = $callbackFor('adminsale:assignnew:');
checkV108($newPersonButton !== null && str_contains($last()[1], 'پرونده‌ای با این عبارت پیدا نشد'),
    'Owner assignment offers creating a missing dossier');
$send($newPersonButton);
$send('مشتری دوم', false);
$person2 = $pdo->query("SELECT id FROM admin_manual_person WHERE display_name='مشتری دوم'")->fetchColumn();
checkV108(is_string($person2) && ManualSales::validId($person2) && ($draft()['stage'] ?? '') === 'assign_reason',
    'Creating a dossier inside assignment advances to the reason step');
$send('مالک واقعی اشتراک', false);
$ownerConfirm = $callbackFor('adminsale:assignok:');
checkV108($ownerConfirm !== null && ManualSalesAssignments::target($pdo, 'owner', $s2)['person_id'] === null,
    'Owner preview does not write the binding');
$send($ownerConfirm);
checkV108(ManualSalesAssignments::target($pdo, 'owner', $s2)['person_id'] === $person2,
    'Owner assignment is confirmed through ManualSalesAssignments');
$send('adminsale:assign:owner:' . $s2);
$send('مشتری اول', false);
$send($callbackFor('adminsale:assigpick:'));
$send('انتقال ثبت‌شدهٔ مالک', false);
$send($callbackFor('adminsale:assignok:'));
checkV108(ManualSalesAssignments::target($pdo, 'owner', $s2)['person_id'] === $person1
    && count(ManualSalesAssignments::history($pdo, $person1)) >= 2,
    'Owner transfer to an existing dossier preserves the audit trail');

// Dossier directory, profile and search work from the bot.
$send('adminsale:people:all:1');
$peopleText = $last()[1];
$personButton = $callbackFor('adminsale:person:' . $person1 . ':');
checkV108(str_contains($peopleText, 'پرونده‌های مشتریان') && $personButton !== null,
    'Dossier directory lists people from ManualSalesDossier');
$send($personButton);
checkV108(str_contains($last()[1], 'مشتری اول') && str_contains($last()[1], '100,000')
    && str_contains($last()[1], 'انتساب بدهکار') && str_contains($last()[1], 'انتساب مالک'),
    'Person profile shows live totals and assignment audit events');
$send('adminsale:lookup:people');
$send('مشتری دوم', false);
$searchText = $last()[1] . ' ' . implode(' ', array_column($buttons(), 'text'));
checkV108(str_contains($searchText, 'مشتری دوم') && !str_contains($searchText, 'مشتری اول'),
    'Dossier search filters by name');

// Subscription list supports the explicit debtors-only filter in the bot.
$send('adminsale:subs:recent:0');
$allSubs = implode(' ', array_column($buttons(), 'text'));
$filterButton = $callbackFor('adminsale:subfilter:debt:');
checkV108(str_contains($allSubs, 'sub-debt') && str_contains($allSubs, 'sub-settled') && $filterButton !== null,
    'Subscription list includes both settled and debtor accounts and offers the filter');
$send($filterButton);
$debtSubs = implode(' ', array_column($buttons(), 'text'));
checkV108(str_contains($last()[1], 'فیلتر: فقط بدهکارها') && str_contains($debtSubs, 'sub-debt')
    && !str_contains($debtSubs, 'sub-settled'), 'Debtors-only filter hides settled subscriptions');

// Access boundaries remain administrator-only in private chat.
$statusBefore = ManualSales::find($pdo, $o1);
$send('adminsale:rcv:' . $o1, true, 'support');
$send('adminsale:rcv:' . $o1, true, 'administrator', 'supergroup');
checkV108(ManualSales::find($pdo, $o1) == $statusBefore && $receipts($o1) === 2,
    'Support and group clicks cannot invoke receipt actions');
$send('adminsale:personnew');
$send('مزاحم', false, 'support');
$send('adminsale:personnew', true, 'administrator', 'supergroup');
checkV108((int) $pdo->query("SELECT COUNT(*) FROM admin_manual_person WHERE display_name='مزاحم'")->fetchColumn() === 0,
    'Support and group updates cannot create dossiers');

echo "V1.08 manual sale bot receipts, history, assignments, dossiers, debtor filter and access boundaries passed.\n";
