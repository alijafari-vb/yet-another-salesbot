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
            "# TYPE {$prefix}observed_at_seconds gauge",
            $prefix . 'observed_at_seconds ' . $observed,
            "# TYPE {$prefix}attention gauge",
            $prefix . 'attention ' . (int) ($report['status'] === 'attention'),
            "# TYPE {$prefix}reason gauge",
        ];
        foreach ($report['reasons'] as $reason) {
            $lines[] = $prefix . 'reason{reason="' . $reason . '"} 1';
        }
        $lines[] = "# TYPE {$prefix}open_events gauge";
        foreach ($report['open'] as $state => $stats) {
            $lines[] = $prefix . 'open_events{state="' . $state . '"} ' . $stats['events'];
        }
        $lines[] = "# TYPE {$prefix}oldest_open_age_seconds gauge";
        foreach ($report['open'] as $state => $stats) {
            if ($stats['oldest_age_seconds'] !== null) {
                $lines[] = $prefix . 'oldest_open_age_seconds{state="' . $state . '"} ' . $stats['oldest_age_seconds'];
            }
        }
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
