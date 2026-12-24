<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\ManagedBotProvisioning;
use Faoxima\Telegram\Runtime\ManagedBotRequest;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkConnection(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

function sendmessage($owner, $reply, $markup, $format): void
{
    $GLOBALS['connectionReply'] = $reply;
    $GLOBALS['connectionOwner'] = $owner;
    $GLOBALS['connectionKeyboard'] = json_decode($markup, true, 16, JSON_THROW_ON_ERROR);
}

function telegram($method, $args): void
{
    if ($method !== 'answerCallbackQuery') {
        throw new RuntimeException('Unexpected Telegram method');
    }
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an isolated fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: null, getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false]);
foreach (['seller_bot_support', 'seller_bot_profile', 'seller_bot_credential', 'seller_bot_registry',
    'seller_bot_request', 'user'] as $table) {
    $db->exec("DROP TABLE IF EXISTS `$table`");
}
$db->exec('CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, agent VARCHAR(5), User_Status VARCHAR(20), expire VARCHAR(40))
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$db->exec(SellerBotRegistry::schema());
$db->exec(SellerBotRegistry::credentialSchema());
$db->exec(ManagedBotRequest::schema());
$db->exec(AgentShop::schema());
$db->exec(AgentShop::supportSchema());
$db->exec("INSERT INTO user VALUES ('420001','n2','Active',NULL),('420002','n2','Active',NULL)");

$owner = 420001;
$offer = ['offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 91000]]];
$channels = [
    'primary' => ['sellerId' => 21, 'botToken' => '101:fixture_primary_secret',
        'webhookSecret' => str_repeat('a', 64)] + $offer,
    'seller' => ['sellerId' => 22, 'webOnly' => true, 'managedOwner' => $owner] + $offer,
];
$config = json_encode($channels, JSON_THROW_ON_ERROR);
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["420001"],"seller":["420001"]}');
putenv('FAOXIMA_STAGING_PRIMARY_MINIAPP_TESTERS=["420001"]');
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $config);

$seq = 6100;
$update = static function (int $actor, string $input, string $type = 'private') use (&$seq): array {
    $id = ++$seq;
    $chat = ['id' => $actor, 'type' => $type];
    $from = ['id' => $actor, 'is_bot' => false];
    if (str_starts_with($input, 'ys:')) {
        return ['update_id' => $id, 'callback_query' => ['id' => (string) $id, 'from' => $from,
            'message' => ['chat' => $chat], 'data' => $input]];
    }
    if ($input === 'managed-created') {
        return ['update_id' => $id, 'message' => compact('chat', 'from')
            + ['managed_bot_created' => ['bot' => ['id' => 124, 'is_bot' => true]]]];
    }
    return ['update_id' => $id, 'message' => compact('chat', 'from') + ['text' => $input]];
};

// A fresh owner request in the simulated manager bot creates one confirmed reservation only.
$results = [];
foreach ([
    $update(420002, '/createbot seller'),
    $update($owner, '/createbot seller', 'group'),
    $update($owner, '/createbot seller'),
] as $event) {
    $results[] = ManagedBotRequest::handle($db, $event);
}
checkConnection($results === [true, true, true] && str_contains($GLOBALS['connectionReply'], 'ساخت ربات'),
    'Owner request did not show the managed bot keyboard');
$keyboard = $GLOBALS['connectionKeyboard'];
checkConnection(isset($keyboard['keyboard'][0][0]['request_managed_bot']['request_id']), 'Missing managed creation action');
$results[] = ManagedBotRequest::handle($db, $update($owner, 'managed-created'));
$confirmation = $GLOBALS['connectionKeyboard']['inline_keyboard'][0][0]['callback_data'] ?? '';
checkConnection(preg_match('/\Ays:bind:[a-f0-9]{32}\z/', $confirmation) === 1, 'Missing owner confirmation proof');
$results[] = ManagedBotRequest::handle($db, $update(420002, $confirmation));
$results[] = ManagedBotRequest::handle($db, $update($owner, $confirmation));
$results[] = ManagedBotRequest::handle($db, $update($owner, $confirmation));
checkConnection($results === array_fill(0, 7, true), 'Managed request events must be handled');
$registration = $db->query('SELECT bot_id,tenant_id,channel,owner_id,requested_by,confirmed_at FROM seller_bot_registry')
    ->fetch(PDO::FETCH_ASSOC);
