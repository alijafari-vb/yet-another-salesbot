<?php

declare(strict_types=1);

use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Subscriptions\SubscriptionIdentity;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 5) {
    fwrite(STDERR, "Usage: php scripts/subscription-rename.php <invoice> <owner> <old-name> <new-name>\n");
    exit(2);
}
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/config.php';

$result = SubscriptionIdentity::rename($pdo, new ManagePanel(), $argv[1], $argv[2], $argv[3], $argv[4]);
if (!empty($result['ok'])) {
    echo ($result['status'] === 'already_renamed' ? 'Already renamed.' : 'Subscription rename verified.') . "\n";
    exit(0);
}
fwrite(STDERR, 'Rename incomplete [' . ($result['code'] ?? 'unknown') . ']. ' . ($result['message'] ?? '') . "\n");
if (($result['status'] ?? '') === 'review_required') {
    fwrite(STDERR, "No second rename was sent. Verify the provider identity by ID, then reconcile with scripts/subscription-reconcile-name.php.\n");
}
exit(1);
