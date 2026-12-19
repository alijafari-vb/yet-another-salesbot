<?php

declare(strict_types=1);

namespace Faoxima\Services\Fulfillment {
    function sendmessage(...$args): array
    {
        ++$GLOBALS['notifications'];
        return ['ok' => true];
    }
}

namespace {
    use Faoxima\Payments\Gateways\Rialit\RateLimit;
    use Faoxima\Payments\Gateways\Rialit\WebhookQueue;

    if (PHP_SAPI !== 'cli' || !preg_match('/\Ayasb_load_[a-z0-9_]+\z/', (string) getenv('YASB_BENCH_SCHEMA'))) {
        throw new RuntimeException('Run on a disposable load-test database.');
    }
    define('RX_CRON_INIT_LOADED', true);
    require __DIR__ . '/config.php';
    require __DIR__ . '/src/bootstrap.php';
    if (!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]{1,5}/api/v1\z~', RIALIT_API_BASE_URL)) {
        throw new RuntimeException('Use the loopback gateway fixture.');
    }

    $notifications = 0;
    $setting = ['Channel_Report' => ''];
    $textbotlang = ['users' => ['stateus' => []]];
    $datatextbot = ['textafterpay' => '', 'textaftertext' => '', 'textmanual' => '', 'textselectlocation' => '', 'text_wgdashboard' => ''];
    if (($argv[1] ?? '') === 'block') {
        RateLimit::rateLimitBlock('read', 5);
    }
    $start = hrtime(true);
    $batch = WebhookQueue::processWebhookEvents($pdo, $setting, 20);
    echo json_encode(['batch' => $batch, 'worker_ms' => (hrtime(true) - $start) / 1e6,
        'notifications' => $notifications], JSON_THROW_ON_ERROR), PHP_EOL;
}
