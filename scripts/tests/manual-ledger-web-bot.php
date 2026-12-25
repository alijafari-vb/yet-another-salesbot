<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualLedgerSchema;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualReceiptControl;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSaleService;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesMigration;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Admin\Telegram\Handlers\ManualSaleConversation;
use Faoxima\Services\Panels\PanelRenewal;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));

function checkBotLedger(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function sendmessage($owner, $message, $keyboard = null, ...$args): array
{
    $GLOBALS['ledgerReplies'][] = [$owner, $message, $keyboard];
    return ['ok' => true];
}

function telegram($method, $args): array
{
    $GLOBALS['ledgerTelegram'][] = [$method, $args];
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
    return ['ok' => true];
}

final class FixtureLedgerPanel
{
    use PanelRenewal;
    public int $calls = 0;
    public bool $uncertain = false;
    public array $unavailableReads = [];

    public function DataUser(string $panel, string $username): array
    {
        if (!empty($this->unavailableReads[$username])) {
            $this->unavailableReads[$username]--;
            return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
        }
        return $this->users[$username] ?? ['status' => 'Unsuccessful', 'msg' => 'User not found', 'http_code' => 404];
    }

    public array $users = [];

    public function createUser(string $panel, string $code, string $username, array $data, bool $rename): array
    {
        $this->calls++;
        $this->users[$username] = ['status' => 'active', 'username' => $username, 'data_limit' => $data['data_limit'],
            'expire' => $data['expire'], 'used_traffic' => 0, 'subscription_url' => 'https://fixture.invalid/sub/' . $username,
            'panel_user_id' => (string) (100 + $this->calls), 'note' => $data['from_id'] . ' |  | ' . $data['type']];
        if ($this->uncertain) {
            $this->unavailableReads[$username] = 1;
            throw new RuntimeException('fixture provider timeout after creating the account');
        }
        return ['status' => 'successful', 'username' => $username, 'subscription_url' => $this->users[$username]['subscription_url']];
    }

    public function Modifyuser(string $username, string $panel, array $update): array
    {
        $this->users[$username] = array_replace($this->users[$username], $update);
        return ['status' => true];
    }

    public function ResetUserDataUsage(string $username, string $panel): array
    {
        return ['status' => true];
    }

    public function isPasarGuardDialect(array $panel): bool
    {
        return false;
    }

    public function RemoveUser(string $panel, string $username): array
    {
        unset($this->users[$username]);
        return ['status' => 'successful'];
    }
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE TABLE user (id VARCHAR(32) PRIMARY KEY, Balance BIGINT, step VARCHAR(50), Processing_value TEXT,
    nav_state VARCHAR(64) DEFAULT 'home', step_stack TEXT, username VARCHAR(32) DEFAULT 'fixture',
    register BIGINT DEFAULT 1, codeInvitation VARCHAR(16) DEFAULT 'fixture', agent VARCHAR(5) DEFAULT 'f',
    User_Status VARCHAR(16) DEFAULT 'Active', verify INT DEFAULT 1, cardpayment VARCHAR(16) DEFAULT '1',
    affiliatescount VARCHAR(16) DEFAULT '0', last_message_time BIGINT DEFAULT 0, message_count INT DEFAULT 0)
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO user (id, Balance, step, Processing_value) VALUES ('10',0,'home','0'),('11',0,'home','0')");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10), keyboardmain TEXT, Channel_Report VARCHAR(32),
    inlinebtnmain VARCHAR(16), roll_Status VARCHAR(16), Bot_Status VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off','','-100123','oninline','rolleoff','botstatuson')");
$pdo->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(32), value VARCHAR(32))');
$pdo->exec('CREATE TABLE admin (id_admin VARCHAR(32), rule VARCHAR(20))');
$pdo->exec("INSERT INTO admin VALUES ('10','administrator'),('11','support')");
$pdo->exec('CREATE TABLE topicid (report VARCHAR(32), idreport INT)');
$pdo->exec("INSERT INTO topicid VALUES ('otherreport',0)");
$pdo->exec('CREATE TABLE textbot (id_text VARCHAR(32), text TEXT)');
$pdo->exec('CREATE TABLE channels (link VARCHAR(32))');
$pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(64), name_panel VARCHAR(300), type VARCHAR(32),
    limit_panel VARCHAR(20), position INT, status VARCHAR(16), shop_features TEXT, conecton VARCHAR(20),
    pricecustomvolume TEXT, pricecustomtime TEXT, custom_duration_pricing TEXT, mainvolume TEXT, maxvolume TEXT,
    maintime TEXT, maxtime TEXT, fx_pricing_config TEXT)");
