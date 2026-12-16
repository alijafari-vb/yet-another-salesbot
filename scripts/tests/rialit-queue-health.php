<?php

declare(strict_types=1);

use Faoxima\Payments\Gateways\Rialit\QueueHealth;
use Faoxima\Payments\Gateways\Rialit\WebhookQueue;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class QueueHealthConnection extends PDO
{
    public ?Closure $beforeTerminalRead = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeTerminalRead !== null && str_contains($query, 'GROUP BY state')) {
            ($this->beforeTerminalRead)();
        }
        return parent::prepare($query, $options);
    }
}

$connection = [getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]];
$pdo = new QueueHealthConnection(...$connection);
$pdo->exec('CREATE TABLE Payment_report (
    id_order VARCHAR(64) NOT NULL, Payment_Method VARCHAR(20) NOT NULL, `time` VARCHAR(24), INDEX (id_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$pdo->exec(WebhookQueue::webhookTableDdl());
$now = 1800000000;
verify(QueueHealth::inspect($pdo, 300, $now)['status'] === 'ok', 'An empty queue is healthy');

$payment = $pdo->prepare('INSERT INTO Payment_report VALUES (?, ?, ?)');
$persianTime = (new DateTimeImmutable('@' . ($now - 900)))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i:s');
$payment->execute(['private-order-scheduled', 'rialit', $persianTime]);
$payment->execute(['private-order-current', 'rialit', $now - 901]);
$payment->execute(['private-order-current', 'rialit', $now - 900]);
$payment->execute(['private-order-other', 'other', $now - 120]);
$payment->execute(['private-order-outside', 'rialit', $now - 3601]);
$payment->execute(['private-order-boundary', 'rialit', $now - 3600]);

$event = $pdo->prepare("INSERT INTO rialit_webhook_event (event_id,order_id,token,payload,state,received_at,next_attempt_at,processed_at,last_error)
    VALUES (?,?,?,'private-payload',?,?,?,?,'private-provider-error')");
$event->execute(['private-event-current', 'private-order-current', 'private-token', 'pending', $now - 300, $now, null]);
$event->execute(['private-event-scheduled', 'private-order-scheduled', 'private-token', 'retry', $now - 700, $now + 1, null]);
$event->execute(['private-event-other', 'private-order-other', 'private-token', 'pending', $now - 301, $now, null]);
$event->execute(['private-event-outside', 'private-order-outside', 'private-token', 'pending', $now - 60, $now, null]);
$event->execute(['private-event-boundary', 'private-order-boundary', 'private-token', 'pending', $now - 10, $now, null]);
$event->execute(['private-event-no-ref', null, null, 'pending', 0, $now, null]);
$event->execute(['private-event-completed', 'private-order-current', 'private-token', 'completed', $now - 120, $now, $now - 30]);
$event->execute(['private-event-old-failure', 'private-order-current', 'private-token', 'failed', $now - 86460, $now, $now - 86401]);

$writer = new PDO(...$connection);
$pdo->beforeTerminalRead = static function () use ($writer, $now): void {
    $finalize = $writer->prepare("UPDATE rialit_webhook_event SET state = 'failed', processed_at = ? WHERE event_id = 'private-event-current'");
    $finalize->execute([$now]);
};
$incident = QueueHealth::inspect($pdo, 300, $now);
$pdo->beforeTerminalRead = null;
verify($incident['open']['ready'] === ['events' => 2, 'oldest_age_seconds' => 300, 'invalid_received_at' => 0],
    'Ready counts once per event across duplicate payment rows and includes the cron window boundary');
verify($incident['open']['scheduled']['events'] === 1 && $incident['open']['unmatched_payment']['events'] === 1
    && $incident['open']['outside_cron_window']['events'] === 1 && $incident['open']['missing_reference']['events'] === 1,
    'Scheduled retries, mismatched gateways, out-of-window orders and malformed references remain distinguishable');
verify($incident['terminal_last_24h'] === ['completed' => 1, 'failed' => 0, 'max_completed_event_age_seconds' => 90],
    'Terminal counts share the snapshot with the open-event counts and exclude yesterday’s expired failure');
verify($incident['status'] === 'attention' && $incident['reasons'] === [
    'ready_age', 'unmatched_payment_age', 'outside_cron_window', 'missing_reference', 'invalid_received_at',
], 'Incident reasons identify which conditions reached the alert threshold');
verify(!str_contains(json_encode($incident, JSON_THROW_ON_ERROR), 'private-'), 'Shared output contains no event, order, token, payload or provider error');

$next = QueueHealth::inspect($pdo, 300, $now);
verify($next['open']['ready']['events'] === 1 && $next['terminal_last_24h']['failed'] === 1
    && in_array('recent_failure', $next['reasons'], true), 'The following observation sees the concurrent terminal transition');
$pdo->exec("DELETE FROM rialit_webhook_event WHERE event_id NOT IN ('private-event-boundary', 'private-event-scheduled', 'private-event-completed')");
verify(QueueHealth::inspect($pdo, 300, $now)['status'] === 'ok', 'A young ready event and deliberately scheduled retry do not trigger alerts');

echo "Rialit queue health, incident threshold, privacy and snapshot regressions passed.\n";
