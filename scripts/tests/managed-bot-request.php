<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\ManagedBotRequest;
use Faoxima\Telegram\Runtime\SellerBotRegistry as Registry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: null, getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Registry::schema()));
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Registry::credentialSchema()));
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', ManagedBotRequest::schema()));

function sendmessage($owner, $reply, $markup, $format): void
{
    $GLOBALS['keyboard'] = json_decode($markup, true, 16, JSON_THROW_ON_ERROR);
    $GLOBALS['sent'][] = [$owner, $reply];
}

function telegram($method, $args): void
{
    if ($method !== 'answerCallbackQuery') throw new RuntimeException('Unexpected Telegram method');
}

$shop = ['sellerId' => 21, 'webOnly' => true, 'managedOwner' => 42,
    'offers' => ['standard' => ['target' => 'standard', 'label' => 'test', 'finalPrice' => 91000]]];
$config = static fn ($channel) => putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode(['coast' => $channel]));
$config($shop);
$send = static function (string $input, int $owner = 42, string $type = 'private', ?int $seq = null) use ($db): array {
    static $counter = 100;
    $chat = ['id' => $owner, 'type' => $type];
    $from = ['id' => $owner, 'is_bot' => false];
    $id = $seq ?? ++$counter;
    $event = str_starts_with($input, 'ys:')
        ? ['callback_query' => ['id' => (string) $id, 'from' => $from, 'message' => ['chat' => $chat], 'data' => $input]]
        : ['message' => compact('chat', 'from') + ($input === 'created'
            ? ['managed_bot_created' => ['bot' => ['id' => 800001, 'is_bot' => true]]] : ['text' => $input])];
    $GLOBALS['keyboard'] = [];
    $GLOBALS['sent'] = [];
    if (!ManagedBotRequest::handle($db, ['update_id' => $id] + $event)) throw new RuntimeException('Unhandled');
    return $GLOBALS['keyboard'];
};
$check = static function (int $requests, int $confirmed) use ($db): void {
    $q = $db->query('SELECT (SELECT COUNT(*) FROM seller_bot_request), (SELECT COUNT(*) FROM seller_bot_registry)');
    if (array_map('intval', $q->fetch(PDO::FETCH_NUM)) !== [$requests, $confirmed]) {
        throw new RuntimeException("Expected $requests requests and $confirmed registrations");
    }
};
$start = '/createbot coast';
$send($start, 43);
$send($start, 42, 'group');
$send('created');
$check(0, 0);
$button = $send($start)['keyboard'][0][0]['request_managed_bot']['request_id'] ?? null;
if (!is_int($button) || $button <= 0 || $button > 2147483647) throw new RuntimeException('Request ID');
$send('/cancelbot', 42, 'private', 1);
$check(1, 0);
$send('/cancelbot');
$send('created');
$check(0, 0);
$send($start);
$buttons = $send('created')['inline_keyboard'][0];
$send($buttons[1]['callback_data']);
$check(0, 0);
$send($start);
$expired = $send('created')['inline_keyboard'][0][0]['callback_data'];
$db->exec('UPDATE seller_bot_request SET expires_at=UTC_TIMESTAMP()');
$send($expired);
$check(1, 0);
$send($start);
$send('created', 42, 'private', 1);
$accept = $send('created')['inline_keyboard'][0][0]['callback_data'];
$send($buttons[0]['callback_data']);
$send($accept, 43);
$config(['managedOwner' => 43] + $shop);
$send($accept);
$check(1, 0);
$config($shop);
$send($accept);
$send($accept);
$send($start);
$check(0, 1);
$row = $db->query('SELECT bot_id, tenant_id, channel, owner_id FROM seller_bot_registry WHERE confirmed_at IS NOT NULL')->fetch(PDO::FETCH_NUM);
if (array_map('strval', $row) !== ['800001', '21', 'coast', '42']) throw new RuntimeException('Incorrect registration');
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode(['inland' => ['sellerId' => 22] + $shop]));
$send('/createbot inland');
$duplicate = $send('created')['inline_keyboard'][0][0]['callback_data'];
$send($duplicate);
$check(1, 1);
$send('/cancelbot');
$check(0, 1);
echo "Managed bot owner, private scope, order, cancellation, expiry, replay and confirmation passed.\n";

