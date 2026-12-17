<?php

declare(strict_types=1);

namespace Faoxima\Payments\Gateways\Rialit {
    function curl_init(): \stdClass { return new \stdClass(); }
    function curl_setopt_array(\stdClass $handle, array $options): void { $handle->url = $options[CURLOPT_URL]; }
    function curl_exec(\stdClass $handle): string { return ($GLOBALS['testRialitResponse'])($handle->url); }
    function curl_errno(\stdClass $handle): int { return 0; }
    function curl_error(\stdClass $handle): string { return ''; }
    function curl_getinfo(\stdClass $handle, int $option): int { return 200; }
    function curl_close(\stdClass $handle): void {}
}

namespace {
    use Faoxima\Payments\Gateways\Rialit\RateLimit;
    use Faoxima\Payments\Gateways\Rialit\WebhookQueue;

    define('REFACTORED_LEGACY_ROOT', sys_get_temp_dir() . '/yasb-rialit-binding-' . bin2hex(random_bytes(8)));
    require dirname(__DIR__, 2) . '/src/bootstrap.php';
    restore_exception_handler();

    function verify(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $connection = [getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]];
    $pdo = new PDO(...$connection);
    $writer = new PDO(...$connection);
    $pdo->exec("CREATE TABLE Payment_report (
        id INT UNSIGNED PRIMARY KEY, id_order VARCHAR(64) NOT NULL, id_user VARCHAR(30), price INT NOT NULL DEFAULT 60000,
        Payment_Method VARCHAR(20) NOT NULL DEFAULT 'rialit', payment_Status VARCHAR(30) NOT NULL DEFAULT 'Unpaid',
        rialit_token VARCHAR(64), rialit_status VARCHAR(30), rialit_payer_amount INT, rialit_payer_fee INT,
        rialit_last_checked_at INT, rialit_local_state VARCHAR(32), INDEX (id_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec('CREATE TABLE PaySetting (NamePay VARCHAR(64) PRIMARY KEY, ValuePay VARCHAR(64))');
    $pdo->exec("INSERT INTO PaySetting VALUES ('apirialit', 'fixture-only')");
    $pdo->exec(WebhookQueue::webhookTableDdl());
    $cleanColumns = $pdo->query('SHOW FULL COLUMNS FROM rialit_webhook_event')->fetchAll(PDO::FETCH_ASSOC);
    $pdo->exec('ALTER TABLE rialit_webhook_event DROP COLUMN payment_report_id, DROP COLUMN payment_owner_id');
    $pdo->exec("INSERT INTO rialit_webhook_event (event_id, event_type, order_id, token, payload) VALUES
        ('legacy', 'payment.expired', 'legacy-order', 'LegacyToken', '{}')");
    $pdo->exec("INSERT INTO Payment_report (id, id_order, id_user, rialit_token, Payment_Method) VALUES
        (1,'legacy-order','101','LegacyToken','rialit'), (2,'replaced-order','101','ReplaceToken','rialit'),
        (3,'duplicate-order','101','DuplicateToken','rialit'), (4,'duplicate-order','202',NULL,'other'),
        (5,'changed-order','101','ChangedToken','rialit'), (6,'in-flight-order','101','FlightToken','rialit')");

    $queue = static function (string $event) use ($pdo): array {
        $read = $pdo->prepare('SELECT * FROM rialit_webhook_event WHERE event_id = ?');
        $read->execute([$event]);
        return $read->fetch(PDO::FETCH_ASSOC);
    };
    $enqueue = static fn (string $event, string $order, string $token): array =>
        WebhookQueue::storeWebhookEvent($pdo, $event, 'payment.expired', $token, $order, '{}');
    $calls = [];
    $GLOBALS['testRialitResponse'] = static function (string $url) use (&$calls, $writer): string {
        $token = basename($url);
        $calls[] = $token;
        if ($token === 'FlightToken') {
            $writer->exec("UPDATE Payment_report SET id_user = '202' WHERE id = 6");
        }
        $order = ['LegacyToken' => 'legacy-order', 'FlightToken' => 'in-flight-order', 'LateToken' => 'late-order'][$token]
            ?? throw new RuntimeException('Unexpected gateway call');
        return json_encode(['token' => $token, 'order_id' => $order, 'payer_id' => 101, 'amount' => 60000, 'status' => 'expired'], JSON_THROW_ON_ERROR);
    };

    try {
        verify($enqueue('replaced', 'replaced-order', 'ReplaceToken')['ok'], 'Enqueue and upgrade the existing queue');
        verify($pdo->query('SHOW FULL COLUMNS FROM rialit_webhook_event')->fetchAll(PDO::FETCH_ASSOC) === $cleanColumns,
            'Clean install and upgrade produce the same queue column catalog');
        $firstDelivery = $queue('replaced');
        verify((int) $firstDelivery['payment_report_id'] === 2 && $firstDelivery['payment_owner_id'] === '101', 'Bind from the local order at ingress');
        verify($enqueue('replaced', 'legacy-order', 'LegacyToken')['duplicate'] && $queue('replaced') === $firstDelivery, 'Replay preserves the original reference and binding');
        verify($enqueue('duplicate', 'duplicate-order', 'DuplicateToken')['ok'] && $queue('duplicate')['payment_report_id'] === null, 'A duplicate reference stays unbound across payment methods');
        verify($enqueue('changed', 'changed-order', 'ChangedToken')['ok'], 'Enqueue owner-change fixture');
        verify($enqueue('flight', 'in-flight-order', 'FlightToken')['ok'], 'Enqueue in-flight change fixture');
        verify($enqueue('late', 'late-order', 'LateToken')['ok'] && $queue('late')['payment_report_id'] === null, 'Accept early delivery while its local order is absent');
        $pdo->exec('DELETE FROM Payment_report WHERE id = 2');
        $pdo->exec("INSERT INTO Payment_report (id, id_order, id_user, rialit_token) VALUES (7,'replaced-order','101','ReplaceToken')");
        $pdo->exec("UPDATE Payment_report SET id_user = '202' WHERE id = 5");

        $result = WebhookQueue::processWebhookEvents($pdo, []);
        verify($result['completed'] === 1 && $result['failed'] === 4, 'Only the legacy event with consistent ownership completes');
        verify($queue('legacy')['state'] === 'completed' && (int) $queue('legacy')['payment_report_id'] === 1, 'Resolve and persist the existing legacy event during processing');
        verify($queue('replaced')['last_error'] === 'webhook_order_changed' && $queue('changed')['last_error'] === 'webhook_order_changed', 'Row replacement and owner change both stop verification');
        verify($queue('duplicate')['last_error'] === 'webhook_order_unresolved' && $queue('flight')['last_error'] === 'webhook_order_changed', 'Reject ambiguity and recheck ownership after the gateway call');
        verify($calls === ['LegacyToken', 'FlightToken'], 'Only the two initially consistent orders reach the simulated gateway');
        verify($queue('late')['state'] === 'pending' && (int) $queue('late')['attempts'] === 0, 'Early delivery retains its retry budget');
        $pdo->exec("INSERT INTO Payment_report (id, id_order, id_user, rialit_token) VALUES (8,'late-order','101','LateToken')");
        verify(WebhookQueue::processWebhookEvents($pdo, [])['completed'] === 1 && $queue('late')['state'] === 'completed'
            && (int) $queue('late')['payment_report_id'] === 8, 'Process early delivery once the unique local order exists');
        verify($pdo->query("SELECT id_order FROM Payment_report WHERE payment_Status = 'expire' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)
            === ['legacy-order', 'late-order'], 'Only the consistently bound orders receive payment status writes');
    } finally {
        $path = RateLimit::rateLimitStatePath();
        if (is_file($path)) {
            unlink($path);
            rmdir(dirname($path));
            rmdir(dirname($path, 2));
            rmdir(REFACTORED_LEGACY_ROOT);
        }
    }

    echo "Rialit webhook order binding, legacy upgrade, replay, and ownership checks passed.\n";
}
