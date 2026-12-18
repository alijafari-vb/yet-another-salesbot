<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);
if (PHP_SAPI === 'cli') {
    require $root . '/src/bootstrap.php';
    $db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable fixture database'),
        getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
    if ($argv[1] === 'setup') {
        $db->exec(\Faoxima\Orders\Checkout\CheckoutDrafts::tableDdl());
        foreach (\Faoxima\Orders\Checkout\CheckoutInvoices::schema() as $sql) {
            $db->exec($sql);
        }
        $db->exec(\Faoxima\Telegram\Runtime\SellerBot::schema());
        exit;
    }
    if ($argv[1] === 'panels') {
        $db->exec('CREATE TABLE marzban_panel (id INT AUTO_INCREMENT PRIMARY KEY, code_panel VARCHAR(64),
            type VARCHAR(20), status VARCHAR(16), url_panel VARCHAR(2000), username_panel VARCHAR(200), password_panel VARCHAR(200),
            version_panel VARCHAR(60), conecton VARCHAR(100), proxies TEXT, inbounds TEXT, api_key VARCHAR(200))');
        $insert = $db->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
            version_panel,conecton,api_key) VALUES (?,'rebecca','active',?,?,'0','offconecton',?)");
        foreach (['alpha', 'beta'] as $name) {
            $insert->execute([$name, $argv[2], $name, 'fixture-' . $name]);
        }
        exit;
    }
    $snapshot = $db->query('SELECT d.tenant_id, d.customer_id, d.request_reference, d.operation_key, d.final_price,
        f.state, LOWER(HEX(i.id)) AS invoiceId
        FROM checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id = d.id
        JOIN checkout_seller_delivery f ON i.id = f.invoice_id ORDER BY d.tenant_id')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['invoices' => $snapshot,
        'payments' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn(),
        'botUpdates' => (int) $db->query('SELECT COUNT(*) FROM seller_bot_updates')->fetchColumn()], JSON_THROW_ON_ERROR);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$_SERVER['HTTPS'] = 'on';
putenv('FAOXIMA_SELLER_MINIAPP_URL=https://seller-fixture.example.test/app/seller.php');
$lab = getenv('YASB_SELLER_FIXTURE_PATH');
if (is_file($lab . '/channels.json')) {
    putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . file_get_contents($lab . '/channels.json'));
}
if ($path === '/api/seller-bot.php' || $path === '/api/checkout-draft.php') {
    if (!is_dir($lab . '/api')) {
        mkdir($lab . '/api', 0700);
        symlink($root . '/src', $lab . '/src');
    }
    file_put_contents($lab . '/config.php', <<<'PHP'
    <?php
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
    PHP);
    $file = $root . $path;
    if (!is_file($file)) {
        http_response_code(404);
        exit;
    }
    copy($file, $lab . $path);
    require $lab . $path;
    return true;
}
return false;
