<?php
namespace Faoxima\Services\Fulfillment {
    function sendmessage(...$args): array {
        $GLOBALS['benchmarkMessages'][] = $args[0];
        return ['ok' => true];
    }
}
namespace {
    use Faoxima\Payments\Gateways\Rialit\RateLimit;
    use Faoxima\Payments\Gateways\Rialit\WebhookQueue;

    require __DIR__ . '/config.php';
    require __DIR__ . '/src/bootstrap.php';
    $mode = $argv[1] ?? '';
    $database = $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database !== 'yasb_bench_rialit_paid'
        && !($mode === '--operational-recovery' && $database === 'yasb_bench_rialit_paid_restored')) {
        throw new RuntimeException('Run on the isolated benchmark database');
    }
    if (!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]{1,5}/api/v1\z~D', RIALIT_API_BASE_URL)) {
        throw new RuntimeException('Run with a loopback gateway fixture');
    }
    $ingressUrl = 'http://127.0.0.1:' . (int) getenv('YASB_BENCH_INGRESS_PORT') . '/payment/rialit.php';
    $benchmarkMessages = [];
    $setting = ['Channel_Report' => ''];
    $textbotlang = ['users' => ['stateus' => []]];
    $datatextbot = ['textafterpay' => '', 'textaftertext' => '', 'textmanual' => '', 'textselectlocation' => '', 'text_wgdashboard' => ''];
    if (in_array($mode, ['--incident-recovery', '--operational-recovery'], true)) {
        $limit = $mode === '--incident-recovery' ? 1 : 20;
        $worker = WebhookQueue::processWebhookEvents($pdo, $setting, $limit);
        $repeat = WebhookQueue::processWebhookEvents($pdo, $setting, $limit);
        echo json_encode(['worker' => $worker, 'replay' => $repeat, 'notifications' => count($benchmarkMessages)],
            JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }
    $counter = static fn (): int => array_sum(array_column($pdo->query("SHOW SESSION STATUS WHERE Variable_name IN
        ('Com_select','Com_insert','Com_update','Com_delete','Com_replace')")->fetchAll(PDO::FETCH_NUM), 1));
    $sample = static function (callable $call) use ($counter): array {
        $before = $counter();
        $start = hrtime(true);
        $result = $call();
        return ['ms' => (hrtime(true)-$start)/1e6, 'sql' => $counter()-$before, 'result' => $result];
    };
    $ingress = static function (array $event) use ($ingressUrl): array {
        $http = curl_init($ingressUrl);
        curl_setopt_array($http, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($event, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        $start = hrtime(true);
        $result = curl_exec($http);
        $elapsed = (hrtime(true)-$start)/1e6;
        $status = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
        if ($status !== 200 || trim((string) $result) !== 'ok') {
            throw new RuntimeException("Unexpected HTTP {$status} " . substr((string) $result, 0, 100));
        }
        return ['ms' => $elapsed, 'sql' => (int) file_get_contents(getenv('YASB_BENCH_INGRESS_COUNTER'))];
    };
    $query = $pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,id_invoice,rialit_token,rialit_payer_id)
        VALUES ('101',?,?,60000,'rialit','Unpaid','wallet',?,101)");
    if (($argv[1] ?? '') === '--backlog') {
        $enqueue = static function (int $number) use ($query, $ingress): void {
            $order = 'bench-order-' . $number;
            $token = 'Fixture' . $number;
            $query->execute([$order, time(), $token]);
            $ingress(['event_id' => 'event-' . $number, 'type' => 'payment.paid', 'data' => ['id' => $token, 'order_id' => $order]]);
        };
        for ($number = 1; $number <= 20; ++$number) {
            $enqueue($number);
        }
        $batch = $sample(fn () => WebhookQueue::processWebhookEvents($pdo, $setting, 20));
        $ledger = $pdo->query('SELECT COUNT(*) AS credits, COUNT(DISTINCT id_order) AS distinct_orders, SUM(amount) AS total FROM wallet_ledger')->fetch(PDO::FETCH_ASSOC);
        $balance = (int) $pdo->query("SELECT Balance FROM user WHERE id = '101'")->fetchColumn();
        $eventAttempts = (int) $pdo->query('SELECT SUM(attempts) FROM rialit_webhook_event')->fetchColumn();
        $notifications = count($benchmarkMessages);
        echo json_encode(compact('batch', 'ledger', 'balance', 'eventAttempts', 'notifications'), JSON_THROW_ON_ERROR), PHP_EOL;
        if ($batch['result']['completed'] !== 20 || $eventAttempts !== 0 || (int) $ledger['credits'] !== 20
            || (int) $ledger['distinct_orders'] !== 20 || (int) $ledger['total'] !== 1200000 || $balance !== 1200000 || $notifications !== 20) {
            throw new RuntimeException('An immediately eligible batch must settle each payment once without spending attempts on quota waits');
        }

        $enqueue(21);
        $enqueue(22);
        $pdo->exec("UPDATE rialit_webhook_event SET attempts = 11, state = 'retry' WHERE event_id = 'event-21'");
        $pdo->exec("UPDATE Payment_report SET rialit_created_at = UNIX_TIMESTAMP() WHERE id_order IN ('bench-order-21','bench-order-22')");
        $openEvents = static fn (): array => $pdo->query("SELECT * FROM rialit_webhook_event WHERE event_id IN ('event-21','event-22') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $before = $openEvents();
        RateLimit::rateLimitBlock('read', 60);
        $blockedWebhook = $sample(fn () => WebhookQueue::processWebhookEvents($pdo, $setting, 20));
        $blockedPoll = $sample(fn () => WebhookQueue::processPendingOrders($pdo, $setting, 20));
        $stamped = (int) $pdo->query("SELECT COUNT(*) FROM Payment_report WHERE rialit_last_checked_at IS NOT NULL AND id_order IN ('bench-order-21','bench-order-22')")->fetchColumn();
        echo json_encode(compact('blockedWebhook', 'blockedPoll', 'stamped'), JSON_THROW_ON_ERROR), PHP_EOL;
        if ($blockedWebhook['result']['deferred'] !== 1 || $blockedWebhook['result']['processed'] !== 0
            || $blockedPoll['result']['deferred'] !== 1 || $blockedPoll['result']['checked'] !== 0
            || $before !== $openEvents() || $stamped !== 0 || count($benchmarkMessages) !== 20) {
            throw new RuntimeException('A persistent quota block must preserve queue state, attempt counts and poll eligibility');
        }
        return;
    }
    for ($i = 0; $i <= (int) ($argv[1] ?? 0); ++$i) {
        $order = 'bench-order-' . $i;
        $token = 'Fixture' . $i;
        $query->execute([$order, time(), $token]);
        $event = ['event_id' => 'event-' . $i, 'type' => 'payment.paid', 'data' => ['id' => $token, 'order_id' => $order]];
        $accept = $ingress($event);
        $replay = $ingress($event);
        $worker = $sample(fn () => WebhookQueue::processWebhookEvents($pdo, $setting, 1));
        $workerRepeat = $sample(fn () => WebhookQueue::processWebhookEvents($pdo, $setting, 1));
        foreach ([[1, $worker], [0, $workerRepeat]] as [$expected, $run]) {
            if ($run['result']['completed'] !== $expected || $run['result']['retry'] !== 0 || $run['result']['failed'] !== 0) {
                throw new RuntimeException('Unexpected worker result: ' . json_encode($run));
            }
        }
        // Exercise a different event ID for a payment already fulfilled.
        $event['event_id'] = 'duplicate-payment-' . $i;
        $ingress($event);
        $reverify = $sample(fn () => WebhookQueue::processWebhookEvents($pdo, $setting, 1));
        if ($reverify['result']['completed'] !== 1 || $reverify['result']['retry'] !== 0 || $reverify['result']['failed'] !== 0) {
            throw new RuntimeException('Unexpected second verification: ' . json_encode($reverify));
        }
        $queryBalance = $pdo->query("SELECT Balance FROM user WHERE id = '101'")->fetchColumn();
        $credits = $pdo->prepare('SELECT amount FROM wallet_ledger WHERE id_order = ?');
        $credits->execute([$order]);
        $stored = $pdo->prepare("SELECT e.event_id, e.state, f.state AS fulfillment_state, p.payment_Status, p.direct_payment_done
            FROM rialit_webhook_event e JOIN Payment_report p ON p.id_order = e.order_id
            JOIN payment_fulfillment f ON f.payment_report_id = p.id AND f.id_order = p.id_order WHERE e.order_id = ? ORDER BY e.id");
        $stored->execute([$order]);
        $rows = $stored->fetchAll(PDO::FETCH_ASSOC);
        if ((int) $queryBalance !== ($i + 1) * 60000 || $credits->fetchAll(PDO::FETCH_COLUMN) !== [60000]
            || count($rows) !== 2 || $rows[0]['event_id'] !== 'event-' . $i || $rows[1]['event_id'] !== 'duplicate-payment-' . $i
            || $rows[0]['state'] !== 'completed' || $rows[1]['state'] !== 'completed' || $rows[0]['fulfillment_state'] !== 'completed'
            || $rows[0]['payment_Status'] !== 'paid' || (int) $rows[0]['direct_payment_done'] !== 1
            || count($benchmarkMessages) !== $i + 1) {
            throw new RuntimeException('Wallet, notification, event or payment replay invariant failed for ' . $order);
        }
        if ($i > 0) {
            echo json_encode(compact('accept', 'replay', 'worker', 'workerRepeat', 'reverify'), JSON_THROW_ON_ERROR), PHP_EOL;
        }
        usleep(550000); // Two nearby status reads per sample. Three samples must span over one second.
    }
}
