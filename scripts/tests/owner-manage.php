<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\OwnerManageWorkspace;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerPlans;
use Faoxima\Telegram\Runtime\SellerBotRegistry as Registry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkManage(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false]);
$db->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $statement) {
    $db->exec($statement);
}
$db->exec(SellerPlans::schema());
$db->exec(Registry::schema());
$db->exec(Registry::credentialSchema());
$db->exec('CREATE TABLE user (id BIGINT PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20))');

$owner = 88101;
$db->prepare("INSERT INTO user VALUES (?,'n2',NULL,'Active')")->execute([$owner]);
$config = ['sellerId' => 21, 'registrationOwner' => $owner, 'botToken' => '404:' . bin2hex(random_bytes(32)),
    'webhookSecret' => bin2hex(random_bytes(32)), 'agentSetup' => true, 'identityApp' => 'FixtureShopBot',
    'manualCardOnly' => true, 'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#15539c'],
    'offers' => ['standard' => ['target' => 'standard', 'label' => 'پایه', 'finalPrice' => 91000]]];
$channels = CheckoutChannels::parse(json_encode(['seller' => $config], JSON_THROW_ON_ERROR));
$channel = $channels['seller'];
checkManage(CheckoutChannels::directSupport($channel), 'Fixture channel is not a seller bot channel');

// Before activation nobody reads the management home.
checkManage(OwnerManageWorkspace::read($db, 'seller', $channels, null, $owner) === null, 'Inactive bot returned a model');
$nonce = substr(Registry::issue($db, 'seller', $channel, 'fixture'), strlen('/start bind_'));
checkManage(Registry::confirm($db, 'seller', $channel, $owner, $nonce), 'Could not activate the fixture bot');

// Without an agency credit account, the credit card is hidden and nothing else is invented.
$model = OwnerManageWorkspace::read($db, 'seller', $channels, null, $owner);
checkManage(is_array($model) && $model['route'] === 'owner/manage' && $model['layout'] === 'v32', 'Missing manage model');
checkManage($model['values']['t1'] === 'فروشگاه آزمایشی' && $model['values']['t2'] === 'بات فعال', 'Wrong store identity');
checkManage($model['values']['t10'] === '۰' && $model['values']['t8'] === 'واریزهای منتظر', 'Wrong pending receipts');
checkManage(!isset($model['values']['t4']) && ($model['states']['n12']['hidden'] ?? false) === true, 'Credit invented without a statement');
checkManage(($model['states']['n54']['hidden'] ?? false) === true && ($model['states']['n87']['hidden'] ?? false) === true,
    'Unconnected tiles are visible');
checkManage($model['actions']['n15'] === null && $model['actions']['n27'] === null && $model['actions']['n8'] === null,
    'Unconnected controls are bound');

// With a credit statement the real available balance is shown and only the credit ledger is linked.
SellerCredit::configure($db, 21, 60000, false);
$model = OwnerManageWorkspace::read($db, 'seller', $channels, null, $owner);
checkManage(($model['values']['t4'] ?? null) === '۶۰٬۰۰۰' && $model['values']['t5'] === 'تومان', 'Wrong credit amount');
checkManage(str_starts_with($model['values']['t6'] ?? '', 'قابل استفاده') && $model['values']['t7'] === 'رزرو ۰ تومان',
    'Wrong credit caption');
checkManage(!isset($model['states']['n12']) && ($model['actions']['n15']['route'] ?? null) === 'owner/creditHub',
    'Credit ledger is not linked');
$db->exec('UPDATE checkout_seller_credit SET suspended=1 WHERE tenant_id=21');
$model = OwnerManageWorkspace::read($db, 'seller', $channels, null, $owner);
checkManage(($model['values']['t4'] ?? null) === '۰' && $model['values']['t7'] === 'رزرو ۰ تومان',
    'Suspended credit is still spendable');
$db->exec('UPDATE checkout_seller_credit SET suspended=0 WHERE tenant_id=21');

// Another Telegram actor, a web session and a revoked bot never receive the model.
checkManage(OwnerManageWorkspace::read($db, 'seller', $channels, null, $owner + 1) === null, 'Foreign actor read management');
checkManage(OwnerManageWorkspace::read($db, 'seller', $channels, ['account' => ['id' => str_repeat('a', 32)]], null) === null,
    'Web session read seller bot management');
Registry::revoke($db, 'seller', $channel, 'fixture');
checkManage(OwnerManageWorkspace::read($db, 'seller', $channels, null, $owner) === null, 'Revoked bot returned a model');

echo "Owner manage read model, credit statement, pending receipts and owner-only authority passed.\n";
