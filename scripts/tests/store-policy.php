<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\{CheckoutChannels, CheckoutDrafts, CheckoutInvoices, SellerCredit, SellerMembership, SellerPaymentUnavailable, SellerTransfer};
use Faoxima\Telegram\Runtime\{AgentShop, SellerBotRegistry};

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkPolicy(bool $valid, string $reason): void
{
    if (!$valid) throw new RuntimeException($reason);
}

function policyDenied(callable $attempt): bool
{
    try {
        return $attempt() === null;
    } catch (DomainException | SellerPaymentUnavailable) {
        return true;
    }
}

// Use a dedicated empty database. Never reuse an installation or another test's state.
$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
checkPolicy(!$db->query('SHOW TABLES')->fetchColumn(), 'Expected an empty policy test database');
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
foreach ([CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), ...SellerMembership::schema(),
    SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(), AgentShop::schema(), AgentShop::supportSchema()] as $sql) {
    $db->exec($sql);
}
$db->exec('CREATE TABLE user (id BIGINT PRIMARY KEY, agent VARCHAR(10), expire BIGINT, User_Status VARCHAR(32)) ENGINE=InnoDB');
$db->exec("INSERT INTO user VALUES (1002,'n',NULL,'active'), (1003,'n2',NULL,'active')");
$db->exec('CREATE TABLE admin (id_admin VARCHAR(40) PRIMARY KEY, rule VARCHAR(40))
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$db->exec("INSERT INTO admin VALUES ('1000','administrator'), ('1001','administrator'), ('1002','support'), ('1003','Administrator')");

$names = [21 => 'primary', 22 => 'blue', 23 => 'green'];
$owners = [22 => 1002, 23 => 1003];
$channels = [];
foreach ($names as $seller => $name) {
    $channels[$name] = [
        'sellerId' => $seller, 'botToken' => ($seller + 100) . ':' . bin2hex(random_bytes(24)),
        'webhookSecret' => bin2hex(random_bytes(32)), 'brand' => ['name' => $name, 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'trial', 'finalPrice' => 95000, 'wholesalePrice' => 60000]],
    ] + (isset($owners[$seller])
        ? ['registrationOwner' => $owners[$seller], 'identityApp' => 'FixtureAgentBot', 'agentSetup' => true]
        : ['customerWallet' => true]);
    SellerCredit::configure($db, $seller, 300000, false);
}
$config = json_encode($channels, JSON_THROW_ON_ERROR);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $config);
$channels = CheckoutChannels::parse($config);
foreach ($owners as $seller => $actor) {
    $name = $names[$seller];
    $command = SellerBotRegistry::issue($db, $name, $channels[$name], 'agent-setup');
    checkPolicy(SellerBotRegistry::confirm($db, $name, $channels[$name], $actor, substr($command, -32)), "Binding $name");
    SellerTransfer::register($db, $seller, (string) $actor, $seller === 22 ? '4111111111111111' : '5555555555554444', 'فروشنده');
}

require __DIR__ . '/fixtures/store-policy-race.php';
require __DIR__ . '/fixtures/store-policy.php';