checkConnection($registration && (int) $registration['bot_id'] === 124 && (int) $registration['tenant_id'] === 22
    && $registration['channel'] === 'seller' && (int) $registration['owner_id'] === $owner
    && $registration['requested_by'] === 'managed-bot' && $registration['confirmed_at'] !== null
    && (int) $db->query('SELECT COUNT(*) FROM seller_bot_request')->fetchColumn() === 0,
    'Fresh owner registration did not leave exactly one confirmed reservation');
checkConnection(ManagedBotRequest::handle($db, $update($owner, '/createbot seller'))
    && str_contains($GLOBALS['connectionReply'], 'ربات')
    && (int) $db->query('SELECT COUNT(*) FROM seller_bot_request')->fetchColumn() === 0
    && (int) $db->query('SELECT COUNT(*) FROM seller_bot_registry')->fetchColumn() === 1,
    'Duplicate managed registration was not refused');

$freshState = static fn (): array => ['webhook' => ['url' => '', 'pending_update_count' => 0], 'secret' => null,
    'allowed' => null, 'defaultMenu' => ['type' => 'default'], 'menus' => []];
$state = $freshState();
$calls = [];
$behavior = [];
$telegram = static function (string $token, string $method, array $fields) use (&$state, &$calls, &$behavior): mixed {
    $calls[] = [$token === '101:fixture_primary_secret' ? 'manager' : 'child', $method, $fields];
    if (isset($behavior[$method])) {
        $result = $behavior[$method]($fields, $state);
        if ($result instanceof Throwable) {
            throw $result;
        }
        return $result;
    }
    if ($token === '101:fixture_primary_secret') {
        return match ($method) {
            'getMe' => ['id' => 101, 'is_bot' => true, 'can_manage_bots' => true],
            'getManagedBotToken' => ($fields['user_id'] ?? null) === 124 ? '124:fixture_child_secret' : null,
            default => null,
        };
    }
    if ($token !== '124:fixture_child_secret') {
        return null;
    }
    switch ($method) {
        case 'getMe':
            return ['id' => 124, 'is_bot' => true, 'username' => 'FixtureAgentBot'];
        case 'getWebhookInfo':
            return $state['webhook'];
        case 'setWebhook':
            if (($fields['url'] ?? null) === '') {
                $state['webhook'] = ['url' => '', 'pending_update_count' => 0];
                $state['secret'] = null;
                $state['allowed'] = null;
                return true;
            }
            $state['webhook'] = ['url' => $fields['url'], 'pending_update_count' => 0];
            $state['secret'] = $fields['secret_token'] ?? null;
            $state['allowed'] = $fields['allowed_updates'] ?? null;
            return true;
        case 'setChatMenuButton':
            if (!array_key_exists('chat_id', $fields) || !is_int($fields['chat_id']) || $fields['chat_id'] !== 420001
                || array_diff(array_keys($fields), ['chat_id', 'menu_button'])) {
                return false;
            }
            $menu = $fields['menu_button'] ?? null;
            if (!is_array($menu)) {
                return false;
            }
            $state['menus'][(string) $fields['chat_id']] = $menu;
            return true;
        case 'getChatMenuButton':
            $chatId = $fields['chat_id'] ?? null;
            if (!is_int($chatId)) {
                return $state['defaultMenu'];
            }
            return $state['menus'][(string) $chatId] ?? $state['defaultMenu'];
    }
    return null;
};
$origin = 'https://store.fixture.test';
$miniApp = $origin . '/app/seller.php';
$edgeOrigin = 'https://edge.fixture.test';
$rejected = static function (callable $attempt): DomainException {
    try {
        $attempt();
    } catch (DomainException $error) {
        return $error;
    }
    throw new RuntimeException('Unexpectedly configured an invalid managed bot connection');
};
$prepareOnly = ['getMe', 'getManagedBotToken', 'getMe', 'getWebhookInfo'];

