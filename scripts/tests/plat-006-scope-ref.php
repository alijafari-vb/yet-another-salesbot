<?php

// Keep the fixture in PHP's coercive mode to exercise calls from legacy files.
use Faoxima\Core\Scope\ScopeRef;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function rejects(callable $operation, string $exceptionClass, string $description): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        check($error instanceof $exceptionClass, $description . ' threw ' . $error::class);
        return;
    }
    throw new RuntimeException($description . ' was accepted');
}

$tenant = ScopeRef::tenantWide('007');
$store = ScopeRef::storeScoped('007', 'shop:تهران/01');
$tenantData = ['kind' => 'tenant', 'tenant_id' => '007'];
$storeData = ['kind' => 'store', 'tenant_id' => '007', 'store_id' => 'shop:تهران/01'];

foreach ([[$tenant, $tenantData], [$store, $storeData]] as [$scope, $data]) {
    check($scope->toArray() === $data, 'Canonical serialized shape');
    check($scope->equals(ScopeRef::fromArray(array_reverse($data, true))), 'Array round trip is independent of field order');
    $scope->assertSame(ScopeRef::fromArray($data));
    $jsonData = json_decode(json_encode($scope, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    check($jsonData === $data && $scope->equals(ScopeRef::fromArray($jsonData)), 'JSON round trip preserves kind and IDs');
    $serialized = unserialize(serialize($scope), ['allowed_classes' => [ScopeRef::class]]);
    check($serialized instanceof ScopeRef && $scope->equals($serialized), 'PHP round trip preserves kind and IDs');
}

foreach ([
    [$tenant, ScopeRef::tenantWide('7')],
    [$tenant, $store],
    [$store, ScopeRef::storeScoped('008', 'shop:تهران/01')],
    [$store, ScopeRef::storeScoped('007', 'SHOP:تهران/01')],
    [ScopeRef::tenantWide("caf\u{00e9}"), ScopeRef::tenantWide("cafe\u{0301}")],
] as [$first, $second]) {
    check(!$first->equals($second) && !$second->equals($first), 'Equality is symmetric and exact');
    rejects(fn () => $first->assertSame($second), DomainException::class, 'Mismatched scope assertion');
}

foreach ([null, false, 1, 1.0, [], new stdClass(), '', ' ', ' 007', '007 ', "a\tb", "a\0b", "a\u{00a0}b", "\xC3\x28"] as $id) {
    rejects(fn () => ScopeRef::tenantWide($id), InvalidArgumentException::class, 'Malformed tenant ID');
    rejects(fn () => ScopeRef::storeScoped($id, 'shop'), InvalidArgumentException::class, 'Malformed parent tenant ID');
    rejects(fn () => ScopeRef::storeScoped('tenant', $id), InvalidArgumentException::class, 'Malformed store ID');
}

foreach ([
    [],
    ['tenant_id' => 'tenant'],
    ['kind' => 'tenant'],
    ['kind' => 'tenant', 'tenant_id' => 7],
    ['kind' => 'tenant', 'tenant_id' => 'tenant', 'store_id' => null],
    ['kind' => 'tenant', 'tenant_id' => 'tenant', 'store_id' => 'shop'],
    ['kind' => 'store', 'tenant_id' => 'tenant'],
    ['kind' => 'store', 'tenant_id' => 'tenant', 'store_id' => null],
    ['kind' => 'store', 'tenant_id' => null, 'store_id' => 'shop'],
    ['kind' => 'store', 'tenant_id' => 'tenant', 'store_id' => 'shop', 'extra' => 'value'],
    ['kind' => 'TENANT', 'tenant_id' => 'tenant'],
    ['kind' => ['tenant'], 'tenant_id' => 'tenant'],
] as $data) {
    rejects(fn () => ScopeRef::fromArray($data), InvalidArgumentException::class, 'Malformed scope representation');
    $uninitialized = (new ReflectionClass(ScopeRef::class))->newInstanceWithoutConstructor();
    rejects(fn () => $uninitialized->__unserialize($data), InvalidArgumentException::class, 'Invalid representation cannot initialize PHP serialization');
}

rejects(fn () => new ScopeRef('tenant', 'tenant', null), Error::class, 'Private constructor');
rejects(fn () => $store->kind = 'tenant', Error::class, 'Readonly kind');
rejects(fn () => $store->tenantId = 'another', Error::class, 'Readonly tenant ID');
rejects(fn () => $store->storeId = 'another', Error::class, 'Readonly store ID');
rejects(fn () => $store->__unserialize($tenantData), Error::class, 'Initialized scope cannot be replaced by deserialization');
$copy = $store->toArray();
$copy['tenant_id'] = 'another';
check($store->toArray() === $storeData, 'Serialized copy cannot mutate the scope');

echo "PLAT-006 scope reference regressions passed.\n";
