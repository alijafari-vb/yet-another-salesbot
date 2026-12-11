<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Orders\Pricing\CostPricePreview as Preview;

require_once dirname(__DIR__, 2) . '/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true) . ' expected ' . var_export($expected, true));
    }
}

function expected(string $cost, string $price, string $delta, ?string $margin): array
{
    return [
        'total_toman' => $cost, 'price_toman' => $price, 'difference_toman' => $delta,
        'achieved_margin' => $margin === null ? null : ['numerator' => $delta, 'denominator' => $price],
        'achieved_margin_bp' => $margin,
    ];
}

/** Independently find the least admissible multiple and closest margin by cross-multiplication. */
function smallOracle(int $cost, int $overhead, string $mode, int $rate, int $step): array
{
    $total = $cost + $overhead;
    $left = $mode === 'markup' ? 10000 : 10000 - $rate;
    $right = $mode === 'markup' ? 10000 + $rate : 10000;
    $price = 0;
    while ($price * $left < $total * $right) {
        $price += $step;
    }
    $difference = $price - $total;
    $bp = null;
    if ($price > 0) {
        $target = 20000 * $difference;
        $low = 0;
        $high = 10001;
        while ($high - $low > 1) {
            $middle = intdiv($high + $low, 2);
            if ((2 * $middle - 1) * $price <= $target) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }
        $bp = (string) $low;
    }
    return expected((string) $total, (string) $price, (string) $difference, $bp);
}

$vectors = [
    ['normal-markup', ['۱۰۰۰', '٢٥٠', 'markup', '۲۰۰۰', '۱۰۰'], expected('1250', '1500', '250', '1667')],
    ['normal-margin', ['1000', '250', 'margin', '2000', '100'], expected('1250', '1600', '350', '2188')],
    ['no-rate-rounds', ['250', '0', 'markup', '0', '100'], expected('250', '300', '50', '1667')],
    ['rational-threshold', ['3', '0', 'margin', '2500', '4'], expected('3', '4', '1', '2500')],
    ['past-threshold', ['4', '0', 'margin', '2500', '5'], expected('4', '10', '6', '6000')],
    ['zero', ['0', '00', 'margin', '9999', '5000'], expected('0', '0', '0', null)],
    ['all-increment', ['1', '0', 'markup', '1', '100'], expected('1', '100', '99', '9900')],
    ['zero-margin', ['500', '0', 'margin', '0', '100'], expected('500', '500', '0', '0')],
    ['highest-markup', ['1', '0', 'markup', '100000', '1'], expected('1', '11', '10', '9091')],
    ['highest-margin', ['1', '0', 'margin', '9999', '1'], expected('1', '10000', '9999', '9999')],
    ['beyond-binary64-precision', ['9007199254740993', '12', 'markup', '0', '10'],
        expected('9007199254741005', '9007199254741010', '5', '0')],
    ['maximum', ['922337203685477580', '0', 'margin', '0', '1'],
        expected('922337203685477580', '922337203685477580', '0', '0')],
    ['maximum-increment', ['1', '0', 'margin', '۰', '۹۲۲۳۳۷۲۰۳۶۸۵۴۷۷۵۸۰'],
        expected('1', '922337203685477580', '922337203685477579', '10000')],
    ['zero-with-highest-increment', ['0', '0', 'markup', '100000', '922337203685477580'],
        expected('0', '0', '0', null)],
    ['sum-overflow', ['922337203685477580', '1', 'markup', '0', '1'], 'overflow'],
    ['rate-overflow', ['922337203685477580', '0', 'markup', '1', '1'], 'overflow'],
    ['rounding-overflow', ['922337203685477580', '0', 'margin', '0', '8'], 'overflow'],
    ['input-out-of-range', ['922337203685477581', '0', 'markup', '0', '1'], 'cost'],
    ['overhead-out-of-range', ['0', '922337203685477581', 'markup', '0', '1'], 'overhead'],
    ['increment-overflow', ['1', '0', 'margin', '0', '922337203685477581'], 'increment'],
    ['invalid-rate', ['2', '0', 'margin', '10000', '1'], 'rate'],
    ['excess-markup', ['2', '0', 'markup', '100001', '1'], 'rate'],
    ['empty-mode', ['1', '0', '', '0', '1'], 'mode'],
    ['explicit-step', ['1', '0', 'markup', '0', ''], 'increment'],
    ['zero-step', ['1', '0', 'markup', '0', '۰'], 'increment'],
    ['grouped-amount', ['۱٬۰۰۰', '0', 'margin', '0', '1'], 'cost'],
    ['fractional', ['1.5', '0', 'markup', '0', '1'], 'cost'],
    ['scientific', ['1e2', '0', 'markup', '0', '1'], 'cost'],
    ['negative', ['1', '-1', 'markup', '0', '1'], 'overhead'],
    ['whitespace', ['1 ', '0', 'markup', '0', '1'], 'cost'],
    ['long', [str_repeat('0', 19), '0', 'markup', '0', '1'], 'cost'],
];

foreach ($vectors as [$label, $inputs, $want]) {
    try {
        $actual = Preview::calculate(...$inputs);
    } catch (InvalidArgumentException $invalid) {
        $actual = $invalid->getMessage();
    } catch (OverflowException $overflow) {
        $actual = in_array($overflow->getMessage(), ['cost', 'overhead', 'increment'], true) ? $overflow->getMessage() : 'overflow';
    }
    same($want, $actual, $label);
}
if (($argv[1] ?? null) === '--json') {
    echo json_encode($vectors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
    exit;
}

foreach ([12, 1.0, null, false, [], "1\n", "1\xff", "１", "\u{200F}1"] as $bad) {
    try {
        Preview::calculate($bad, '0', 'markup', '0', '1');
        throw new RuntimeException('Invalid cost was accepted.');
    } catch (InvalidArgumentException $invalid) {
        same('cost', $invalid->getMessage(), 'Non-string or malformed digit');
    }
}

$checks = 0;
foreach (['markup' => [0, 1, 2000, 2500, 12000, 100000], 'margin' => [0, 1, 2000, 2500, 5000, 9999]] as $mode => $rates) {
    foreach ($rates as $rate) {
        foreach ([1, 3, 10, 99] as $step) {
            for ($cost = 0; $cost <= 24; $cost++) {
                $overhead = $cost % 7;
                same(smallOracle($cost, $overhead, $mode, $rate, $step),
                    Preview::calculate((string) $cost, (string) $overhead, $mode, (string) $rate, (string) $step),
                    "$mode with cost $cost, overhead $overhead, rate $rate and step $step");
                $checks++;
            }
        }
    }
}

if (($argv[1] ?? null) === '--benchmark') {
    $samples = [];
    for ($batch = 0; $batch <= 7; $batch++) {
        $start = hrtime(true);
        for ($i = 0; $i < 1000; $i++) {
            Preview::calculate('9007199254740993', '4000', 'margin', '2057', '169');
        }
        if ($batch > 0) $samples[] = (hrtime(true) - $start) / 1000000;
    }
    sort($samples);
    printf("Large PHP scenario: %.1f µs/op median (%.1f–%.1f).\n", $samples[3], min($samples), max($samples));
}
printf("CORE-035 exact cost-price preview passed on PHP %s (%d independent oracle cases and %d vectors).\n",
    PHP_VERSION, $checks, count($vectors));
