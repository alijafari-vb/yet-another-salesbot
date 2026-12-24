<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);
if (PHP_SAPI === 'cli') {
    require $root . '/src/bootstrap.php';
    $db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable fixture database'),
        getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
    if ($argv[1] === 'import-service') {
        $class = \Faoxima\Orders\Checkout\CheckoutSubscriptions::class;
        $id = str_repeat('a', 32);
        $class::import($db, (int) $argv[2], $argv[3], $id, [], null);
        $class::import($db, (int) $argv[2], $argv[3], $id, [], null);
        try {
            $class::import($db, (int) $argv[2], 'another-customer', $id, ['status' => 'active'], time());
        } catch (RuntimeException $error) {
            if ($error->getMessage() === 'Subscription owner conflict') exit;
            throw $error;
        }
        throw new RuntimeException('Imported subscription owner changed');
    }
    if ($argv[1] === 'issued-at') {
        $query = $db->prepare('SELECT issued_at FROM checkout_seller_invoice WHERE id = UNHEX(?)');
        $query->execute([$argv[2]]);
        echo $query->fetchColumn();
        exit;
    }
    if ($argv[1] === 'application-credit') {
        $db->prepare('INSERT INTO seller_application_credit (account_id,source_id,balance_toman)
            SELECT id,21,2500 FROM storefront_account WHERE login_key=?')->execute([$argv[2]]);
        exit;
    }
    if ($argv[1] === 'main-agent-link') {
        $db->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance BIGINT, User_Status VARCHAR(20), agent VARCHAR(5), expire BIGINT, username VARCHAR(40))");
        $db->exec("INSERT INTO user VALUES ('44003',300000,'active','n2',NULL,'representative')");
        $owner = $db->query("SELECT LOWER(HEX(id)) FROM storefront_account WHERE login_key='review_approve'")->fetchColumn();
        $web = \Faoxima\Api\Runtime\StorefrontAccounts::customer($db, 21, $owner);
        $db->prepare("INSERT INTO checkout_identity_link VALUES (21,'alpha','101',?,'44003',?)")->execute([$web, time()]);
        $db->prepare("INSERT INTO storefront_auth_grant VALUES (UNHEX(?),21,'alpha','101',?,'44003',UNHEX(?),NOW())")
            ->execute([bin2hex(random_bytes(16)), $web, $owner]);
        exit;
    }
    if ($argv[1] === 'web-admin') {
        \Faoxima\Orders\Checkout\SellerCredit::configure($db, 23, 250000, false);
        $db->exec('CREATE TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, username VARCHAR(70), rule VARCHAR(40), password_hash VARCHAR(255), iplogin VARCHAR(200))');
        $db->exec("INSERT INTO admin VALUES ('9100','fixture-admin','administrator','',NULL)");
        exit;
    }
    if ($argv[1] === 'setup') {
        $db->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(500) PRIMARY KEY, value TEXT NOT NULL)');
        foreach (\Faoxima\Api\Runtime\StorefrontAccounts::schema() as $statement) {
            $db->exec($statement);
        }
        foreach (\Faoxima\Support\StorefrontTickets::schema() as $statement) {
            $db->exec($statement);
        }
        $db->exec(\Faoxima\Orders\Checkout\CheckoutDrafts::tableDdl());
        foreach (\Faoxima\Orders\Checkout\CheckoutInvoices::schema() as $sql) {
            $db->exec($sql);
        }
        $limit = getenv('YASB_TEST_GATEWAY_CREDIT') ? 1000000 : 250000;
        \Faoxima\Orders\Checkout\SellerCredit::configure($db, 21, $limit, false);
        \Faoxima\Orders\Checkout\SellerCredit::configure($db, 22, $limit, false);
        foreach (\Faoxima\Payments\Receipts\Settings::ddl() as $sql) {
            $db->exec($sql);
        }
        $db->exec('CREATE TABLE PaySetting (NamePay VARCHAR(100) PRIMARY KEY, ValuePay TEXT NOT NULL)');
        \Faoxima\Payments\Receipts\Settings::settingSet($db, 'sbv_api_key', getenv('YASB_LEGACY_FORAPP_KEY'));
        $db->exec(\Faoxima\Telegram\Runtime\SellerBot::schema());
        $db->exec(\Faoxima\Telegram\Runtime\SellerBotRegistry::schema());
        $db->exec(\Faoxima\Telegram\Runtime\SellerBotRegistry::credentialSchema());
        exit;
    }
    if ($argv[1] === 'identity-fixture') {
        $db->exec('CREATE TABLE user (id VARCHAR(32) PRIMARY KEY, Balance BIGINT UNSIGNED NOT NULL)');
        $db->exec("INSERT INTO user (id, Balance) VALUES ('710000010002', 321000), ('710000010003', 7000)");
        exit;
    }
    if ($argv[1] === 'expire-identity') {
        $db->exec('UPDATE checkout_identity_request SET expires_at = 1');
        exit;
    }
    if ($argv[1] === 'primary-link') {
        function telegram($method, $payload) {
            if ($method === 'sendMessage') {
                $GLOBALS['proof'] = $payload;
            }
            return ['ok' => true];
        }
        putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=alpha');
        $shop = json_decode(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'), true)['alpha'];
        $link = new \Faoxima\Orders\Checkout\StorefrontIdentityLink($db, 21, 'alpha', $shop['botToken']);
        $browser = hash('sha256', random_bytes(20));
        $web = 'web:' . hash('sha256', random_bytes(20));
        $challenge = $link->begin($web, $browser, '0');
        $chat = ['id' => 710000010007, 'type' => 'private'];
        $message = ['chat' => $chat, 'from' => $chat, 'text' => '/start seller_' . $challenge];
        $main = \Faoxima\Telegram\Runtime\PrimaryCheckout::class;
        $update = ['message' => $message, 'update_id' => 901];
        if (!$main::ownsUpdate($update) || !$main::handle($db, $update, $shop['botToken'])
            || $link->linkedCustomer($web) !== null) throw new RuntimeException('Unexpected Start effect');
        $button = json_decode($GLOBALS['proof']['reply_markup'], true)['inline_keyboard'][0][0];
        $update = ['callback_query' => ['id' => '11', 'from' => $chat, 'message' => ['chat' => $chat],
            'data' => $button['callback_data']], 'update_id' => 902];
        if (!$main::handle($db, $update, $shop['botToken'])) throw new RuntimeException('Primary callback');
        $preview = $link->preview($web, $browser, $challenge);
        if ($preview['telegram']['invoices'] !== 0 || $link->linkedCustomer($web) !== null) throw new RuntimeException('Unexpected preview');
        $link->redeem($web, $browser, $challenge, $preview['digest']);
        if ($link->linkedCustomer($web) !== (string) $chat['id']) throw new RuntimeException('Primary link');
        $link->disconnect($web);
        require __DIR__ . "/storefront-auth-grants.php";
        exit;
    }
    if ($argv[1] === 'enable-email') {
        $db->exec("INSERT INTO shopSetting VALUES ('web_email_21_alpha','on')");
        exit;
    }
    if ($argv[1] === 'enable-migration') {
        $db->exec("INSERT INTO shopSetting VALUES ('web_password_21_alpha','on'),('web_password_22_beta','on')");
        exit;
    }
    if ($argv[1] === 'extend-credit') {
        \Faoxima\Orders\Checkout\SellerCredit::configure($db, 21, 300000, false);
        exit;
    }
    if ($argv[1] === 'due-reminder') {
        $db->exec('UPDATE checkout_identity_reminder SET due_at=1 WHERE tenant_id=21');
        exit;
    }
    if ($argv[1] === 'change-observation') {
        if (!$db->exec("UPDATE checkout_subscription_snapshot SET observed_at=COALESCE(observed_at,0)+1 WHERE tenant_id=21")) {
            throw new RuntimeException('Expected a usage snapshot');
        }
        exit;
    }
    if ($argv[1] === 'financial-snapshot') {
        $queries = [
            'wallet' => 'SELECT id, Balance FROM user ORDER BY id',
            'quotes' => 'SELECT * FROM checkout_draft ORDER BY id',
            'invoice' => 'SELECT HEX(id), draft_id, issued_at FROM checkout_seller_invoice ORDER BY id',
            'payment' => 'SELECT tenant_id, payment_id, HEX(invoice_id), amount_toman FROM checkout_seller_payment ORDER BY tenant_id, payment_id',
            'delivery' => 'SELECT HEX(invoice_id), state FROM checkout_seller_delivery ORDER BY invoice_id',
            'credit' => 'SELECT * FROM checkout_seller_credit ORDER BY tenant_id',
            'hold' => 'SELECT tenant_id, HEX(invoice_id), amount_toman, state FROM checkout_seller_credit_hold ORDER BY tenant_id, invoice_id',
        ];
        foreach (['checkout_subscription_snapshot', 'checkout_seller_refund', 'checkout_seller_renewal',
            'checkout_loyalty_entry', 'checkout_seller_delivery_result', 'storefront_ticket', 'storefront_ticket_message'] as $table) {
            $rows = $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
            sort($rows);
            $snapshot[$table] = hash('sha256', serialize($rows));
        }
        foreach ($queries as $name => $query) {
            $snapshot[$name] = $db->query($query)->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode($snapshot, JSON_THROW_ON_ERROR);
        exit;
    }
    if ($argv[1] === 'fault-on') {
        $db->exec("CREATE TRIGGER reject_forapp_checkout BEFORE UPDATE ON checkout_seller_delivery
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture payment error'");
        exit;
    }
    if ($argv[1] === 'fault-off') {
        $db->exec('DROP TRIGGER reject_forapp_checkout');
        exit;
    }
    if ($argv[1] === 'expire') {
        $db->prepare('UPDATE checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id = d.id
            SET d.expires_at = ? WHERE i.id = UNHEX(?)')->execute([time() - 1, $argv[2]]);
        exit;
    }
    if ($argv[1] === 'panels') {
        $db->exec('CREATE TABLE marzban_panel (id INT AUTO_INCREMENT PRIMARY KEY, code_panel VARCHAR(64),
            type VARCHAR(20), status VARCHAR(16), url_panel VARCHAR(2000), username_panel VARCHAR(200), password_panel VARCHAR(200),
            version_panel VARCHAR(60), conecton VARCHAR(100), proxies TEXT, inbounds TEXT, api_key VARCHAR(200))');
        $insert = $db->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
            version_panel,conecton,api_key) VALUES (?,'rebecca','active',?,?,'0','offconecton',?)");
        foreach (array_slice($argv, 3) ?: ['alpha', 'beta'] as $name) {
            $insert->execute([$name, $argv[2], $name, 'fixture-' . $name]);
        }
        exit;
    }
    $snapshot = $db->query('SELECT d.tenant_id, d.customer_id, d.request_reference, d.operation_key, d.final_price,
        f.state, LOWER(HEX(i.id)) AS invoiceId
        FROM checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id = d.id
        JOIN checkout_seller_delivery f ON i.id = f.invoice_id ORDER BY d.tenant_id, d.id')->fetchAll(PDO::FETCH_ASSOC);
    $forapp = $db->query("SELECT p.tenant_id, s.checkout_account, s.amount_rial, p.amount_toman, LOWER(HEX(p.invoice_id)) AS invoiceId
        FROM checkout_seller_payment p JOIN card_sms_deposit s ON p.payment_id = CONCAT('forapp:',s.id)
        AND p.tenant_id = s.checkout_tenant_id WHERE s.state = 'checkout_paid' ORDER BY p.tenant_id, p.invoice_id")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['invoices' => $snapshot,
        'forapp' => $forapp,
        'payments' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn(),
        'botUpdates' => (int) $db->query('SELECT COUNT(*) FROM seller_bot_updates')->fetchColumn()], JSON_THROW_ON_ERROR);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$_SERVER['HTTPS'] = 'on';
putenv('FAOXIMA_SELLER_MINIAPP_URL=' . (getenv('YASB_TEST_LINK_ORIGIN') ?: 'https://seller-fixture.example.test') . '/app/seller.php');
$lab = getenv('YASB_SELLER_FIXTURE_PATH');
$login = $_SERVER['HTTP_X_FIXTURE_WEB_LOGIN'] ?? '';
$fixtureKey = getenv('YASB_STOREFRONT_FIXTURE_KEY');
if ($fixtureKey && hash_equals('alpha:' . $fixtureKey, $login)) {
    $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] = 'fixture-browser-customer';
    $_SERVER['FAOXIMA_AUTHENTICATED_SELLER'] = '21';
} elseif ($fixtureKey && hash_equals('alpha-other:' . $fixtureKey, $login)) {
    $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] = 'another-browser-customer';
    $_SERVER['FAOXIMA_AUTHENTICATED_SELLER'] = '21';
} elseif ($fixtureKey && hash_equals('beta:' . $fixtureKey, $login)) {
    $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] = 'fixture-browser-customer';
    $_SERVER['FAOXIMA_AUTHENTICATED_SELLER'] = '22';
}
if (is_file($lab . '/main-agent')) {
    $manual = json_decode(getenv('YASB_MANUAL_SELLER'), true, flags: JSON_THROW_ON_ERROR);
    putenv('YASB_MANUAL_SELLER=' . json_encode($manual + ['faoximaBotId' => '101'], JSON_THROW_ON_ERROR));
}
if (is_file($lab . '/channels.json')) {
    putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . file_get_contents($lab . '/channels.json'));
}
if (is_file($lab . '/routes.json')) {
    putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . file_get_contents($lab . '/routes.json'));
}
if (in_array($path, ['/s/worker.js', '/shop/worker.js'], true)) {
    require $root . '/app/storefront-worker.php';
    exit;
}
if (preg_match('~^/(s|shop)/([a-z0-9-]+)$~D', $path, $match)) {
    $_GET = [$match[1] === 's' ? 'shop' : 'channel' => $match[2]];
    require $root . '/app/storefront.php';
    exit;
}
if (in_array($path, ['/api/seller-bot.php', '/api/checkout-draft.php', '/api/storefront.php', '/api/storefront-identity.php', '/api/checkout-gateway.php', '/payment/forapp.php'], true)) {
    if (!is_dir($lab . '/api')) {
        mkdir($lab . '/api', 0700);
        mkdir($lab . '/payment', 0700);
        symlink($root . '/src', $lab . '/src');
        touch($lab . '/botapi.php');
        touch($lab . '/function.php');
    }
    file_put_contents($lab . '/config.php', <<<'PHP'
    <?php
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
    $connect = null;
    PHP);
    $file = $root . $path;
    if (!is_file($file)) {
        http_response_code(404);
        exit;
    }
    copy($file, $lab . $path);
    if ($path === '/payment/forapp.php') {
        chdir($lab);
    }
    require $lab . $path;
    return true;
}
return false;