foreach (['', 'http://edge.fixture.test', 'https://user:pass@edge.fixture.test',
    'https://edge.fixture.test/path', 'https://edge.fixture.test?x=1', 'https://edge.fixture.test#part'] as $invalidEdge) {
    $calls = [];
    $rejected(static fn () => ManagedBotProvisioning::connect($db, $config, $origin, $miniApp, $invalidEdge, $telegram));
    checkConnection($calls === [], 'An invalid staging Worker origin reached Telegram');
}

// Every partial Telegram change is compensated and no credential is stored by preparation.
for ($case = 0; $case < 6; $case++) {
    $state = $freshState();
    $calls = [];
    $reads = 0;
    $menuReset = false;
    $behavior = match ($case) {
        0 => ['setWebhook' => static fn () => false],
        1 => ['setWebhook' => static fn () => new RuntimeException('network')],
        2 => ['getWebhookInfo' => static function () use (&$reads) {
            return ++$reads === 3 ? ['url' => 'https://other.fixture.test/webhook']
                : ['url' => '', 'pending_update_count' => 0];
        }],
        3 => ['setChatMenuButton' => static fn () => false],
        4 => ['setChatMenuButton' => static fn () => new RuntimeException('network')],
        5 => ['getChatMenuButton' => static fn () => ['type' => 'web_app', 'text' => 'باز کردن فروشگاه',
            'web_app' => ['url' => 'https://other.fixture.test/app/seller.php']]],
    };
    $error = $rejected(static fn () => ManagedBotProvisioning::connect(
        $db, $config, $origin, $miniApp, $edgeOrigin, $telegram
    ));
    $behavior = [];
    $menuReset = in_array(['child', 'setChatMenuButton', ['chat_id' => $owner,
        'menu_button' => ['type' => 'default']]], $calls, true);
    checkConnection($calls[0][1] === 'getMe' && $state['webhook']['url'] === ''
        && $state['defaultMenu'] === ['type' => 'default']
        && ($state['menus'][(string) $owner] ?? ['type' => 'default']) === ['type' => 'default']
        && array_diff(array_keys($state['menus']), [(string) $owner]) === [],
        "Uncompensated Telegram state after case $case");
    checkConnection($calls[count($calls) - 1] === ['child', 'setWebhook', ['url' => '']]
        && $menuReset === in_array($case, [3, 4, 5], true),
        "Wrong compensation calls after case $case");
    checkConnection((int) $db->query('SELECT COUNT(*) FROM seller_bot_credential')->fetchColumn() === 0,
        "Preparation stored a credential after case $case");
}

// A webhook registered between preparation and the write is caught by the immediate re-read,
// is neither replaced nor cleared, and the global default menu is never touched.
$state = $freshState();
$calls = [];
$reads = 0;
$behavior = ['getWebhookInfo' => static function () use (&$reads, &$state) {
    if (++$reads === 2) {
        $state['webhook'] = ['url' => 'https://raced.fixture.test/webhook', 'pending_update_count' => 1];
    }
    return $state['webhook'];
}];
$error = $rejected(static fn () => ManagedBotProvisioning::connect(
    $db, $config, $origin, $miniApp, $edgeOrigin, $telegram
));
$behavior = [];
checkConnection($error->getMessage() === 'Choose a fresh managed bot with no existing webhook.'
    && array_column($calls, 0) === ['manager', 'manager', 'child', 'child', 'child']
    && array_column($calls, 1) === ['getMe', 'getManagedBotToken', 'getMe', 'getWebhookInfo', 'getWebhookInfo']
    && $state['webhook'] === ['url' => 'https://raced.fixture.test/webhook', 'pending_update_count' => 1]
    && $state['secret'] === null && $state['allowed'] === null && $state['menus'] === []
    && $state['defaultMenu'] === ['type' => 'default'],
    'A webhook registered after preparation was not detected immediately before the write');
checkConnection((int) $db->query('SELECT COUNT(*) FROM seller_bot_credential')->fetchColumn() === 0,
    'A raced webhook stored a credential');