$managedUpdate = static function (array $event, int $seq) use ($db): array {
    $GLOBALS['keyboard'] = [];
    $GLOBALS['sent'] = [];
    if (!ManagedBotRequest::handle($db, ['update_id' => $seq] + $event)) throw new RuntimeException('Unhandled managed update');
    return [$GLOBALS['sent'], $GLOBALS['keyboard']];
};
$managedEvent = static fn (int $owner, int $botId): array => ['managed_bot' => [
    'user' => ['id' => $owner, 'is_bot' => false, 'first_name' => 'Owner'],
    'bot' => ['id' => $botId, 'is_bot' => true, 'username' => 'LinkFixtureBot'],
]];
$createdEvent = static fn (int $owner, int $botId): array => ['message' => [
    'from' => ['id' => $owner, 'is_bot' => false], 'chat' => ['id' => $owner, 'type' => 'private'],
    'managed_bot_created' => ['bot' => ['id' => $botId, 'is_bot' => true]],
]];
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode(['link' => ['sellerId' => 24] + $shop]));
$send('/createbot link');
[$sent, $keyboard] = $managedUpdate($managedEvent(42, 800002), 801);
$linkButtons = $keyboard['inline_keyboard'][0] ?? [];
if (count($sent) !== 1 || count($linkButtons) !== 2 || $linkButtons[0]['text'] !== 'تأیید ثبت'
    || !str_starts_with($linkButtons[0]['callback_data'], 'ys:bind:')) {
    throw new RuntimeException('managed_bot did not stage a pending confirmation');
}
if ((int) $db->query('SELECT bot_id FROM seller_bot_request WHERE owner_id=42')->fetchColumn() !== 800002
    || (int) $db->query('SELECT COUNT(*) FROM seller_bot_registry')->fetchColumn() !== 1) {
    throw new RuntimeException('managed_bot staged an unexpected reservation');
}
[$sent] = $managedUpdate($createdEvent(42, 800002), 802);
[$again] = $managedUpdate($managedEvent(42, 800002), 803);
if ($sent !== [] || $again !== []) throw new RuntimeException('Paired creation event was not silent');
[$sent] = $managedUpdate($managedEvent(42, 800003), 804);
if (count($sent) !== 1 || $sent[0][0] !== 42 || !str_contains($sent[0][1], 'درخواست فعال نیست')
    || (int) $db->query('SELECT bot_id FROM seller_bot_request WHERE owner_id=42')->fetchColumn() !== 800002) {
    throw new RuntimeException('Conflicting managed bot replaced the pending reservation');
}
[$sent] = $managedUpdate($managedEvent(43, 800004), 805);
if (count($sent) !== 1 || $sent[0][0] !== 43
    || (int) $db->query('SELECT COUNT(*) FROM seller_bot_request WHERE owner_id=42')->fetchColumn() !== 1) {
    throw new RuntimeException('Foreign managed bot update changed the reservation');
}
[$sent] = $managedUpdate(['callback_query' => ['id' => '900', 'from' => ['id' => 42, 'is_bot' => false],
    'message' => ['chat' => ['id' => 42, 'type' => 'private']], 'data' => $linkButtons[0]['callback_data']]], 806);
