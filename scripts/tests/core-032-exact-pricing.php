<?php

declare(strict_types=1);

use Faoxima\Core\Money\ExactRatio as Ratio;
use Faoxima\Core\Money\Money;
use Faoxima\Orders\Pricing\CanonicalPriceComparison as Comparison;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true) . ' expected ' . var_export($expected, true));
    }
}

function rejects(string $class, callable $call): void
{
    try {
        $call();
    } catch (Throwable $error) {
        same($class, $error::class, 'Rejected input');
        return;
    }
    throw new RuntimeException("Expected $class.");
}

/** Integer oracle for fixtures whose products fit native arithmetic. The divisor may be negative. */
function roundingOracle(int $dividend, int $divisor, string $mode): int
{
    $quotient = intdiv($dividend, $divisor);
    $leftover = abs($dividend % $divisor);
    if ($leftover === 0) {
        return $quotient;
    }

    $away = ($dividend < 0) === ($divisor < 0) ? 1 : -1;
    return match ($mode) {
        Ratio::TOWARD_ZERO => $quotient,
        Ratio::AWAY_FROM_ZERO => $quotient + $away,
        Ratio::FLOOR => $quotient + min(0, $away),
        Ratio::CEILING => $quotient + max(0, $away),
        Ratio::HALF_AWAY_FROM_ZERO => $leftover * 2 >= abs($divisor) ? $quotient + $away : $quotient,
        Ratio::HALF_EVEN => 2 * $leftover + (abs($quotient) % 2) > abs($divisor) ? $quotient + $away : $quotient,
    };
}

function amount(Money $money): string
{
    return (string) $money->amountMinor;
}

$modes = [
    Ratio::TOWARD_ZERO, Ratio::AWAY_FROM_ZERO, Ratio::FLOOR, Ratio::CEILING, Ratio::HALF_AWAY_FROM_ZERO, Ratio::HALF_EVEN,
];
$oracleChecks = 0;
for ($numerator = -9; $numerator <= 9; ++$numerator) {
    for ($denominator = 1; $denominator <= 11; ++$denominator) {
        $ratio = Ratio::fromStrings((string) $numerator, (string) $denominator);
        for ($initial = -21; $initial <= 21; ++$initial) {
            $value = Money::irr((string) $initial);
            foreach ($modes as $mode) {
                $detail = "$initial × $numerator/$denominator ($mode)";
                same((string) roundingOracle($initial * $numerator, $denominator, $mode),
                    amount($ratio->multiply($value, $mode)), $detail);
                ++$oracleChecks;
                if ($numerator !== 0) {
                    same((string) roundingOracle($initial * $denominator, $numerator, $mode),
                        amount($ratio->divide($value, $mode)), "$initial ÷ $numerator/$denominator ($mode)");
                    ++$oracleChecks;
                }
            }
        }
    }
}

$max = '9223372036854775807';
$almost = '9223372036854775806';
$min = '-' . $max;
$half = Ratio::fromStrings('1', '2');
$twice = Ratio::fromStrings('2', '1');
$zero = Ratio::fromStrings('0', '7');
$maxOverMax = Ratio::fromStrings($max, $max);
$minusOne = Ratio::fromStrings('-1', '1');
foreach ([
    [$max, $maxOverMax, Ratio::HALF_EVEN, $max],
    [$min, $maxOverMax, Ratio::FLOOR, $min],
    [$min, $minusOne, Ratio::TOWARD_ZERO, $max],
    ['9007199254740993', $half, Ratio::HALF_EVEN, '4503599627370496'],
    ['9007199254740993', $half, Ratio::HALF_AWAY_FROM_ZERO, '4503599627370497'],
    ['-9007199254740995', $half, Ratio::HALF_EVEN, '-4503599627370498'],
    ['-1', $half, Ratio::CEILING, '0'],
    ['-1', $half, Ratio::FLOOR, '-1'],
    [$min, $zero, Ratio::CEILING, '0'],
    ['0', $minusOne, Ratio::FLOOR, '0'],
] as [$initial, $ratio, $mode, $expected]) {
    same($expected, amount($ratio->multiply(Money::irr($initial), $mode)), "Boundary $initial × ratio ($mode)");
}
same($max, amount($maxOverMax->divide(Money::irr($max), Ratio::TOWARD_ZERO)), 'Division cancels a wide product');
same($min, amount($minusOne->divide(Money::irr($max), Ratio::FLOOR)), 'Division by a negative ratio');

