<?php

declare(strict_types=1);

use Faoxima\Core\Money\ExactInteger;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

if (!class_exists(ExactInteger::class)) {
    throw new RuntimeException('ExactInteger is missing from the application autoloader.');
}

$checks = 0;
function check(bool $ok, string $test): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function rejects(string $class, string $message, callable $call): void
{
    try {
        $call();
    } catch (Throwable $error) {
        check($error::class === $class && $error->getMessage() === $message,
            "Expected $class $message, got " . $error::class . ' ' . $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected $class $message");
}

$parse = ExactInteger::parse(...);
$max = '9223372036854775807';
$min = '-9223372036854775807';
foreach (['0', '-1', '1', '9007199254740993', '-9007199254740993', $max, $min] as $decimal) {
    $value = $parse($decimal);
    check((string) $value === $decimal, "Canonical string preserved: $decimal");
    $encoded = json_encode(['value' => $value], JSON_THROW_ON_ERROR);
    $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    check($decoded === ['value' => $decimal] && (string) $parse($decoded['value']) === $decimal,
        "JSON transports an intact decimal string: $decimal");
    if (PHP_INT_SIZE === 8) {
        check((string) $value->toInt() === $decimal, "Exact native conversion: $decimal");
    } else {
        rejects(LogicException::class, 'exact_integer_requires_64_bit_php', $value->toInt(...));
    }
}
foreach ([
    '', '-', '+0', '+1', '-0', '00', '01', '-01', ' 1', '1 ', "1\n", "1\0", '۱', '١', '1.0', '1e3',
    '0x10', '1_000', '1,000', 0, 9007199254740993, 1.5, true, false, null, [], new stdClass(),
] as $raw) {
    rejects(InvalidArgumentException::class, 'exact_integer_noncanonical', static fn () => $parse($raw));
}
rejects(InvalidArgumentException::class, 'exact_integer_noncanonical', static fn () => array_map($parse, [123]));
rejects(InvalidArgumentException::class, 'exact_integer_noncanonical', static fn () => $parse(json_decode('42', true, 512, JSON_THROW_ON_ERROR)));
foreach (['9223372036854775808', '-9223372036854775808', '92233720368547758070', '-' . str_repeat('9', 50)] as $raw) {
    rejects(OverflowException::class, 'exact_integer_out_of_range', static fn () => $parse($raw));
}
if (PHP_INT_SIZE === 8) {
    rejects(OverflowException::class, 'exact_integer_out_of_range', static fn () => $parse((string) PHP_INT_MIN));
}

foreach ([
    [$max, '+', '1'], [$min, '+', '-1'], [$max, '-', '-1'], [$min, '-', '1'],
    [$max, '-', $min], [$min, '-', $max], [$max, '+', $max],
] as [$left, $operator, $right]) {
    rejects(OverflowException::class, 'exact_integer_out_of_range', static fn () => $operator === '+'
        ? $parse($left)->add($parse($right)) : $parse($left)->subtract($parse($right)));
}
foreach ([
    [$max, $min, '0', null, 1],
    [$min, $max, '0', null, -1],
    [$max, $max, null, '0', 0],
    ['9007199254740993', '1', '9007199254740994', '9007199254740992', 1],
    ['-9007199254740993', '-1', '-9007199254740994', '-9007199254740992', -1],
    ['-9223372036854775806', '9223372036854775807', '1', null, -1],
    ['999999999999999999', '1', '1000000000000000000', '999999999999999998', 1],
    ['1000000000000000000', '1', '1000000000000000001', '999999999999999999', 1],
    ['9007199254740993', '9007199254740992', '18014398509481985', '1', 1],
    ['0', '0', '0', '0', 0],
    ['0', $min, $min, $max, 1],
] as [$left, $right, $sum, $difference, $comparison]) {
    $a = $parse($left);
    $b = $parse($right);
    if ($sum !== null) {
        check((string) $a->add($b) === $sum, "Exact boundary sum: $left + $right");
    }
    if ($difference !== null) {
        check((string) $a->subtract($b) === $difference, "Exact boundary difference: $left - $right");
    }
    check($a->compare($b) === $comparison, "Exact boundary ordering: $left vs $right");
    check((string) $a === $left && (string) $b === $right, 'Operations leave both input values unchanged');
}

// The oracle only uses native values whose intermediate results fit on a 32-bit runtime.
$values = [-100000000, -10001, -10000, -999, -101, -11, -10, -9, -1, 0, 1, 9, 10, 11, 99, 100, 999, 10000, 100000000];
for ($i = 0; $i < 25; $i++) {
    $values[] = (($i * 1970917) % 82374913) - 30000000;
}
foreach ($values as $left) {
    foreach ($values as $right) {
        $a = $parse((string) $left);
        $b = $parse((string) $right);
        check((string) $a->add($b) === (string) ($left + $right), 'Bounded independent sum');
        check((string) $a->subtract($b) === (string) ($left - $right), 'Bounded independent difference');
        check($a->compare($b) === ($left <=> $right), 'Bounded independent ordering');
        check((string) $a->add($b)->subtract($b) === (string) $left, 'Add then subtract is reversible');
    }
}

echo "CORE-006 exact integer passed ($checks assertions, PHP " . PHP_VERSION . ', ' . (PHP_INT_SIZE * 8) . "-bit).\n";
