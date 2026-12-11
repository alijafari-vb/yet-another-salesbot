<?php

declare(strict_types=1);

use Faoxima\Core\Storefront\LocalPublicationSnapshot;
use Faoxima\Core\Storefront\PublicStoreMetadata;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function previewCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function previewReject(string $data, string $case): void
{
    try {
        LocalPublicationSnapshot::fromJson($data);
    } catch (JsonException | InvalidArgumentException | OverflowException) {
        return;
    }
    throw new RuntimeException('Unexpected acceptance of ' . $case);
}

function previewJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function previewRequest(string $url, string $method = 'GET', array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true,
        'follow_location' => 0, 'timeout' => 2,
    ]]);
    $response = @file_get_contents($url, false, $context);
    $lines = $http_response_header ?? [];
    $found = [];
    foreach ($lines as $line) {
        [$key, $value] = array_pad(explode(':', $line, 2), 2, null);
        if ($value !== null) $found[strtolower($key)] = trim($value);
    }
    return [(int) explode(' ', $lines[0] ?? 'HTTP/1.1 0')[1], $response, $found];
}

function previewServer(string $temporary, array $environment, string $address = '127.0.0.1'): array
{
    $probe = stream_socket_server('tcp://' . $address . ':0');
    previewCheck(is_resource($probe), 'Could not reserve a disposable loopback port');
    $listener = stream_socket_get_name($probe, false);
    fclose($probe);
    $process = proc_open([PHP_BINARY, '-S', $listener, '-t', $temporary, dirname(__DIR__) . '/storefront-preview.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $temporary . '/server.log', 'a'], 2 => ['file', $temporary . '/server.log', 'a']],
        $pipes, $temporary, $environment + getenv());
    previewCheck(is_resource($process), 'Could not start the disposable preview');
    $origin = 'http://' . $listener;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (previewRequest($origin . '/ready')[0] > 0) return [$process, $origin];
        usleep(100000);
    }
    proc_terminate($process);
    proc_close($process);
    throw new RuntimeException('The local preview did not start');
}

$json = file_get_contents(__DIR__ . '/fixtures/exp-036-publication.json');
$snapshot = LocalPublicationSnapshot::fromJson($json);
$fa = $snapshot->lookup('sepidar-stage');
$en = $snapshot->lookup('juniper-stage');
$neutral = ['metadata' => PublicStoreMetadata::unavailable(), 'offers' => null];
previewCheck($fa['metadata']['store']['direction'] === 'rtl' && $en['metadata']['store']['direction'] === 'ltr', 'Expected both public stores');
previewCheck($fa['offers']['items'][2]['price']['amount_minor'] === '9223372036854775807'
    && $en['offers']['items'][2]['price']['amount_minor'] === '9007199254740993', 'Exact canonical Money strings must survive publication');
previewCheck(!str_contains(previewJson([$fa, $en]), 'fixture-private'), 'Scope, binding and local offer IDs must stay private');
foreach (['unknown', 'inactive-stage', 'SEPIDAR-stage', 'fixture-private-local-1', 'sepidar-stage/', 123, null, []] as $reference) {
    previewCheck($snapshot->lookup($reference) === $neutral, 'Unpublished references must share one neutral projection');
}

