<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Runtime\SellerBotRegistry as Registry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: null, getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Registry::schema()));
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Registry::credentialSchema()));

function verifyRegistration(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Unexpected registration state');
}

$owner = 710000010002;
$config = ['sellerId' => 21, 'registrationOwner' => $owner, 'botToken' => '101:' . bin2hex(random_bytes(32)),
    'webhookSecret' => bin2hex(random_bytes(32)), 'brand' => ['name' => 'Sample', 'mark' => 'S', 'accent' => '#15539c'],
    'offers' => ['standard' => ['target' => 'standard', 'label' => 'test', 'finalPrice' => 91000]]];
$shop = CheckoutChannels::parse(json_encode(['alpha' => $config], JSON_THROW_ON_ERROR))['alpha'];
$issue = static fn () => substr(Registry::issue($db, 'alpha', $shop, 'fixture'), strlen('/start bind_'));
$expired = $issue();
$db->exec('UPDATE seller_bot_registry SET expires_at=UTC_TIMESTAMP()');
verifyRegistration(!Registry::confirm($db, 'alpha', $shop, $owner, $expired));
$old = $issue();
$current = $issue();
verifyRegistration(!Registry::confirm($db, 'alpha', $shop, $owner, $old));
verifyRegistration(!Registry::confirm($db, 'alpha', $shop, $owner + 1, $current));
verifyRegistration(!Registry::confirm($db, 'beta', $shop, $owner, $current));
verifyRegistration(!Registry::active($db, 'alpha', $shop));
verifyRegistration(Registry::confirm($db, 'alpha', $shop, $owner, $current));
verifyRegistration(!Registry::confirm($db, 'alpha', $shop, $owner, $current));
verifyRegistration(Registry::active($db, 'alpha', $shop));
$other = ['botToken' => '202:' . bin2hex(random_bytes(32))] + $shop;
foreach ([['beta', ['sellerId' => 22] + $shop], ['beta', $other], ['alpha', ['sellerId' => 22] + $other],
    ['alpha', ['registrationOwner' => $owner + 1] + $shop]] as [$name, $row]) {
    verifyRegistration(!Registry::active($db, $name, $row));
    try {
        Registry::issue($db, $name, $row, 'fixture');
        throw new RuntimeException('Duplicate registration');
    } catch (PDOException $error) {
        verifyRegistration(($error->errorInfo[1] ?? null) === 1062);
    }
}
verifyRegistration((int) $db->query('SELECT COUNT(*) FROM seller_bot_registry WHERE confirmed_at IS NOT NULL
    AND challenge_hash IS NULL AND expires_at IS NULL')->fetchColumn() === 1);
echo "Single active registration, expiry, ownership, replay and unique bot, store and channel passed.\n";

$beta = ['sellerId' => 22, 'registrationOwner' => $owner + 1, 'webhookSecret' => bin2hex(random_bytes(32))] + $other;
$second = substr(Registry::issue($db, 'beta', $beta, 'fixture'), strlen('/start bind_'));
verifyRegistration(Registry::confirm($db, 'beta', $beta, $owner + 1, $second));
$new = ['botToken' => '101:' . bin2hex(random_bytes(32)), 'webhookSecret' => bin2hex(random_bytes(32))] + $shop;
verifyRegistration(Registry::status($db, 'alpha', $new) === 'changed');
verifyRegistration(!Registry::revoke($db, 'alpha', $beta, 'fixture'));
verifyRegistration(Registry::revoke($db, 'alpha', $shop, 'fixture'));
verifyRegistration(!Registry::revoke($db, 'alpha', $shop, 'fixture'));
verifyRegistration(!Registry::active($db, 'alpha', $shop));
foreach ([$shop, ['botToken' => $shop['botToken']] + $new, ['webhookSecret' => $shop['webhookSecret']] + $new] as $used) {
    try {
        Registry::issue($db, 'alpha', $used, 'fixture');
        throw new RuntimeException('Revoked credential accepted');
    } catch (DomainException) {
    }
}
$expiredRotation = substr(Registry::issue($db, 'alpha', $new, 'fixture'), strlen('/start bind_'));
$db->exec("UPDATE seller_bot_registry SET expires_at=UTC_TIMESTAMP() WHERE channel='alpha'");
verifyRegistration(!Registry::confirm($db, 'alpha', $new, $owner, $expiredRotation));
verifyRegistration(!Registry::active($db, 'alpha', $new));
$proof = substr(Registry::issue($db, 'alpha', $new, 'fixture'), strlen('/start bind_'));
verifyRegistration(!Registry::confirm($db, 'alpha', $new, $owner, $expiredRotation));
verifyRegistration(!Registry::confirm($db, 'alpha', $shop, $owner, $proof));
verifyRegistration(!Registry::confirm($db, 'alpha', $new, $owner + 1, $proof));
verifyRegistration(!Registry::active($db, 'alpha', $new));
verifyRegistration(Registry::confirm($db, 'alpha', $new, $owner, $proof));
verifyRegistration(!Registry::confirm($db, 'alpha', $new, $owner, $proof));
verifyRegistration(!Registry::active($db, 'alpha', $shop));
verifyRegistration(Registry::active($db, 'alpha', $new));
verifyRegistration(Registry::active($db, 'beta', $beta));
echo "Rotation, revocation, stale configuration and independent second seller passed.\n";

$db->exec('CREATE TEMPORARY TABLE user (id BIGINT PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20))');
$db->prepare("INSERT INTO user VALUES (?,'n2',NULL,'Active')")->execute([$owner]);
$managed = ['sellerId' => 23, 'botToken' => '303:' . bin2hex(random_bytes(32)), 'registrationOwner' => $owner,
    'webhookSecret' => bin2hex(random_bytes(32)), 'agentSetup' => true, 'identityApp' => 'FixtureManagedBot',
    'manualCardOnly' => true] + $shop;
$db->prepare("INSERT INTO seller_bot_registry (bot_id,tenant_id,channel,owner_id,requested_by,confirmed_at)
    VALUES (303,23,'managed',?,'managed-bot',UTC_TIMESTAMP())")->execute([$owner]);
verifyRegistration(Registry::renewManaged($db, 'managed', $managed, $owner) === null);
$initial = substr(Registry::issue($db, 'managed', $managed, 'managed-bot'), strlen('/start bind_'));
$db->exec("UPDATE seller_bot_registry SET expires_at=UTC_TIMESTAMP() WHERE bot_id=303");
verifyRegistration(Registry::renewManaged($db, 'managed', $managed, $owner + 1) === null);
$db->exec("UPDATE user SET User_Status='block'");
verifyRegistration(Registry::renewManaged($db, 'managed', $managed, $owner) === null);
$db->exec("UPDATE user SET User_Status='Active'");
$renewed = Registry::renewManaged($db, 'managed', $managed, $owner);
verifyRegistration(is_string($renewed) && $renewed !== $initial);
verifyRegistration(!Registry::confirm($db, 'managed', $managed, $owner, $initial));
verifyRegistration(Registry::confirm($db, 'managed', $managed, $owner, $renewed));
verifyRegistration((int) $db->query('SELECT profile_confirmed FROM seller_bot_registry WHERE bot_id=303')->fetchColumn() === 0);
verifyRegistration(Registry::revoke($db, 'managed', $managed, 'fixture'));
$db->exec("UPDATE seller_bot_registry SET challenge_hash=UNHEX(REPEAT('ab',32)) WHERE bot_id=303");
verifyRegistration(Registry::renewManaged($db, 'managed', $managed, $owner) === null);
echo "Managed recovery passed: prior issue required, wrong owner and block refused, profile unchanged and revocation preserved.\n";
