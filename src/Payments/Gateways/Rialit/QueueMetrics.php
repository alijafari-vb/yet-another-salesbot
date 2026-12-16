<?php

declare(strict_types=1);

namespace Faoxima\Payments\Gateways\Rialit;

use DateTimeImmutable;
use RuntimeException;

final class QueueMetrics
{
    public static function publish(array $report, string $path): void
    {
        $observed = (new DateTimeImmutable($report['observed_at_utc']))->getTimestamp();
        $prefix = 'yasb_rialit_queue_';
        $lines = [
            "# HELP {$prefix}observed_at_seconds Unix timestamp of the last successful queue observation.",
            "# TYPE {$prefix}observed_at_seconds gauge",
            $prefix . 'observed_at_seconds ' . $observed,
            "# HELP {$prefix}attention Whether the last queue observation requires attention.",
            "# TYPE {$prefix}attention gauge",
            $prefix . 'attention ' . (int) ($report['status'] === 'attention'),
            "# HELP {$prefix}reason Active reason for the last observation to require attention.",
            "# TYPE {$prefix}reason gauge",
        ];
        foreach ($report['reasons'] as $reason) {
            $lines[] = $prefix . 'reason{reason="' . $reason . '"} 1';
        }
        $lines[] = "# HELP {$prefix}open_events Open webhook events by queue state.";
        $lines[] = "# TYPE {$prefix}open_events gauge";
        foreach ($report['open'] as $state => $stats) {
            $lines[] = $prefix . 'open_events{state="' . $state . '"} ' . $stats['events'];
        }
        $lines[] = "# HELP {$prefix}oldest_open_age_seconds Age of the oldest timestamped open event by queue state.";
        $lines[] = "# TYPE {$prefix}oldest_open_age_seconds gauge";
        foreach ($report['open'] as $state => $stats) {
            if ($stats['oldest_age_seconds'] !== null) {
                $lines[] = $prefix . 'oldest_open_age_seconds{state="' . $state . '"} ' . $stats['oldest_age_seconds'];
            }
        }
        $lines[] = "# HELP {$prefix}terminal_events_24h Webhook events completed or failed in the last 24 hours.";
        $lines[] = "# TYPE {$prefix}terminal_events_24h gauge";
        foreach (['completed', 'failed'] as $state) {
            $lines[] = $prefix . 'terminal_events_24h{state="' . $state . '"} ' . $report['terminal_last_24h'][$state];
        }
        $content = implode("\n", $lines) . "\n";

        $directory = realpath(dirname($path));
        if ($directory === false || !is_dir($directory)) {
            throw new RuntimeException('metrics_directory_unavailable');
        }
        $temporary = @tempnam($directory, '.rialit-');
        if ($temporary === false) {
            throw new RuntimeException('metrics_file_unavailable');
        }
        try {
            // The collector reads only .prom files. Publish a complete snapshot on the same filesystem.
            if (dirname($temporary) !== $directory || @file_put_contents($temporary, $content) !== strlen($content)
                || !@chmod($temporary, 0640) || !@rename($temporary, $directory . DIRECTORY_SEPARATOR . basename($path))) {
                throw new RuntimeException('metrics_publish_failed');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