$pdo->exec("INSERT INTO marzban_panel (id,code_panel,name_panel,type,limit_panel,position,status,shop_features)
    VALUES (1,'r1','Fixture Panel','rebecca','unlimited',1,'active','{\"custom_ip_limit\":2}')");
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(70),
    Service_location VARCHAR(70), time_sell VARCHAR(30), name_product VARCHAR(70), price_product VARCHAR(20),
    Volume VARCHAR(16), Service_time VARCHAR(16), Volume_unit VARCHAR(10) DEFAULT 'GB', Status VARCHAR(20),
    uuid VARCHAR(40), bottype VARCHAR(20), notifctions TEXT, ip_limit VARCHAR(20), user_info TEXT,
    discount_amount VARCHAR(20), discount_code VARCHAR(20)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
ManualSales::install($pdo);
ManualLedgerSchema::install($pdo);
$migrated = ManualSalesMigration::run($pdo, false);
checkBotLedger($migrated['ok'] && $migrated['committed'] && ManualLedger::active($pdo), 'Ledger starts clean for bot fixture');

$now = time();
$person = ManualPeople::create($pdo, 'علي تست', '10');
$subId = 'c000000000000001';
$orderId = 'd000000000000001';
$pdo->prepare('INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at,person_id)
    VALUES (?,?,?,?,?,?)')->execute([$subId, 'r1', 'Fixture Panel', 'sub-bot', $now, $person['id']]);
$pdo->prepare('INSERT INTO admin_manual_sale (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,
    state,created_at,delivery_at,subscription_id,order_kind,person_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$orderId, '10', 'r1', 'Fixture Panel', 'sub-bot', 10, 30, 100000, 0, 'delivered', $now, $now, $subId, 'sale', $person['id']]);
ManualLedger::charge($pdo, $orderId, $person['id'], 100000, '10', 'bot-charge-1');

$access = TelegramAccess::forSender('10', ['10', '11']);
$staffAccess = TelegramAccess::forSender('11', ['10', '11']);
$send = static function (string $input, bool $callback = true, string $role = 'administrator', string $chatType = 'private', ?string $chatId = null)
    use ($pdo, $access, $staffAccess): bool {
    $sender = $role === 'support' ? '11' : '10';
    $chat = ['id' => $chatId ?? ($chatType === 'private' ? $sender : '-100123'), 'type' => $chatType];
    $update = $callback
        ? ['callback_query' => ['data' => $input, 'message' => ['chat' => $chat], 'id' => 'ledger-cb']]
        : ['message' => ['chat' => $chat, 'text' => $input]];
    $statement = $pdo->prepare('SELECT * FROM user WHERE id=?');
    $statement->execute([$sender]);
    $user = $statement->fetch(PDO::FETCH_ASSOC);
    $GLOBALS['ledgerReplies'] = [];
    $GLOBALS['ledgerTelegram'] = [];
    $GLOBALS['callback_query_id'] = $callback ? 'ledger-cb' : '';
    $GLOBALS['message_id'] = 1;
    $GLOBALS['from_id'] = $sender;
    $GLOBALS['setting'] = ['inlinebtnmain' => 'oninline'];
    return ManualSaleConversation::handle($pdo, $role === 'support' ? $staffAccess : $access, $role, $update, $user);
};
$last = static fn (): array => end($GLOBALS['ledgerReplies']) ?: [];
$flat = static function (?array $reply = null): array {
    $reply ??= end($GLOBALS['ledgerReplies']) ?: [];
    $out = [];
    foreach (($reply[2]['inline_keyboard'] ?? []) as $row) {
        foreach ($row as $button) {
            $out[] = $button;
        }
    }
    return $out;
};
$callbackFor = static function (string $prefix, ?array $reply = null) use ($flat): ?string {
    foreach ($flat($reply) as $button) {
        if (str_starts_with((string) ($button['callback_data'] ?? ''), $prefix)) {
            return (string) $button['callback_data'];
        }
    }
    return null;
};
$draft = static function () use ($pdo): array {
    $value = json_decode((string) $pdo->query("SELECT Processing_value FROM user WHERE id='10'")->fetchColumn(), true);
    return is_array($value) ? $value : [];
};
$paymentCount = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE kind='payment'")->fetchColumn();
$balance = static fn (): int => ManualLedger::balance($pdo, $person['id']);

// Menu, people search and dossier.
$send('adminsale:menu');
$text = $last()[1] ?? '';
$buttons = array_column($flat(), 'callback_data');
checkBotLedger(str_contains($text, 'فروش دستی مدیریت') && in_array('adminsale:new', $buttons, true)
    && in_array('adminsale:renew', $buttons, true) && in_array('adminsale:people:all:1', $buttons, true)
    && in_array('adminsale:report', $buttons, true), 'Bot menu exposes sale, renewal, customers and report');
$send('adminsale:people:all:1');
checkBotLedger(str_contains(json_encode($last(), JSON_UNESCAPED_UNICODE), 'علي تست'), 'Customer list shows names');
$send('adminsale:lookup:people');
$send('علي', false);
checkBotLedger(str_contains(json_encode($last(), JSON_UNESCAPED_UNICODE), '100,000'), 'Persian customer search shows the person debt');
$pick = $callbackFor('adminsale:person:');
checkBotLedger($pick !== null && $pick === 'adminsale:person:' . $person['id'] . ':1', 'Customer search returns a selectable person');
$send($pick);
$buttons = array_column($flat(), 'callback_data');
checkBotLedger(str_contains($last()[1], 'بدهی') && str_contains($last()[1], '100,000')
    && in_array('adminsale:pay:' . $person['id'], $buttons, true)
    && in_array('adminsale:inc:' . $person['id'], $buttons, true)
    && in_array('adminsale:dec:' . $person['id'], $buttons, true), 'Dossier shows debt and payment/adjust actions');

// Payment flow with FIFO and repeated callback idempotency.
$send('adminsale:pay:' . $person['id']);
$send('40000', false);
checkBotLedger(($draft()['stage'] ?? '') === 'pay_order' && $callbackFor('adminsale:payorder:none:') !== null,
    'Payment offers FIFO and open orders');
$send($callbackFor('adminsale:payorder:none:'));
$send('bank ref', false);
$confirm = $callbackFor('adminsale:payok:');
checkBotLedger($confirm !== null && ($draft()['stage'] ?? '') === 'pay_confirm', 'Payment confirmation requires explicit button');
$send($confirm);
checkBotLedger($balance() === 60000 && $paymentCount() === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger_allocation WHERE order_id='$orderId'")->fetchColumn() === 1
    && str_contains($last()[1], 'پرداخت ثبت شد'), 'Bot payment posts once and allocates FIFO');
$send($confirm);
checkBotLedger($balance() === 60000 && $paymentCount() === 1 && str_contains($last()[1], 'قبلاً'),
    'Repeated payment callback has no second effect');

// Creditor decrease requires explicit warning confirmation.
$send('adminsale:dec:' . $person['id']);
$send('90000', false);
$send('تخفیف خاص', false);
checkBotLedger(($draft()['stage'] ?? '') === 'adj_confirm' && str_contains($last()[1], 'بستانکار')
    && $callbackFor('adminsale:adjokc:') !== null && $callbackFor('adminsale:adjok:') === null,
    'Decrease beyond debt shows creditor warning and only creditor confirmation');
$confirmAdjust = $callbackFor('adminsale:adjokc:');
$send($confirmAdjust);
checkBotLedger($balance() === -30000 && str_contains($last()[1], 'بستانکار')
    && str_contains($last()[1], 'اعتبار شخص') && str_contains($last()[1], '30,000')
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE kind='manual_decrease'")->fetchColumn() === 1,
    'Confirmed creditor decrease posts with creditor label and person credit warning');
$send($confirmAdjust);
checkBotLedger($balance() === -30000 && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE kind='manual_decrease'")->fetchColumn() === 1,
    'Repeated adjustment callback has no second effect');

// New person with similar-name warning, duplicate subscription hint and renewal flow, with cancel/stepback.
$send('adminsale:personnew:sale');
$send('علي تست', false);
checkBotLedger(($draft()['stage'] ?? '') === 'person_new_name' && str_contains($last()[1], 'مشابه')
    && $callbackFor('adminsale:pnewok:') !== null, 'New person with similar name warns and waits for explicit confirm');
$send($callbackFor('adminsale:pnewok:'));
checkBotLedger((int) $pdo->query("SELECT COUNT(*) FROM admin_manual_person WHERE normalized_name='علی تست'")->fetchColumn() === 2
    && ($draft()['stage'] ?? '') === 'sale_username', 'Confirmed similar name creates a separate person and continues sale');
$send('sub-bot', false);
checkBotLedger(str_contains($last()[1], 'قبلاً ثبت شده') && $callbackFor('adminsale:rsel:') !== null,
    'Duplicate subscription username offers renewal of the same subscription');
$send($callbackFor('adminsale:rsel:'));
checkBotLedger(($draft()['stage'] ?? '') === 'renew_volume', 'Renewal shortcut asks for volume');
$send('10', false);
$send('30', false);
$send('50000', false);
checkBotLedger(($draft()['stage'] ?? '') === 'renew_review' && $callbackFor('adminsale:rfinish:') !== null
    && str_contains($last()[1], 'بازبینی تمدید'), 'Renewal reaches review with summary before any charge');
$ordersBefore = (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn();
$send('adminsale:cancel');
checkBotLedger($draft() === [] && (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn() === $ordersBefore,
    'Cancel closes the flow without creating an order');

$send('adminsale:new');
$send('علي', false);
$pickNew = null;
foreach ($flat() as $button) {
    if (($button['callback_data'] ?? '') === 'adminsale:spick:' . $draft()['id'] . ':' . $person['id']) {
        $pickNew = $button['callback_data'];
        break;
    }
}
checkBotLedger($pickNew !== null, 'Sale customer search returns results for the creditor person');
$send($pickNew);
checkBotLedger(($draft()['stage'] ?? '') === 'sale_username', 'Single panel skips panel selection');
$send('new-bot-user', false);
$send('10', false);
$send('30', false);
$send('50000', false);
checkBotLedger(($draft()['stage'] ?? '') === 'sale_review' && $callbackFor('adminsale:sfinish:') !== null
    && str_contains($last()[1], 'اعتبار فعلی') && str_contains($last()[1], '30,000'),
    'Sale review shows the person credit before collecting payment again');
$send('adminsale:stepback:' . $draft()['id']);
checkBotLedger(($draft()['stage'] ?? '') === 'sale_price', 'Step back reopens the previous sale step');
$send('adminsale:cancel');
$send('adminsale:rfinish:any');
checkBotLedger(str_contains($last()[1], 'قبلاً ثبت شده'), 'Stale finish callback is inert after cancel');

// Renewal search path.
$send('adminsale:renew');
$send('sub-bot', false);
$pickRenew = $callbackFor('adminsale:rpick:');
checkBotLedger($pickRenew !== null && str_contains(json_encode($last(), JSON_UNESCAPED_UNICODE), 'sub-bot'), 'Renewal search finds the subscription by username');
$send('adminsale:cancel');

// Report in bot shows three separate numbers plus identity note.
$send('adminsale:report');
checkBotLedger(str_contains($last()[1], 'فروش تحویل‌شده') && str_contains($last()[1], 'وصول')
    && str_contains($last()[1], 'بدهی') && str_contains($last()[1], 'بستانکار'),
    'Bot report shows delivered sales, collections and creditor debt');

// Access control for support and groups.
$beforeState = $draft();
$send('adminsale:menu', true, 'support');
checkBotLedger($draft() === $beforeState && str_contains((string) ($GLOBALS['ledgerTelegram'][0][1]['text'] ?? ''), 'خصوصی'),
    'Support cannot use the manual ledger conversation');
$send('adminsale:menu', true, 'administrator', 'private', '99');
checkBotLedger($draft() === $beforeState && str_contains((string) ($GLOBALS['ledgerTelegram'][0][1]['text'] ?? ''), 'خصوصی'),
    'A private chat whose ID differs from the admin sender is rejected');
$send('adminsale:menu', true, 'administrator', 'supergroup');
checkBotLedger($draft() === $beforeState, 'Group updates cannot use the manual ledger conversation');

// Successful delivery integration: charge only on delivered, idempotent duplicate confirmation.
class_alias(FixtureLedgerPanel::class, 'ManagePanel');
$provider = new FixtureLedgerPanel();
$cmd = bin2hex(random_bytes(16));
$sold = ManualSaleService::sale($pdo, $provider, '10', ['person_id' => $person['id'], 'panel' => 'r1',
    'username' => 'ledger-sale', 'volume' => 10, 'days' => 30, 'price' => 55000, 'command_key' => $cmd]);
$soldAgain = ManualSaleService::sale($pdo, $provider, '10', ['person_id' => $person['id'], 'panel' => 'r1',
    'username' => 'ledger-sale', 'volume' => 10, 'days' => 30, 'price' => 55000, 'command_key' => $cmd]);
$soldItem = ManualSales::find($pdo, $sold['id']);
checkBotLedger($sold['state'] === 'delivered' && $soldAgain['id'] === $sold['id'] && $provider->calls === 1
    && ManualLedger::orderNet($pdo, $sold['id']) === 55000
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE order_id=" . $pdo->quote($sold['id']) . " AND kind='charge'")->fetchColumn() === 1
    && $soldItem['person_id'] === $person['id'],
    'Successful delivery posts exactly one charge and duplicate confirmation is idempotent');
$callsBeforePause = $provider->calls;
$ordersBeforePause = (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn();
ManualReceiptControl::setAccepting($pdo, false);
try {
    ManualSaleService::sale($pdo, $provider, '10', ['person_id' => $person['id'], 'panel' => 'r1',
        'username' => 'paused-provision', 'volume' => 1, 'days' => 5, 'price' => 12000, 'command_key' => bin2hex(random_bytes(16))]);
    throw new RuntimeException('paused provisioning was accepted');
} catch (InvalidArgumentException $pausedError) {
    checkBotLedger(str_contains($pausedError->getMessage(), 'متوقف') && $provider->calls === $callsBeforePause
        && (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn() === $ordersBeforePause,
        'Paused write control blocks provisioning before any provider call or order insert');
}
ManualReceiptControl::setAccepting($pdo, true);
$provider->uncertain = true;
$pending = ManualSaleService::sale($pdo, $provider, '10', ['person_id' => $person['id'], 'panel' => 'r1',
    'username' => 'ledger-review', 'volume' => 5, 'days' => 10, 'price' => 77000, 'command_key' => bin2hex(random_bytes(16))]);
checkBotLedger($pending['state'] === 'review' && ManualLedger::orderNet($pdo, $pending['id']) === 0
    && ManualLedger::balance($pdo, $person['id']) === -30000 + 55000,
    'Failed or unverified delivery never posts a charge');

// Duplicate subscription rejection includes a renewal hint.
try {
    ManualSaleService::sale($pdo, $provider, '10', ['person_id' => $person['id'], 'panel' => 'r1',
        'username' => 'ledger-sale', 'volume' => 1, 'days' => 1, 'price' => 1000, 'command_key' => bin2hex(random_bytes(16))]);
    throw new RuntimeException('duplicate subscription accepted');
} catch (InvalidArgumentException $expected) {
    checkBotLedger(str_contains($expected->getMessage(), 'تمدید'), 'Duplicate subscription error points to renewal');
}

echo "Manual ledger web/bot: Telegram menu, Persian search, dossier, FIFO payment idempotency, creditor confirmation, similar-name warning, renew/duplicate hint, cancel/stepback, access boundary, report, successful/failed delivery charge integration passed.\n";
