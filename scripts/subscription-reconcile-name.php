<?php

declare(strict_types=1);

use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Subscriptions\SubscriptionIdentity;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 5) {
    fwrite(STDERR, "Usage: php scripts/subscription-reconcile-name.php <invoice> <owner> <old-name> <observed-name>\n");
    exit(2);
}
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/config.php';
try {
    SubscriptionIdentity::reconcileName($pdo, new ManagePanel(), ...array_slice($argv, 1));
    echo "Verified subscription name synchronized.\n";
} catch (Throwable $failure) {
    fwrite(STDERR, "Name reconciliation incomplete. Check the subscription, panel identity and pending operations.\n");
    exit(1);
}
