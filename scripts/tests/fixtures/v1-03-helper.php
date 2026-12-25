<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryRouter;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutFunnel;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutRenewals;
use Faoxima\Orders\Checkout\ResellerCardPolicy;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerLocalPolicy;
use Faoxima\Orders\Checkout\StorePolicy;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Receipts\Settings;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;
use Faoxima\Telegram\Gateway\Routes;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\ManagedBotRequest;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotConnection;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 3) . '/src/bootstrap.php';
$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Fixture database required'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

try {
    $command = $argv[1] ?? '';
    if ($command === 'setup') {
        $schema = [
            CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), ...SellerCredit::schema(),
            ...ResellerCardPolicy::schema(), ...SellerLocalPolicy::schema(), ...TransferDestination::schema(),
            StorePolicy::schema(), CheckoutFunnel::schema(), CheckoutRenewals::schema(),
            SellerBot::schema(), SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(),
            ManagedBotRequest::schema(), AgentShop::schema(), AgentShop::supportSchema(),
            NativeWorkspaceCallbacks::schema(), \Faoxima\Orders\Checkout\SellerPlans::schema(),
            CheckoutChannelStore::schema(),
        ];
        foreach (Settings::ddl() as $ddl) $schema[] = $ddl;
        foreach ($schema as $sql) $db->exec($sql);
        $db->exec('CREATE TABLE user (id BIGINT UNSIGNED PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20), Balance BIGINT UNSIGNED NOT NULL DEFAULT 0, maxbuyagent VARCHAR(20) NULL)');
        $db->exec("INSERT INTO user (id,agent,expire,User_Status,Balance) VALUES (420001,'n2',NULL,'Active',500000),(420002,'n2',NULL,'Active',500000)");
        $db->exec('CREATE TABLE PaySetting (NamePay VARCHAR(100) PRIMARY KEY, ValuePay TEXT NOT NULL)');
        SellerCredit::configure($db, 21, 1000000, false);
        SellerCredit::configure($db, 420001, 1000000, false);
        echo json_encode(['status' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'panels') {
        $origin = $argv[2] ?? '';
        if (!filter_var($origin, FILTER_VALIDATE_URL)) throw new RuntimeException('Invalid provider origin');
        $db->exec('CREATE TABLE marzban_panel (id INT AUTO_INCREMENT PRIMARY KEY, code_panel VARCHAR(64),
            type VARCHAR(20), status VARCHAR(16), url_panel VARCHAR(2000), username_panel VARCHAR(200), password_panel VARCHAR(200),
            version_panel VARCHAR(60), conecton VARCHAR(100), proxies TEXT, inbounds TEXT, api_key VARCHAR(200))');
        $insert = $db->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
            version_panel,conecton,api_key) VALUES (?,'rebecca','active',?,?,'0','offconecton',?)");
        foreach (['alpha', 'beta'] as $name) $insert->execute([$name, $origin, $name, 'fixture-' . $name]);
        echo json_encode(['status' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'connect') {
        $logo = rtrim(strtr(base64_encode(str_repeat("\0", 1152)), '+/', '-_'), '=');
        $result = SellerBotConnection::connect($db, '420001', ['operation' => 'connect',
            'title' => $argv[3] ?? 'فروشگاه مسیر', 'logo' => $logo, 'token' => $argv[2] ?? '']);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'secret') {
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        echo (string) ($channels[$argv[2] ?? '']['webhookSecret'] ?? '') . PHP_EOL;
        exit(0);
    }
    if (in_array($command, ['suspend', 'restore', 'disconnect', 'rotate'], true)) {
        $data = ['operation' => $command === 'rotate' ? 'bot-rotate' : 'bot-' . $command];
        if ($command === 'rotate') $data['token'] = $argv[2] ?? '';
        $result = SellerBotConnection::dispatch($db, '420001', $data);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'route-register') {
        $name = $argv[2] ?? '';
        $spec = json_decode($argv[3] ?? '', true, 8, JSON_THROW_ON_ERROR);
        $peers = null;
        $rawPeers = getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true) ?: '';
        if ($rawPeers !== '') $peers = Protocol::peers($rawPeers);
        $saved = Routes::register($db, $name, $spec, $peers);
        echo json_encode(['status' => true, 'route' => Routes::health($db, $saved['peer'])[0] ?? null],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'route-bind') {
        $ok = Routes::bind($db, $argv[2] ?? '', $argv[3] ?? '');
        echo json_encode(['status' => $ok], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($ok ? 0 : 1);
    }
    if ($command === 'route-close') {
        Routes::closeChannel($db, $argv[2] ?? '');
        echo json_encode(['status' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'route-health') {
        echo json_encode(['status' => true, 'routes' => Routes::health($db)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'route-up' || $command === 'route-down') {
        $ok = $command === 'route-up' ? Routes::markUp($db, $argv[2] ?? '')
            : Routes::markDown($db, $argv[2] ?? '', $argv[3] ?? 'operator_down');
        echo json_encode(['status' => $ok], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($ok ? 0 : 1);
    }
    if ($command === 'deliver') {
        $routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true) ?: '';
        if ($routes === '') throw new RuntimeException('Delivery routes unavailable');
        $driver = new CheckoutDeliveryRouter($db, $routes);
        $result = CheckoutDelivery::run($db, (int) $argv[2], (string) $argv[3], $driver);
        echo json_encode(['status' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($result === 'delivered' ? 0 : 3);
    }
    if ($command === 'stats') {
        $channels = CheckoutChannels::parse(CheckoutChannelStore::config($db));
        $channel = $channels['shop-420001'] ?? null;
        echo json_encode([
            'status' => true,
            'invoices' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn(),
            'payments' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn(),
            'deliveries' => $db->query('SELECT state, COUNT(*) AS c FROM checkout_seller_delivery GROUP BY state')
                ->fetchAll(PDO::FETCH_KEY_PAIR),
            'receipts' => (int) $db->query('SELECT COUNT(*) FROM checkout_card_receipt')->fetchColumn(),
            'botUpdates' => (int) $db->query('SELECT COUNT(*) FROM seller_bot_updates')->fetchColumn(),
            'dynamic' => $db->query("SELECT state, revision FROM checkout_dynamic_channel WHERE channel='shop-420001'")
                ->fetch(PDO::FETCH_ASSOC) ?: null,
            'registry' => is_array($channel) ? SellerBotRegistry::status($db, 'shop-420001', $channel) : 'none',
            'mapped' => $db->query("SELECT COUNT(*) FROM checkout_gateway_channel_route WHERE channel='shop-420001'")
                ->fetchColumn(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'outbox') {
        $rows = $db->query("SELECT channel,notice_id,kind,state,attempts,next_attempt_at,last_error
            FROM checkout_gateway_notice ORDER BY created_at,notice_id")->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(['status' => true, 'notices' => $rows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'hold-notify-lock') {
        $lockName = 'yasb.gateway.notify.' . substr(hash('sha256', ($argv[2] ?? '') . '|' . ($argv[3] ?? '')), 0, 40);
        $lock = $db->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) throw new RuntimeException('Could not hold notify lock');
        echo json_encode(['locked' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
        flush();
        usleep(max(0, (int) ($argv[4] ?? 300)) * 1000);
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
        echo json_encode(['status' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    throw new RuntimeException('Unknown helper command');
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
