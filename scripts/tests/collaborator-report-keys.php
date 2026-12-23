<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;

require dirname(__DIR__, 2) . '/src/Orders/Checkout/CheckoutChannels.php';

function loadChannels(array $config): array
{
    return CheckoutChannels::parse(json_encode($config, JSON_THROW_ON_ERROR));
}

function checkAccess(array $channel, ?string $key, bool $expected, string $scenario): void
{
    if (CheckoutChannels::acceptsReportKey($channel, $key) !== $expected) {
        throw new RuntimeException($scenario);
    }
}

function expectInvalid(array $config, string $scenario): void
{
    try {
        loadChannels($config);
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException($scenario);
}

$owner = str_repeat('a', 64);
$first = str_repeat('b', 64);
$second = str_repeat('c', 64);
$otherOwner = str_repeat('d', 64);
$base = ['webOnly' => true, 'offers' => ['sample' => ['target' => 'sample', 'finalPrice' => 100]]];
$config = [
    'main' => $base + ['sellerId' => 1, 'reportKey' => $owner],
    'other' => $base + ['sellerId' => 2, 'reportKey' => $otherOwner],
];
$channels = loadChannels($config);
checkAccess($channels['main'], $owner, true, 'Existing owner must retain access');
checkAccess($channels['main'], null, false, 'Missing credential must be denied');
checkAccess($channels['main'], '', false, 'Empty credential must be denied');

$config['main']['collaboratorReportKeys'] = ['first' => $first, 'second' => $second];
$channels = loadChannels($config);
checkAccess($channels['main'], $first, true, 'Active collaborator must have access');
checkAccess($channels['other'], $first, false, 'Collaborator must be scoped to the assigned store');

$invalid = $config;
$invalid['main']['collaboratorReportKeys']['third'] = $first;
expectInvalid($invalid, 'Two collaborators cannot share a credential');
$invalid = $config;
$invalid['other']['supportKey'] = $first;
expectInvalid($invalid, 'A collaborator credential cannot grant support access elsewhere');
expectInvalid(array_reverse($invalid, true), 'Collision detection must be independent of channel order');

unset($config['main']['collaboratorReportKeys']['first']);
$channels = loadChannels($config);
checkAccess($channels['main'], $first, false, 'Revoked collaborator must lose access');
checkAccess($channels['main'], $second, true, 'Second collaborator must retain access');
checkAccess($channels['main'], $owner, true, 'Owner must retain access after revocation');

echo "Collaborator report access checks passed.\n";
