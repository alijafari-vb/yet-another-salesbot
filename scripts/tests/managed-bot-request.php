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

$ready = ['sellerId' => 21, 'registrationOwner' => 42, 'botToken' => '800001:' . bin2hex(random_bytes(32)),
    'webhookSecret' => bin2hex(random_bytes(32)), 'brand' => ['name' => 'Coast']];
if (Registry::active($db, 'coast', $ready)) throw new RuntimeException('Managed bot auto-activated');
$proof = substr(Registry::issue($db, 'coast', $ready, 'fixture'), strlen('/start bind_'));
if (!Registry::confirm($db, 'coast', $ready, 42, $proof) || !Registry::active($db, 'coast', $ready)) {
    throw new RuntimeException('Managed bot activation failed');
}
echo "Managed registration activated with matching owner and fresh challenge.\n";