$rejections = [
    'purpose' => static fn ($value) => $value->purpose = 'live',
    'version' => static fn ($value) => $value->schema_version = '1',
    'object instead of list' => static fn ($value) => $value->publications = new stdClass(),
    'more than 16 declarations' => static fn ($value) => $value->publications = array_fill(0, 17, $value->publications[0]),
    'duplicate reference' => static function ($value) {
        $entry = $value->publications[2];
        $entry->reference = $value->publications[1]->reference;
    },
    'duplicate scope' => static fn ($value) => $value->publications[2]->scope = $value->publications[0]->scope,
    'untrusted state' => static fn ($value) => $value->publications[2]->state = 'open',
    'cross-tenant offers with the same store-local ID' => static fn ($value) => $value->publications[0]->offers->scope = $value->publications[1]->scope,
    'mismatched references' => static fn ($value) => $value->publications[0]->offers->reference = 'juniper-stage',
    'mismatched brand revision' => static fn ($value) => $value->publications[0]->offers->brand_revision = 'sepidar-r3',
    'mismatched binding revision' => static fn ($value) => $value->publications[0]->offers->binding_revision = 'stale-binding',
    'malformed metadata' => static fn ($value) => $value->publications[0]->metadata->direction = 'ltr',
    'disabled metadata' => static fn ($value) => $value->publications[2]->metadata = $value->publications[0]->metadata,
    'unexpected private field' => static fn ($value) => $value->publications[0]->offers->secret = 'fixture-private-extra',
    'duplicate offer identity' => static fn ($value) => $value->publications[0]->offers->items[] = $value->publications[0]->offers->items[0],
    'more than 24 offers' => static fn ($value) => $value->publications[0]->offers->items = array_fill(0, 25, $value->publications[0]->offers->items[0]),
    'excessive text bytes' => static fn ($value) => $value->publications[0]->offers->items[0]->name = str_repeat('آ', 129),
    'markup' => static fn ($value) => $value->publications[0]->offers->items[0]->details = '<b>sample</b>',
    'URL' => static fn ($value) => $value->publications[0]->offers->items[0]->details = 'https://fixture.invalid',
    'invalid amount format' => static fn ($value) => $value->publications[0]->offers->items[0]->price->amount_minor = 1250000,
    'above canonical bound' => static fn ($value) => $value->publications[0]->offers->items[0]->price->amount_minor = '9223372036854775808',
    'non-canonical currency' => static fn ($value) => $value->publications[0]->offers->items[0]->price->currency = 'IRT',
];
foreach ($rejections as $case => $mutate) {
    $value = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
    $mutate($value);
    previewReject(previewJson($value), $case);
}
previewReject('{broken', 'malformed JSON');
previewReject(str_pad($json, LocalPublicationSnapshot::MAX_BYTES + 1), 'oversized body');
previewCheck(LocalPublicationSnapshot::fromJson(str_pad($json, LocalPublicationSnapshot::MAX_BYTES))->lookup('sepidar-stage') === $fa,
    'An exact maximum-size file remains valid');
$bound = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
$bound->publications[0]->offers->items[0]->name = str_repeat('آ', 128);
$bound->publications[0]->offers->items[0]->price->amount_minor = '-9223372036854775807';
$bound->publications[0]->offers->items[1]->price->amount_minor = '0';
for ($index = 3; $index < 24; $index++) {
    $offer = clone $bound->publications[0]->offers->items[0];
    $offer->local_id = 'fixture-private-bound-' . $index;
    $bound->publications[0]->offers->items[] = $offer;
}
for ($index = 3; $index < 16; $index++) {
    $entry = clone $bound->publications[2];
    $entry->scope = clone $entry->scope;
    $entry->scope->store_id = 'fixture-private-disabled-' . $index;
    $entry->reference = 'disabled-' . $index;
    $bound->publications[] = $entry;
}
$bounded = LocalPublicationSnapshot::fromJson(previewJson($bound))->lookup('sepidar-stage')['offers']['items'];
previewCheck(count($bounded) === 24 && $bounded[0]['price']['amount_minor'] === '-9223372036854775807'
    && $bounded[1]['price']['amount_minor'] === '0' && strlen($bounded[0]['name']) === 256, 'Exact publication and Money boundaries');

