<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\SellerBotRegistry;

// Included after the A01.06 receipt/renewal fixture. Older recruitment entry points
// must be ignored by the seller bot and storefront API without persistent effects.
$subToken = $channels['seller']['botToken'];
$subWebhook = $channels['seller']['webhookSecret'];
$subOwner = 420001;
$subBuyer = 420002;
check(SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Sub-agency checks need the active seller bot');
$subScalar = static function (string $sql, array $params = []) use ($pdo) {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
};
$subCalls = static function () use ($lab): array {
    $file = "$lab/telegram/calls.jsonl";
    return is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
};
$subEffects = static function () use ($pdo, $subScalar): array {
    return [
        'requests' => (int) $subScalar('SELECT COUNT(*) FROM Requestagent'),
        'finance' => (int) $subScalar('SELECT COUNT(*) FROM agent_request_finance'),
        'notices' => (int) $subScalar('SELECT COUNT(*) FROM agent_request_notice'),
        'wallet' => (int) $subScalar("SELECT COUNT(*) FROM wallet_ledger WHERE ref_table='Requestagent'"),
        'updates' => (int) $subScalar("SELECT COUNT(*) FROM seller_bot_updates WHERE bot_id='124'"),
        'buyer_agent' => $subScalar("SELECT agent FROM user WHERE id='420002'"),
        'buyer_balance' => $subScalar("SELECT Balance FROM user WHERE id='420002'"),
        'owner_balance' => $subScalar("SELECT Balance FROM user WHERE id='420001'"),
    ];
};
$subExchange = static function (int $customer, string $text, ?string $callback = null): array {
    $from = ['id' => $customer, 'is_bot' => false, 'first_name' => 'Fixture', 'language_code' => 'fa'];
    $message = ['message_id' => 70000 + $customer % 1000, 'date' => time(),
        'chat' => ['id' => $customer, 'type' => 'private']];
    return $callback === null
        ? ['update_id' => 0, 'message' => $message + ['from' => $from, 'text' => $text]]
        : ['update_id' => 0, 'callback_query' => ['id' => '70001', 'from' => $from,
            'message' => $message + ['text' => 'Fixture message'], 'chat_instance' => 'fixture', 'data' => $callback]];
};
$subSeq = 62000;
$subAssertSilent = static function (array $update, string $label, bool $direct = false)
    use (&$subSeq, $subCalls, $subEffects, $edgeUpdate, $request, $subWebhook): void {
    $update['update_id'] = ++$subSeq;
    $beforeCalls = count($subCalls());
    $before = $subEffects();
    if ($direct) {
        $request('/api/seller-bot.php?channel=seller', 200, $update,
            ['X-Telegram-Bot-Api-Secret-Token: ' . $subWebhook]);
    } else {
        $edgeUpdate($update, 200, 'seller', 'cards-peer');
    }
    check($subEffects() === $before && count($subCalls()) === $beforeCalls,
        'Legacy sub-agency path was not silent: ' . $label);
};

$subBaseline = $subEffects();
// Message paths: plain legacy triggers, labels and slash commands.
foreach (['requestagent', 'agentpanel', '/requestagent', '/agentpanel', 'درخواست نمایندگی', '📝 درخواست نمایندگی'] as $text) {
    $subAssertSilent($subExchange($subBuyer, $text), 'message ' . $text);
}
// Link paths: Telegram turns a t.me/<bot>?start=<payload> link into /start <payload>.
foreach (['/start requestagent', '/start agentpanel', '/start reseller', '/start agent',
    '/start seller-apply', '/start seller_apply', '/start request-agent', '/start request_agent',
    '/start agent-panel', '/start agent_panel', '/start agent_services', '/start RequestAgent'] as $link) {
    $subAssertSilent($subExchange($subBuyer, $link), 'link ' . $link);
}
// Callback paths: old main-bot recruitment buttons and administrator decisions.
foreach (['requestagent', 'agentpanel', 'admin', 'acceptrule', 'affiliatesbtn',
    'addagentrequest_420002:0123456789abcdef0123', 'rejectrequesta_420002:0123456789abcdef0123'] as $callback) {
    $subAssertSilent($subExchange($subBuyer, '', $callback), 'callback ' . $callback);
}
// Direct webhook route must enforce the same rules as the signed gateway ingress.
$subAssertSilent($subExchange($subBuyer, '/start requestagent'), 'direct link', true);
$subAssertSilent($subExchange($subBuyer, '', 'requestagent'), 'direct callback', true);

// API paths: seller credentials cannot open the main Mini App session, the seller Mini App
// checkout API has no session action, and the seller storefront session has no recruitment policy.
$request('/api/verify.php', 403, null, [$proof($subBuyer, $subToken)]);
$request('/api/checkout-draft.php?channel=seller&session=seller-apply', 400,
    ['terms' => str_repeat('a', 64), 'fee' => '0', 'description' => 'fixture'], [$proof($subBuyer, $subToken)]);
$request('/api/storefront.php?channel=seller&session=seller-apply', 401,
    ['terms' => str_repeat('a', 64), 'fee' => '0', 'description' => 'fixture'],
    ['Origin: https://store-fixture.invalid']);
$request('/api/checkout-draft.php?channel=seller', 400,
    ['actions' => 'agent_apply', 'terms' => str_repeat('a', 64), 'fee' => '0', 'description' => 'fixture'],
    [$proof($subBuyer, $subToken)]);
check($subEffects() === $subBaseline, 'Rejected API paths changed agent or financial state');

// Positive controls: a legitimate customer action and a real start-link challenge still work.
$catalog = $shopReply('/shop');
check(str_contains($catalog['text'], 'پلن خود را انتخاب کنید')
    && str_starts_with($button(['reply_markup' => json_encode($catalog['reply_markup'], JSON_THROW_ON_ERROR)], 'q'), 'ys:q:'),
    'Positive seller bot menu stopped working');
$challenge = '/start seller_' . str_repeat('a', 48);
$beforeCalls = count($subCalls());
$edgeUpdate(['update_id' => ++$subSeq] + $subExchange($subBuyer, $challenge), 200, 'seller', 'cards-peer');
$afterCalls = array_slice($subCalls(), $beforeCalls);
$challengeCall = count($afterCalls) === 1 ? json_decode($afterCalls[0], true, 16, JSON_THROW_ON_ERROR) : null;
check(is_array($challengeCall) && $challengeCall[0] === 'seller:sendmessage'
    && (int) $challengeCall[1]['chat_id'] === $subBuyer
    && is_string($challengeCall[1]['text'] ?? null) && trim($challengeCall[1]['text']) !== '',
    'Legitimate seller start link was blocked by recruitment filtering');
check((int) $subScalar('SELECT COUNT(*) FROM Requestagent') === $subBaseline['requests'],
    'Positive controls created a sub-agency request');
echo "Legacy message, link, callback and API sub-agency paths were rejected without persistent effects.\n";