foreach ([
    [$max, Ratio::fromStrings('2', '1'), Ratio::TOWARD_ZERO],
    [$min, $twice, Ratio::HALF_EVEN],
    [$almost, Ratio::fromStrings($almost, '9223372036854775805'), Ratio::CEILING],
    ['-' . $almost, Ratio::fromStrings($almost, '9223372036854775805'), Ratio::FLOOR],
] as [$initial, $ratio, $mode]) {
    rejects(OverflowException::class, static fn () => $ratio->multiply(Money::irr($initial), $mode));
}
same($max, amount(Ratio::fromStrings($almost, '9223372036854775805')->multiply(Money::irr($almost), Ratio::FLOOR)),
    'Truncated bound fits although increment would overflow');
rejects(OverflowException::class, static fn () => $half->divide(Money::irr($max), Ratio::TOWARD_ZERO));
rejects(DivisionByZeroError::class, static fn () => $zero->divide(Money::irr('0'), Ratio::FLOOR));

foreach (['', '-0', '00', '+1', ' 1', "1\n", '0.5', '1e3', '۱۲', 1, 1.0, null, false, [], new stdClass()] as $invalid) {
    rejects(InvalidArgumentException::class, static fn () => Ratio::fromStrings($invalid, '1'));
    rejects(InvalidArgumentException::class, static fn () => Ratio::fromStrings('1', $invalid));
}
foreach (['0', '-1', $min] as $invalid) {
    rejects(InvalidArgumentException::class, static fn () => Ratio::fromStrings('1', $invalid));
}
rejects(OverflowException::class, static fn () => Ratio::fromStrings('9223372036854775808', '1'));
rejects(OverflowException::class, static fn () => Ratio::fromStrings('1', '9223372036854775808'));
foreach ([null, false, 1, '', 'default', 'FLOOR', ['floor'], new stdClass()] as $mode) {
    rejects(InvalidArgumentException::class, static fn () => $half->multiply(Money::irr('0'), $mode));
    rejects(InvalidArgumentException::class, static fn () => $half->divide(Money::irr('10'), $mode));
}

$wide = array_fill(0, Ratio::MAX_FACTORS, $maxOverMax);
same($max, amount(Ratio::multiplyAll(Money::irr($max), $wide, Ratio::HALF_EVEN)), 'Eight factors retain exact 171-digit intermediate');
$wideMixed = [
    Ratio::fromStrings($max, '9223372036854775804'),
    Ratio::fromStrings('-9007199254740989', '9007199254740999'),
    Ratio::fromStrings('9223372036854775752', $max),
];
// Golden values from Python Fraction over the three uncancelled wide factors.
same('-9007199254740983', amount(Ratio::multiplyAll(Money::irr('9007199254740993'), $wideMixed, Ratio::HALF_EVEN)),
    'Nonintegral signed wide product rounds to the nearest integer');
same('-9007199254740982', amount(Ratio::multiplyAll(Money::irr('9007199254740993'), $wideMixed, Ratio::CEILING)),
    'Nonintegral signed wide product rounds toward positive infinity');
same('0', amount(Ratio::multiplyAll(Money::irr($max), [$twice, $zero], Ratio::FLOOR)), 'Zero cancels wide product before final rounding');
rejects(InvalidArgumentException::class, static fn () => Ratio::multiplyAll(Money::irr('0'), [1 => $half], Ratio::FLOOR));
rejects(InvalidArgumentException::class, static fn () => Ratio::multiplyAll(Money::irr('0'), [...$wide, $half], Ratio::FLOOR));
rejects(InvalidArgumentException::class, static fn () => Ratio::multiplyAll(Money::irr('0'), [$zero, '2'], Ratio::FLOOR));

