<?php

declare(strict_types=1);

namespace Faoxima\Payments\Gateways\Rialit;

use Faoxima\Cron\Runtime\TaskState;
use Faoxima\Payments\Fulfillment\PaymentPolicy;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class QueueHealth
{
    public static function inspect(PDO $pdo, int $maxAgeSeconds, ?int $now = null): array
    {
        $now ??= time();
        $window = TaskState::rx_cron_catchup_seconds();
        $paymentWindow = PaymentPolicy::cronWindowSql('payment', $window, $now);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

        return Store::tx($pdo, static function (PDO $pdo) use ($now, $maxAgeSeconds, $window, $paymentWindow): array {
            $open = array_fill_keys(['ready', 'scheduled', 'outside_cron_window', 'unmatched_payment', 'missing_reference'],
                ['events' => 0, 'oldest_age_seconds' => null, 'invalid_received_at' => 0]);
            $statement = $pdo->prepare("SELECT bucket, COUNT(*) AS events,
                    MIN(CASE WHEN received_at BETWEEN 1 AND :oldest_now THEN received_at END) AS oldest,
                    SUM(CASE WHEN received_at < 1 OR received_at > :invalid_now THEN 1 ELSE 0 END) AS invalid_received_at
                FROM (
                    SELECT queued.received_at, CASE
                        WHEN queued.order_id IS NULL OR TRIM(queued.order_id) = '' OR queued.token IS NULL OR TRIM(queued.token) = ''
                            THEN 'missing_reference'
                        WHEN EXISTS (SELECT 1 FROM Payment_report payment WHERE payment.id_order = queued.order_id
                                AND payment.Payment_Method = 'rialit' AND $paymentWindow)
                            THEN CASE WHEN queued.next_attempt_at <= :due_now THEN 'ready' ELSE 'scheduled' END
                        WHEN EXISTS (SELECT 1 FROM Payment_report payment WHERE payment.id_order = queued.order_id
                                AND payment.Payment_Method = 'rialit') THEN 'outside_cron_window'
                        ELSE 'unmatched_payment'
                    END AS bucket
                    FROM rialit_webhook_event queued WHERE queued.state IN ('pending', 'retry')
                ) AS classified GROUP BY bucket");
            $statement->execute(['oldest_now' => $now, 'invalid_now' => $now, 'due_now' => $now]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $open[$row['bucket']] = [
                    'events' => (int) $row['events'],
                    'oldest_age_seconds' => $row['oldest'] !== null ? $now - (int) $row['oldest'] : null,
                    'invalid_received_at' => (int) $row['invalid_received_at'],
                ];
            }

            $terminal = ['completed' => 0, 'failed' => 0, 'max_completed_event_age_seconds' => null];
            $statement = $pdo->prepare("SELECT state, COUNT(*) AS events,
                    MAX(CASE WHEN received_at BETWEEN 1 AND processed_at THEN processed_at - received_at END) AS max_age
                FROM rialit_webhook_event WHERE state IN ('completed', 'failed') AND processed_at BETWEEN ? AND ?
                GROUP BY state");
            $statement->execute([$now - 86400, $now]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $terminal[$row['state']] = (int) $row['events'];
                if ($row['state'] === 'completed' && $row['max_age'] !== null) {
                    $terminal['max_completed_event_age_seconds'] = (int) $row['max_age'];
                }
            }

            $reasons = array_keys(array_filter([
                'ready_age' => ($open['ready']['oldest_age_seconds'] ?? 0) >= $maxAgeSeconds,
                'unmatched_payment_age' => ($open['unmatched_payment']['oldest_age_seconds'] ?? 0) >= $maxAgeSeconds,
                'outside_cron_window' => $open['outside_cron_window']['events'] > 0,
                'missing_reference' => $open['missing_reference']['events'] > 0,
                'invalid_received_at' => array_sum(array_column($open, 'invalid_received_at')) > 0,
                'recent_failure' => $terminal['failed'] > 0,
            ]));

            return [
                'format' => 1,
                'observed_at_utc' => gmdate(DATE_ATOM, $now),
                'cron_window_seconds' => $window,
                'max_age_seconds' => $maxAgeSeconds,
                'status' => $reasons === [] ? 'ok' : 'attention',
                'reasons' => $reasons,
                'open' => $open,
                'terminal_last_24h' => $terminal,
            ];
        });
    }
}