$temporary = sys_get_temp_dir() . '/yasb-exp036-' . bin2hex(random_bytes(6));
previewCheck(mkdir($temporary, 0700), 'Could not make a disposable directory');
$localInput = $temporary . '/private-input.json';
file_put_contents($localInput, $json);
$environment = ['YASB_STOREFRONT_PREVIEW_SNAPSHOT' => $localInput, 'YASB_STOREFRONT_PREVIEW_PREFIX' => '/staging/'];
$processes = [];
try {
    [$processes[], $origin] = previewServer($temporary, $environment);
    $route = $origin . '/staging/';
    [$status, $html, $headers] = previewRequest($route . '?store=sepidar-stage');
    previewCheck($status === 200 && str_contains($html, 'standalone-preview.js') && !str_contains($html, 'sepidar-stage'), 'Actual shell must be present without embedding request data');
    previewCheck($headers['cache-control'] === 'no-store' && $headers['x-content-type-options'] === 'nosniff'
        && str_contains($headers['content-security-policy'], "frame-ancestors 'none'")
        && $headers['referrer-policy'] === 'no-referrer' && !isset($headers['set-cookie'])
        && !isset($headers['access-control-allow-origin']), 'Preview must remain a private, no-store loopback document');
    [$status, $body, $headers] = previewRequest($route . 'publication?store=sepidar-stage');
    previewCheck($status === 200 && $headers['content-type'] === 'application/json; charset=utf-8'
        && $body === previewJson($fa) && !str_contains($body, $temporary), 'The HTTP read matches the public projection');
    foreach (['store=inactive-stage', 'store=unknown', 'store=sepidar-stage&store=juniper-stage', 'store[]=sepidar-stage', 'store=../local', 'file=private-input.json'] as $query) {
        [$status, $body] = previewRequest($route . 'publication?' . $query);
        previewCheck($status === 200 && $body === previewJson($neutral), 'Unknown and malformed requests have identical neutral bodies');
    }
    [$status, $body, $headers] = previewRequest($route . 'publication?store=juniper-stage', 'HEAD');
    previewCheck($status === 200 && $body === '' && $headers['cache-control'] === 'no-store', 'HEAD is read-only and carries no body');
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        [$status, , $headers] = previewRequest($route . 'publication?store=juniper-stage', $method);
        previewCheck($status === 405 && $headers['allow'] === 'GET, HEAD', 'The preview must reject write methods');
    }
    foreach ([$origin . '/', $origin . '/private-input.json', $route . 'private-input.json', $route . 'src/bootstrap.php',
        $route . 'api/miniapp.php', $route . '%2e%2e/private-input.json'] as $path) {
        previewCheck(previewRequest($path)[0] === 404, 'The fixture router must serve only its fixed routes');
    }
    previewCheck(previewRequest($route, 'GET', ['Host: fixture.invalid'])[0] === 404, 'A rebinding Host header must fail closed');
    [$processes[], $otherListener] = previewServer($temporary, $environment, '127.0.0.2');
    previewCheck(previewRequest($otherListener . '/staging/')[0] === 404, 'The listener must be explicitly bound to 127.0.0.1');
    [$processes[], $badPrefix] = previewServer($temporary, ['YASB_STOREFRONT_PREVIEW_PREFIX' => '//elsewhere/'] + $environment);
    previewCheck(previewRequest($badPrefix . '/staging/')[0] === 404, 'Invalid mount configuration must be rejected');
    [$processes[], $unconfigured] = previewServer($temporary, ['YASB_STOREFRONT_PREVIEW_SNAPSHOT' => ''] + $environment);
    previewCheck(previewRequest($unconfigured . '/staging/')[0] === 503, 'A preview needs an explicit publication file');

    foreach ([null, '{fixture-private-broken', str_pad($json, LocalPublicationSnapshot::MAX_BYTES + 1)] as $invalid) {
        if ($invalid === null) unlink($localInput);
        else file_put_contents($localInput, $invalid);
        [$status, $body] = previewRequest($route . 'publication?store=juniper-stage');
        previewCheck($status === 503 && $body === previewJson($neutral), 'Missing, invalid or oversized input must fail closed');
        [$status, $body] = previewRequest($route . '?store=juniper-stage');
        previewCheck($status === 503 && !str_contains($body, 'fixture-private') && !str_contains($body, $temporary), 'Errors must withhold local data and paths');
    }
    $cli = proc_open([PHP_BINARY, dirname(__DIR__) . '/storefront-preview.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $temporary . '/server.log', 'a']],
        $pipes, $temporary, $environment + getenv());
    previewCheck(is_resource($cli), 'Could not run the non-server SAPI check');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    previewCheck(proc_close($cli) === 0 && $output === '', 'The file must remain closed outside the built-in server SAPI');
} finally {
    foreach ($processes as $process) {
        proc_terminate($process);
        proc_close($process);
    }
    foreach (glob($temporary . '/*') as $file) unlink($file);
    rmdir($temporary);
}

echo 'EXP-036 synthetic publication bindings, exact amounts, boundaries, and real loopback HTTP guards passed.' . PHP_EOL;