$stages = [
    ['ratio' => $half, 'rounding' => Ratio::HALF_AWAY_FROM_ZERO],
    ['ratio' => $twice, 'rounding' => Ratio::HALF_AWAY_FROM_ZERO],
];
$comparison = Comparison::compare(Money::irr('5'), $stages, Ratio::HALF_EVEN);
$reversed = Comparison::compare(Money::irr('5'), array_reverse($stages), Ratio::HALF_EVEN);
$negative = Comparison::compare(Money::irr('-5'), $stages, Ratio::HALF_EVEN);
same(['6', '5', 1], [amount($comparison['staged']), amount($comparison['single_round']), $comparison['comparison']], 'Order changes staged rounding');
same(['5', '5', 0], [amount($reversed['staged']), amount($reversed['single_round']), $reversed['comparison']], 'Single rounding is invariant to factor order');
same(['-6', '-5', -1], [amount($negative['staged']), amount($negative['single_round']), $negative['comparison']], 'Signed comparison');
same('3', amount($comparison['stages'][0]['amount']), 'First rounded stage is exact canonical Money');
$wire = json_encode($comparison, JSON_THROW_ON_ERROR);
same('{"initial":{"amount_minor":"5","currency":"IRR","currency_spec_version":1},"stages":['
    . '{"ratio":{"numerator":"1","denominator":"2"},"rounding":"half_away_from_zero","amount":{"amount_minor":"3","currency":"IRR","currency_spec_version":1}},'
    . '{"ratio":{"numerator":"2","denominator":"1"},"rounding":"half_away_from_zero","amount":{"amount_minor":"6","currency":"IRR","currency_spec_version":1}}],'
    . '"final_rounding":"half_even","staged":{"amount_minor":"6","currency":"IRR","currency_spec_version":1},'
    . '"single_round":{"amount_minor":"5","currency":"IRR","currency_spec_version":1},"comparison":1}', $wire, 'Canonical JSON bytes');
$identity = Comparison::compare(Money::irr($min), [], Ratio::HALF_EVEN);
same($min, amount($identity['single_round']), 'Empty stage list is the identity with an explicit mode');
rejects(InvalidArgumentException::class, static fn () => Comparison::compare(Money::irr('0'), [], null));
foreach ([
    [1 => $stages[0]], [$half], [null], [['ratio' => $half]], [['ratio' => $half, 'rounding' => null]],
    [['ratio' => $half, 'rounding' => 'unsupported']], [['ratio' => $half, 'rounding' => Ratio::FLOOR, 'extra' => true]],
    array_fill(0, Ratio::MAX_FACTORS + 1, $stages[0]),
] as $invalidStages) {
    rejects(InvalidArgumentException::class, static fn () => Comparison::compare(Money::irr('10'), $invalidStages, Ratio::FLOOR));
}
rejects(OverflowException::class, static fn () => Comparison::compare(Money::irr($max), array_reverse($stages), Ratio::FLOOR));

for ($i = -32; $i <= 32; ++$i) {
    foreach ($modes as $mode) {
        $factors = [[3, 5], [-2, 7], [5, 2]];
        $expectedStaged = $i;
        $top = $i;
        $bottom = 1;
        $inputs = [];
        foreach ($factors as [$n, $d]) {
            $inputs[] = ['ratio' => Ratio::fromStrings((string) $n, (string) $d), 'rounding' => $mode];
            $expectedStaged = roundingOracle($expectedStaged * $n, $d, $mode);
            $top *= $n;
            $bottom *= $d;
        }
        $result = Comparison::compare(Money::irr((string) $i), $inputs, $mode);
        same((string) $expectedStaged, amount($result['staged']), 'Staged integer oracle');
        same((string) roundingOracle($top, $bottom, $mode), amount($result['single_round']), 'Single-round integer oracle');
        $oracleChecks += 2;
    }
}

if (($argv[1] ?? '') === '--benchmark') {
    $ordinaryValue = Money::irr('10001');
    $wideValue = Money::irr($max);
    $operations = [
        'single ratio, wide product' => [1000, static fn () => $maxOverMax->multiply($wideValue, Ratio::HALF_EVEN)],
        'two-stage comparison' => [1000, static fn () => Comparison::compare($ordinaryValue, $stages, Ratio::HALF_EVEN)],
        'eight-factor single round, 171-digit product' => [40, static fn () => Ratio::multiplyAll($wideValue, $wide, Ratio::HALF_EVEN)],
    ];
    foreach ($operations as $label => [$iterations, $operation]) {
        $samples = [];
        for ($round = 0; $round < 8; ++$round) {
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $operation();
            }
            if ($round > 0) {
                $samples[] = (hrtime(true) - $start) / ($iterations * 1000);
            }
        }
        sort($samples);
        printf("%s: %.3f µs/op median (%.3f–%.3f)\n", $label, $samples[3], min($samples), max($samples));
    }
}

printf("CORE-032 exact pricing passed (%d independent oracle checks, PHP %s).\n", $oracleChecks, PHP_VERSION);
