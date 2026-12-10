<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RawPlanTerms;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkRawPlanTerms(bool $condition, string $case): void
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
}

$fields = ['Volume_constraint', 'Volume', 'Volume_unit', 'Service_time', 'name_product'];
$values = [
    null, false, true, 0, '0', '0.00', '00', 0.0, -0.0,
    '1.235', 1.235, '0.004', '0.5', -5, PHP_INT_MAX, '9007199254740993',
    '', ' mb ', " 001.500\t", 'NaN', 'later', '۱٫۵', ' سرویس تست ', "پلن\xFF\0",
];

checkRawPlanTerms(RawPlanTerms::fromRow([])->toArray() === [], 'Missing fields must be omitted.');
foreach ($fields as $field) {
    foreach ($values as $index => $value) {
        $row = [$field => $value];
        $export = RawPlanTerms::fromRow($row)->toArray();
        checkRawPlanTerms($export === $row, "$field case $index must keep presence, type and value.");
        checkRawPlanTerms(RawPlanTerms::fromRow($export)->toArray() === $row, "$field case $index must round-trip.");
    }

    foreach ([-0.0, INF, -INF, NAN] as $index => $value) {
        $export = RawPlanTerms::fromRow([$field => $value])->toArray();
        checkRawPlanTerms(
            is_float($export[$field]) && pack('d', $export[$field]) === pack('d', $value),
            "$field float case $index must retain its binary value.",
        );
    }
}

$present = [
    'name_product' => ' سرویس تست ',
    'Service_time' => null,
    'Volume' => '250.50',
    'Volume_unit' => ' mb ',
    'Volume_constraint' => '0.004',
];
$mixedRow = $present + ['price_product' => '50', 'metadata' => ['ignored'], 'volume' => '999'];
checkRawPlanTerms(
    RawPlanTerms::fromRow($mixedRow)->toArray() === $present,
    'Original source fields and row order must survive without projecting unrelated fields or selecting a volume.',
);

$referenced = '0.004';
$referencedRow = ['Volume_constraint' => &$referenced, 'Volume' => null];
$terms = RawPlanTerms::fromRow($referencedRow);
$referenced = '9';
$export = $terms->toArray();
$export['Volume_constraint'] = false;
unset($export['Volume']);
checkRawPlanTerms(
    $terms->toArray() === ['Volume_constraint' => '0.004', 'Volume' => null],
    'Mutating the input reference or the exported row must not modify the captured terms.',
);

$resource = fopen('php://memory', 'r+');
checkRawPlanTerms(is_resource($resource), 'Could not open the in-memory resource fixture.');
try {
    $invalidValues = [
        'array' => ['fixture-private-value'],
        'object' => new class {
            public function __toString(): string
            {
                throw new RuntimeException('An invalid value must never be converted to a string.');
            }
        },
        'closure' => static fn (): string => 'fixture-private-value',
        'resource' => $resource,
    ];
    foreach ($fields as $field) {
        foreach ($invalidValues as $kind => $value) {
            try {
                RawPlanTerms::fromRow([$field => $value]);
                throw new RuntimeException("$field must reject $kind values.");
            } catch (InvalidArgumentException $exception) {
                checkRawPlanTerms(
                    $exception->getMessage() === "Expected a scalar or null for plan term field $field.",
                    "$field must report the input field without exposing or inspecting the value.",
                );
            }
        }
    }
} finally {
    fclose($resource);
}

printf(
    "CORE-013 raw plan terms passed on PHP %s (%d field/value round trips, %d rejected field/value pairs).\n",
    PHP_VERSION,
    count($fields) * count($values),
    count($fields) * count($invalidValues),
);