$row = $db->query('SELECT bot_id, tenant_id, channel, owner_id FROM seller_bot_registry WHERE bot_id=800002')->fetch(PDO::FETCH_NUM);
if (count($sent) !== 1 || !str_contains($sent[0][1], 'ثبت شد') || $row === false
    || array_map('strval', $row) !== ['800002', '24', 'link', '42']) {
    throw new RuntimeException('Owner confirmation for the linked bot failed');
}
// A token or owner change for a registered bot stays silent while a new reservation is active.
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode(['third' => ['sellerId' => 25] + $shop]));
$send('/createbot third');
[$sent] = $managedUpdate($managedEvent(42, 800002), 807);
$pendingBot = $db->query('SELECT bot_id FROM seller_bot_request WHERE owner_id=42')->fetchColumn();
if ($sent !== [] || (int) $db->query('SELECT COUNT(*) FROM seller_bot_registry')->fetchColumn() !== 2
    || $pendingBot !== null) {
    throw new RuntimeException('Token or owner change for a registered bot was not ignored');
}
$send('/cancelbot');
// While a new bot waits for the owner confirmation, events of a registered bot stay silent.
$send('/createbot third');
[$sent, $keyboard] = $managedUpdate($managedEvent(42, 800007), 830);
$pendingButtons = $keyboard['inline_keyboard'][0] ?? [];
if (count($sent) !== 1 || count($pendingButtons) !== 2
    || (int) $db->query('SELECT bot_id FROM seller_bot_request WHERE owner_id=42')->fetchColumn() !== 800007) {
    throw new RuntimeException('New managed bot was not staged for confirmation');
}
[$sent] = $managedUpdate($managedEvent(42, 800002), 831);
if ($sent !== []
    || (int) $db->query('SELECT bot_id FROM seller_bot_request WHERE owner_id=42')->fetchColumn() !== 800007
    || (int) $db->query('SELECT COUNT(*) FROM seller_bot_registry')->fetchColumn() !== 2) {
    throw new RuntimeException('Registered bot event disturbed the pending confirmation');
}
[$sent] = $managedUpdate($managedEvent(42, 800008), 834);
if (count($sent) !== 1 || !str_contains($sent[0][1], 'درخواست فعال نیست')
    || (int) $db->query('SELECT bot_id FROM seller_bot_request WHERE owner_id=42')->fetchColumn() !== 800007) {
    throw new RuntimeException('Conflicting pending confirmation accepted another bot');
}
[$sent] = $managedUpdate(['callback_query' => ['id' => '901', 'from' => ['id' => 42, 'is_bot' => false],
    'message' => ['chat' => ['id' => 42, 'type' => 'private']], 'data' => $pendingButtons[0]['callback_data']]], 835);
$row = $db->query('SELECT bot_id, tenant_id, channel, owner_id FROM seller_bot_registry WHERE bot_id=800007')->fetch(PDO::FETCH_NUM);
if (count($sent) !== 1 || !str_contains($sent[0][1], 'ثبت شد') || $row === false
    || array_map('strval', $row) !== ['800007', '25', 'third', '42']) {
    throw new RuntimeException('Owner confirmation for the new bot failed after registered bot events');
}
$seq = 810;
foreach ([
    ['managed_bot' => ['user' => ['id' => 42, 'is_bot' => true], 'bot' => ['id' => 800005, 'is_bot' => true]]],
    ['managed_bot' => ['user' => ['id' => 42, 'is_bot' => false], 'bot' => ['id' => 800005, 'is_bot' => false]]],
    ['managed_bot' => ['user' => ['id' => 42, 'is_bot' => false], 'bot' => ['id' => '800005', 'is_bot' => true]]],
    ['managed_bot' => ['user' => ['id' => 42, 'is_bot' => false]]],
    ['managed_bot' => 'fixture'],
    ['managed_bot' => ['user' => ['id' => 42, 'is_bot' => false], 'bot' => ['id' => 800005, 'is_bot' => true]],
        'message' => $createdEvent(42, 800005)['message']],
] as $invalid) {
    [$sent] = $managedUpdate($invalid, ++$seq);
    if ($sent !== []) throw new RuntimeException('Malformed managed_bot update produced a reply');
}
if (\Faoxima\Telegram\Gateway\TelegramUpdate::privateSender(['update_id' => $seq + 1] + $managedEvent(42, 800006), false) !== null
    || \Faoxima\Telegram\Gateway\TelegramUpdate::privateSender(['update_id' => $seq + 2] + $managedEvent(42, 800006), true) !== 42) {
    throw new RuntimeException('Managed bot update sender scope');
}
$check(0, 3);
echo "Managed bot link update passed: staged confirmation, paired silent event, owner binding, registered bot events silent during pending confirmation, rotation ignored and malformed scope dropped.\n";

$ready = ['sellerId' => 21, 'registrationOwner' => 42, 'botToken' => '800001:' . bin2hex(random_bytes(32)),
    'webhookSecret' => bin2hex(random_bytes(32)), 'brand' => ['name' => 'Coast']];
if (Registry::active($db, 'coast', $ready)) throw new RuntimeException('Managed bot auto-activated');
$proof = substr(Registry::issue($db, 'coast', $ready, 'fixture'), strlen('/start bind_'));
if (!Registry::confirm($db, 'coast', $ready, 42, $proof) || !Registry::active($db, 'coast', $ready)) {
    throw new RuntimeException('Managed bot activation failed');
}
echo "Managed registration activated with matching owner and fresh challenge.\n";
