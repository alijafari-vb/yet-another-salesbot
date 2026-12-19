<?php

declare(strict_types=1);

namespace Faoxima\Payments\Gateways\Rialit {
    function curl_init(): never
    {
        throw new \RuntimeException('The quota-blocked fixture must never contact a gateway.');
    }
}

namespace {
    use Faoxima\Payments\Gateways\Rialit\RateLimit;
    use Faoxima\Payments\Gateways\Rialit\WebhookQueue;

    define('REFACTORED_LEGACY_ROOT', sys_get_temp_dir() . '/yasb-rialit-test-' . bin2hex(random_bytes(8)));
    require dirname(__DIR__, 2) . '/src/bootstrap.php';

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $pdo = new PDO(
        getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
        getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("CREATE TABLE Payment_report (
        id INT PRIMARY KEY, id_order VARCHAR(64) NOT NULL UNIQUE, id_user VARCHAR(30), price INT,
        Payment_Method VARCHAR(20), payment_Status VARCHAR(30), rialit_token VARCHAR(64),
        rialit_created_at BIGINT, rialit_last_checked_at BIGINT NULL, rialit_local_state VARCHAR(32) NULL
    ) ENGINE=InnoDB");
    $pdo->exec('CREATE TABLE PaySetting (NamePay VARCHAR(64) PRIMARY KEY, ValuePay VARCHAR(64))');
    $pdo->exec("INSERT INTO PaySetting VALUES ('apirialit', 'test-fixture')");
    $pdo->exec("INSERT INTO Payment_report VALUES
        (1,'first','101',60000,'rialit','Unpaid','TokenA',UNIX_TIMESTAMP(),NULL,NULL),
        (2,'second','101',60000,'rialit','Unpaid','TokenB',UNIX_TIMESTAMP(),NULL,NULL)");

    $path = RateLimit::rateLimitStatePath();
    try {
        check(WebhookQueue::storeWebhookEvent($pdo, 'mismatch', 'payment.paid', 'UnexpectedToken', 'first', '{}')['ok'], 'Enqueue the mismatched token');
        check(WebhookQueue::storeWebhookEvent($pdo, 'first', 'payment.paid', 'TokenA', 'first', '{}')['ok'], 'Enqueue the first payment');
        check(WebhookQueue::storeWebhookEvent($pdo, 'second', 'payment.paid', 'TokenB', 'second', '{}')['ok'], 'Enqueue the second payment');
        $pdo->prepare("UPDATE rialit_webhook_event SET attempts = ?, state = 'retry' WHERE event_id = 'first'")
            ->execute([RIALIT_WEBHOOK_MAX_ATTEMPTS - 1]);
        $eligible = static fn (): array => $pdo->query("SELECT * FROM rialit_webhook_event WHERE event_id IN ('first','second') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $original = $eligible();

        RateLimit::rateLimitBlock('read', 60);
        $webhook = WebhookQueue::processWebhookEvents($pdo, [], 20);
        check($webhook['processed'] === 1 && $webhook['failed'] === 1 && ($webhook['deferred'] ?? 0) === 1,
            'The token mismatch is terminal and the worker stops at the first deferred verification');
        check($eligible() === $original, 'Throttling preserves both the near-exhausted event and the unvisited event');
        check($pdo->query("SELECT last_error FROM rialit_webhook_event WHERE event_id = 'mismatch'")->fetchColumn() === 'mismatch', 'The mismatch still records its failure');

        $poll = WebhookQueue::processPendingOrders($pdo, [], 20);
        check($poll['checked'] === 0 && ($poll['deferred'] ?? 0) === 1, 'A read quota stops polling');
        $pdo->exec("UPDATE Payment_report SET rialit_token = NULL WHERE id_order = 'first'");
        RateLimit::rateLimitBlock('send', 60);
        $poll = WebhookQueue::processPendingOrders($pdo, [], 20);
        check($poll['checked'] === 0 && ($poll['deferred'] ?? 0) === 1, 'A creation quota stops polling before the second payment');
        check((int) $pdo->query('SELECT COUNT(*) FROM Payment_report WHERE rialit_last_checked_at IS NOT NULL')->fetchColumn() === 0,
            'Payments remain eligible for polling after either quota is exhausted');
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
        rmdir(dirname($path));
        rmdir(dirname($path, 2));
        rmdir(REFACTORED_LEGACY_ROOT);
    }
    echo "Rialit webhook and poll quota regression passed.\n";
}
