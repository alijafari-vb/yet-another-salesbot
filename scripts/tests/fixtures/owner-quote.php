<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\OwnerQuote;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Telegram\Runtime\SellerBotRegistry as Registry;

$pdo->exec(Registry::schema());
$pdo->exec(Registry::credentialSchema());
$channel = ['sellerId' => 871, 'registrationOwner' => 77101, 'botToken' => '101:' . bin2hex(random_bytes(32)),
    'webhookSecret' => bin2hex(random_bytes(32)), 'brand' => ['name' => 'Erf', 'mark' => 'E', 'accent' => '#15539c'],
    'offers' => ['office' => ['target' => 'standard', 'label' => 'Office', 'finalPrice' => 180000, 'wholesalePrice' => 120000,
        'renewalPrice' => 90000, 'renewalWholesalePrice' => 60000]]];
$register = static function (array $config) use ($pdo): void {
    $channel = CheckoutChannels::parse(json_encode([$config['name'] => $config['shop']]))[$config['name']];
    $nonce = substr(Registry::issue($pdo, $config['name'], $channel, 'fixture'), strlen('/start bind_'));
    checkCredit(Registry::confirm($pdo, $config['name'], $channel, $channel['registrationOwner'], $nonce), 'Bind owner');
};
$register(['name' => 'erfshop', 'shop' => $channel]);
$configure = static function (array $channel): void {
    putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode(['erfshop' => $channel], JSON_THROW_ON_ERROR));
};
$configure($channel);
putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . json_encode([871 => ['standard' => ['driver' => 'rebecca',
    'panelCode' => 'office', 'rebeccaAdminId' => 51, 'serviceId' => 71, 'durationDays' => 30, 'dataLimitBytes' => 1073741824]]]));
SellerCredit::configure($pdo, 871, 1200000, false);
$quote = static fn ($reference, $name, $count = 1, $owner = 77101) =>
    OwnerQuote::open($pdo, 'erfshop', $owner, $reference, 'office', $name, $count);
$denied = static function (callable $call): void {
    try { $call(); } catch (DomainException) { return; }
    throw new RuntimeException('Invalid owner quote accepted');
};
$denied(fn () => $quote('foreign', 'ali', 1, 77102));
$denied(fn () => $quote('invalid', '../bad'));
$denied(fn () => $quote('zero', 'ali', 0));
$denied(fn () => $quote('insufficient', 'ali', 11));
$before = SellerCredit::statement($pdo, 871);
$results = compete($pdo, [[871,'owner-quote','a'], [871,'owner-quote','b'], [871,'owner-quote','a']]);
checkCredit($results[0] === $results[2], 'Concurrent retry changed the same order');
$names = [$results[0]['value']['items'][0]['name'], $results[1]['value']['items'][0]['name']];
sort($names);
checkCredit($names[0] === 'erfshop-ali' && preg_match('/^erfshop-ali-[1-9][0-9]{2}$/D', $names[1]), 'Name collision');
$batch = $quote('group', 'office', 5);
checkCredit(array_column($batch['items'], 'name') === array_map(fn ($i) => "erfshop-office-0$i", range(1, 5))
    && count(array_unique(array_column($batch['items'], 'id'))) === 5
    && count(array_unique(array_column($batch['items'], 'panelKey'))) === 5, 'Stable group numbering');
$ten = $quote('ten', 'team', 10);
checkCredit([$ten['sale'], $ten['cost'], $ten['profit']] === [1800000, 1200000, 600000], 'Owner preview totals');
checkCredit($ten['items'][9]['name'] === 'erfshop-team-10', 'Two-digit numbering');
$expiring = $quote('unused', 'recycle');
$draftId = (int) $pdo->query("SELECT draft_id FROM checkout_owner_item WHERE tenant_id=871 AND request_reference='unused'")->fetchColumn();
checkCredit(\Faoxima\Orders\Checkout\CheckoutInvoices::issue($pdo, 871, 'owner:77101', $draftId, time()) === null,
    'Retail payment route accepted an owner preview');
checkCredit(\Faoxima\Orders\Checkout\CheckoutDrafts::expire($pdo, 871, $draftId, $expiring['expiresAt']), 'Expiry failed');
$denied(fn () => $quote('unused', 'recycle'));
$reused = $quote('replacement', 'recycle');
checkCredit($reused['items'][0]['name'] === 'erfshop-recycle'
    && $reused['items'][0]['id'] !== $expiring['items'][0]['id'], 'Expired preview retained the name');