// A failed artifact commit also rolls the bot back to its original webhook and menu state.
$committed = null;
$state = $freshState();
$calls = [];
$behavior = [];
$error = $rejected(static function () use ($db, $config, $origin, $miniApp, $edgeOrigin, $telegram, &$committed): void {
    ManagedBotProvisioning::connect($db, $config, $origin, $miniApp, $edgeOrigin, $telegram,
        static function (array $bundle) use (&$committed): void {
            $committed = $bundle;
            throw new RuntimeException('artifact_failed');
        });
});
checkConnection($error->getMessage() === 'Could not configure the managed bot connection.'
    && is_array($committed) && $state['webhook']['url'] === ''
    && $state['defaultMenu'] === ['type' => 'default']
    && $state['menus'] === [(string) $owner => ['type' => 'default']]
    && in_array(['child', 'setChatMenuButton', ['chat_id' => $owner, 'menu_button' => ['type' => 'default']]],
        $calls, true),
    'A failed artifact commit left Telegram configured');

// Positive path: one fresh owner bot gets its own webhook and Mini App menu, verified by readback.
$committed = null;
$calls = [];
$bundle = ManagedBotProvisioning::connect($db, $config, $origin, $miniApp, $edgeOrigin, $telegram,
    static function (array $written) use (&$committed): void {
        $committed = $written;
    });
$core = $bundle['coreChannel']['seller'];
$worker = $bundle['workerChannel']['seller'];
$storeUrl = $origin . '/app/seller.php?channel=seller';
$webhookUrl = 'https://edge.fixture.test/webhook?channel=seller';
checkConnection($committed === $bundle, 'Commit did not receive the verified bundle');
checkConnection(array_column($calls, 0) === ['manager', 'manager', 'child', 'child', 'child', 'child', 'child',
    'child', 'child']
    && array_column($calls, 1) === ['getMe', 'getManagedBotToken', 'getMe', 'getWebhookInfo', 'getWebhookInfo',
        'setWebhook', 'getWebhookInfo', 'setChatMenuButton', 'getChatMenuButton'],
    'Unexpected managed bot connection call sequence');
checkConnection($calls[4] === ['child', 'getWebhookInfo', []]
    && $calls[5][2] === ['url' => $webhookUrl, 'secret_token' => $worker['webhookSecret'],
        'allowed_updates' => ['message', 'callback_query']], 'Webhook guard or payload mismatch');
checkConnection($calls[7][2] === ['chat_id' => $owner, 'menu_button' => ['type' => 'web_app',
    'text' => 'باز کردن فروشگاه', 'web_app' => ['url' => $storeUrl]]], 'Mini App menu payload mismatch');
checkConnection($calls[8][2] === ['chat_id' => $owner], 'Mini App menu readback was not scoped to the owner chat');
checkConnection($state['webhook']['url'] === $webhookUrl && $state['secret'] === $worker['webhookSecret']
    && strlen($state['secret']) === 64 && $state['allowed'] === ['message', 'callback_query'],
    'Stored webhook does not match the prepared channel');
checkConnection($state['menus'] === [(string) $owner => $calls[7][2]['menu_button']]
    && $state['defaultMenu'] === ['type' => 'default'],
    'Stored Mini App menu was not limited to the owner chat');
checkConnection($core['registrationOwner'] === $owner && $core['sellerId'] === 22 && $core['agentSetup'] === true
    && $core['identityApp'] === 'FixtureAgentBot' && $core['botToken'] === '124:fixture_child_secret'
    && $core['webhookSecret'] === $worker['webhookSecret'] && $worker['botToken'] === $core['botToken']
    && $worker['storeUrl'] === $storeUrl && array_keys($bundle['workerChannel']) === ['seller'],
    'Core and Worker channel patches disagree');
checkConnection(($bundle['setup']['webhook'] ?? null) === ['url' => $webhookUrl,
    'allowedUpdates' => ['message', 'callback_query'], 'verified' => true]
    && ($bundle['setup']['menu'] ?? null) === ['type' => 'web_app', 'text' => 'باز کردن فروشگاه',
        'url' => $storeUrl, 'verified' => true], 'Missing setup readback summary');
checkConnection(!str_contains(json_encode($bundle['setup'], JSON_THROW_ON_ERROR), $worker['botToken'])
    && !str_contains(json_encode($bundle['setup'], JSON_THROW_ON_ERROR), $worker['webhookSecret'])
    && !str_contains(json_encode($bundle['reservation'], JSON_THROW_ON_ERROR), $worker['botToken']),
    'Setup readback exposed a credential');

