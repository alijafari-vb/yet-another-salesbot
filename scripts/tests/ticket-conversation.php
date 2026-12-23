<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\SellerMembership;
use Faoxima\Orders\Checkout\StorefrontIdentityLink;
use Faoxima\Support\StorefrontTickets;
use Faoxima\Telegram\Runtime\TicketConversation;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: null, getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
foreach ([...StorefrontTickets::schema(), ...SellerMembership::schema(), ...StorefrontIdentityLink::schema()] as $sql) {
    $db->exec($sql);
}
function expectTicket(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Ticket conversation assertion at ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
}

$channel = ['sellerId' => 21, 'botToken' => '101:' . bin2hex(random_bytes(32)), 'supportKey' => bin2hex(random_bytes(32)),
    'identityApp' => 'FixtureBot'];
$send = static function (string $input, int $seq, ?array $prompt = null, int $customer = 42, string $type = 'private')
    use ($db, $channel): array {
    $from = ['id' => $customer, 'is_bot' => false];
    $chat = ['id' => $customer, 'type' => $type];
    $update = ['update_id' => $seq] + (str_starts_with($input, 'ys:')
        ? ['callback_query' => ['from' => $from, 'message' => ['chat' => $chat], 'id' => (string) $seq, 'data' => $input]]
        : ['message' => compact('from', 'chat') + ['text' => $input, 'reply_to_message' => $prompt]]);
    $action = TicketConversation::action($update);
    return $action === null ? [] : TicketConversation::respond($db, 'alpha', $channel, $update, $action);
};
$customer = new StorefrontTickets($db, 21, '42');
$operator = new StorefrontTickets($db, 21, null);
$prompt = ['from' => ['id' => 101, 'is_bot' => true], 'chat' => ['id' => 42], 'text' => $send('/ticket', 1)[0]];
expectTicket($send('ordinary message', 2) === []);
$send('other bot', 3, ['from' => ['id' => 102, 'is_bot' => true]] + $prompt);
$send('group', 4, $prompt, 42, 'group');
$send('wrong chat', 5, $prompt, 43);
$send(str_repeat('ا', 4001), 6, $prompt);
expectTicket($customer->listing('')['items'] === []);
$send("موضوع\nتوضیحات", 7, $prompt);
$send("موضوع\nتوضیحات", 7, $prompt);
$list = $customer->listing('')['items'];
expectTicket(count($list) === 1 && $list[0]['subject'] === 'موضوع');
$id = $list[0]['id'];
expectTicket($operator->reply($id, bin2hex(random_bytes(16)), 'Operator answer', null) === 'recorded');
$view = "ys:t:view:$id";
expectTicket(str_contains($send($view, 8)[0], 'Operator answer'));
expectTicket(!str_contains($send($view, 9, null, 43)[0], 'Operator answer'));
$prompt['text'] = $send("ys:t:reply:$id", 10)[0];
$send('customer answer', 11, $prompt);
$send('customer answer', 11, $prompt);
$send("ys:t:ask:$id", 12);
expectTicket(!$customer->thread($id, '0')['closed']);
$send("ys:t:close:$id", 13, null, 43);
expectTicket(!$customer->thread($id, '0')['closed']);
$send("ys:t:close:$id", 14);
$send('too late', 15, $prompt);
$thread = $customer->thread($id, '0');
expectTicket($thread['closed'] && array_column($thread['messages'], 'body') === ["موضوع\nتوضیحات", 'Operator answer', 'customer answer']);
$web = new StorefrontTickets($db, 21, 'web:fixture');
$webId = bin2hex(random_bytes(16));
$web->create($webId, 'Linked account', 'Web message', null);
$db->exec("INSERT INTO checkout_identity_link VALUES (21,'alpha','101','web:fixture','42',1)");
expectTicket(str_contains($send("ys:t:view:$webId", 16)[0], 'Web message'));
$db->exec("DELETE FROM checkout_identity_link WHERE tenant_id=21 AND telegram_customer='42'");
expectTicket(!str_contains($send("ys:t:view:$webId", 17)[0], 'Web message'));
for ($i = 0; $i < 9; $i++) $customer->create(bin2hex(random_bytes(16)), "Case $i", 'Body', null);
$first = $customer->listing('', 8);
$next = $customer->listing($first['next'], 8);
expectTicket(count(array_unique(array_column([...$first['items'], ...$next['items']], 'id'))) === 10 && !$next['next']);
echo "Ticket replay, operator response, scope, closure, linked web account and pagination passed.\n";