checkCredit(!(int) $pdo->query("SELECT COUNT(*) FROM checkout_seller_invoice i JOIN checkout_draft d
    ON i.draft_id=d.id WHERE d.tenant_id=871")->fetchColumn(), 'Preview created an invoice');
// A partial preview must not leave inaccessible items or consume the reference.
$pdo->exec("CREATE TRIGGER fail_owner_item BEFORE INSERT ON checkout_owner_item FOR EACH ROW
    BEGIN IF NEW.position_no=3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
$draftCount = static fn () => (int) $pdo->query('SELECT COUNT(*) FROM checkout_draft WHERE tenant_id=871')->fetchColumn();
$countBefore = $draftCount();
try {
    $quote('interrupted', 'lab', 5);
    throw new RuntimeException('Unexpected partial preview');
} catch (PDOException $error) {
    checkCredit($error->getCode() === '45000', 'Wrong injected failure');
} finally {
    $pdo->exec('DROP TRIGGER fail_owner_item');
}
checkCredit($countBefore === $draftCount() && $quote('interrupted', 'lab', 5)['items'][0]['name'] === 'erfshop-lab-01',
    'Retry did not recover from interrupted preview');
$channel['brand']['name'] = 'Renamed';
$channel['offers']['office']['finalPrice'] = 192000;
$configure($channel);
checkCredit($quote('group', 'office', 5) === $batch, 'Replay lost original names, keys or prices');
checkCredit($quote('new', 'sara')['items'][0]['name'] === 'erfshop-sara', 'Brand change altered prefix');
$denied(fn () => $quote('group', 'office', 4));
$denied(fn () => $quote('group', 'different', 5));
checkCredit($before === SellerCredit::statement($pdo, 871), 'Preview affected wholesale balance');
checkCredit(compete($pdo, [[871, 'owner-quote', 'suspended']], 871) === [['conflict' => 'seller_suspended']],
    'A waiting quote ignored a concurrent suspension');
SellerCredit::configure($pdo, 871, 1200000, false);
$second = ['sellerId' => 872, 'registrationOwner' => 77102, 'botToken' => '102:' . bin2hex(random_bytes(32)),
    'webhookSecret' => bin2hex(random_bytes(32))] + $channel;
$register(['name' => 'erf-shop', 'shop' => $second]);
SellerCredit::configure($pdo, 872, 1200000, false);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode(['erfshop' => $channel, 'erf-shop' => $second]));
$routes = json_decode(getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES'), true);
$routes[872]['standard'] = ['panelCode' => 'second', 'rebeccaAdminId' => 12] + $routes[871]['standard'];
putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . json_encode($routes));
$denied(fn () => OwnerQuote::open($pdo, 'erf-shop', 77101, 'group', 'office', 'office', 5));
$other = OwnerQuote::open($pdo, 'erf-shop', 77102, 'group', 'office', 'ali');
checkCredit(preg_match('/^erfshop-[1-9][0-9]{2}-ali$/D', $other['items'][0]['name']) === 1,
    'Two stores with the same normalized prefix were not separated');
require __DIR__ . '/owner-order.php';
exerciseOwnerOrder($pdo, $batch, $ten, $expiring, $denied);
SellerCredit::configure($pdo, 872, 0, false);
SellerCredit::deposit($pdo, 872, 'agency:fixture-owner-advance', 120000, time());
$prepaid = OwnerQuote::open($pdo, 'erf-shop', 77102, 'prepaid', 'office', 'prepaid');
checkCredit($prepaid['cost'] === 120000 && SellerCredit::statement($pdo, 872)['prepaidToman'] === 120000,
    'Owner quote did not see the prepaid purchase capacity or charged during preview');
$denied(fn () => OwnerQuote::open($pdo, 'erf-shop', 77102, 'prepaid-group', 'office', 'prepaid-group', 2));
checkCredit(Registry::revoke($pdo, 'erfshop', $channel, 'fixture'), 'Disconnect fixture seller');
$denied(fn () => $quote('group', 'office', 5));
$denied(fn () => \Faoxima\Orders\Checkout\OwnerOrder::confirm($pdo, 'erfshop', 77101, $batch['reference']));
$denied(fn () => \Faoxima\Orders\Checkout\OwnerOrder::status($pdo, 'erfshop', 77101, $batch['reference']));
echo "Owner quote identity, concurrent suffix, group replay, price snapshot and revoked access passed.\n";