// Replaying the connection cannot replace the verified webhook or menu or add credentials.
$calls = [];
$snapshot = $state;
$error = $rejected(static fn () => ManagedBotProvisioning::connect($db, $config, $origin, $miniApp, $edgeOrigin, $telegram));
checkConnection(array_column($calls, 1) === $prepareOnly && $state === $snapshot
    && $error->getMessage() === 'Choose a fresh managed bot with no existing webhook.',
    'Replaying connection mutated the configured bot');
$rejected(static function () use ($db, $config, $origin, $miniApp, $edgeOrigin, $telegram): void {
    putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["420001"],"seller":["43"]}');
    try {
        ManagedBotProvisioning::connect($db, $config, $origin, $miniApp, $edgeOrigin, $telegram);
    } finally {
        putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["420001"],"seller":["420001"]}');
    }
});

// The owner completes the optional shop form and activates the same bot with owner proof only.
$parsed = CheckoutChannels::parse(json_encode(['primary' => $channels['primary'],
    'seller' => $bundle['coreChannel']['seller']], JSON_THROW_ON_ERROR));
checkConnection(AgentShop::setup($db, '420002', $parsed, ['operation' => 'list']) === null,
    'Another account saw the managed shop form');
$ready = AgentShop::setup($db, '420001', $parsed, ['operation' => 'list']);
checkConnection($ready === ['state' => 'ready', 'suggestion' => 'FixtureAgentBot', 'mode' => 'managed'],
    'Prepared owner did not see the managed form');
$logo = strtr(base64_encode(str_repeat("\x54\x17", 24 * 24)), '+/', '-_');
$setup = ['operation' => 'activate', 'title' => 'فروشگاه آزمایشی', 'logo' => $logo];
foreach ([['title' => '<b>'], ['logo' => 'short'], ['proof' => 'wrong'], ['owner' => 'other']] as $invalid) {
    $rejected(static function () use ($db, $parsed, $invalid, $setup): void {
        Store::tx($db, static fn () => AgentShop::setup($db, '420001', $parsed, $invalid + $setup));
    });
}
checkConnection((int) $db->query('SELECT COUNT(*) FROM seller_bot_profile')->fetchColumn() === 0,
    'Invalid managed form mutated the profile');
$pending = Store::tx($db, static fn () => AgentShop::setup($db, '420001', $parsed, $setup));
checkConnection($pending['state'] === 'pending'
    && preg_match('~\Ahttps://t\.me/FixtureAgentBot\?start=(bind_[a-f0-9]{32})\z~', $pending['url'] ?? '', $match) === 1,
    'Managed activation link mismatch');
$nonce = substr($match[1], strlen('bind_'));
checkConnection(!SellerBotRegistry::confirm($db, 'seller', $parsed['seller'], 420002, $nonce)
    && !SellerBotRegistry::active($db, 'seller', $parsed['seller']), 'Another account activated the managed bot');
checkConnection(SellerBotRegistry::confirm($db, 'seller', $parsed['seller'], 420001, $nonce)
    && SellerBotRegistry::active($db, 'seller', $parsed['seller'])
    && !SellerBotRegistry::confirm($db, 'seller', $parsed['seller'], 420001, $nonce),
    'Owner confirmation did not activate the managed bot once');
$credential = $db->query('SELECT HEX(token_hash),HEX(webhook_hash) FROM seller_bot_credential WHERE bot_id=124')
    ->fetch(PDO::FETCH_NUM);
checkConnection($credential === [strtoupper(hash('sha256', $worker['botToken'])),
    strtoupper(hash('sha256', $worker['webhookSecret']))], 'Stored credential fingerprints mismatch');
$brand = AgentShop::brand($db, $parsed['seller'], $parsed['seller']['brand']);
checkConnection($brand['name'] === $setup['title'] && $brand['logo'] === $logo
    && $brand['directSupport'] === '', 'Mini App brand readback mismatch');
checkConnection($state['webhook']['url'] === $webhookUrl
    && ($state['menus'][(string) $owner]['web_app']['url'] ?? null) === $storeUrl
    && $state['defaultMenu'] === ['type' => 'default'],
    'Owner activation changed the verified webhook or Mini App menu');
echo "Managed bot connection passed: fresh owner reservation, duplicate refusal, webhook and Mini App menu setup, readback, rollback and owner activation.\n";
