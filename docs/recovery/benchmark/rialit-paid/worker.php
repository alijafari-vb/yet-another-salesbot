<?php
namespace Faoxima\Services\Fulfillment {
    function sendmessage(...$args): array {
        $GLOBALS['benchmarkMessages'][] = $args[0];
        return ['ok' => true];
    }
}
namespace {
    use Faoxima\Payments\Gateways\Rialit\WebhookQueue;

    require __DIR__ . '/config.php';
    require __DIR__ . '/src/bootstrap.php';
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'yasb_bench_rialit_paid') {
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
        usleep(450000); // Two status requests per sample; stay within the default five reads per second.
    }
}
