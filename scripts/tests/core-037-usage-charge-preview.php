<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Orders\Pricing\UsageChargePreview as Preview;

require_once dirname(__DIR__, 2) . '/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true) . ' expected ' . var_export($expected, true));
    }
}

function rejects(string $class, string $reason, array $inputs): void
{
    try {
        Preview::calculate(...$inputs);
    } catch (InvalidArgumentException | OverflowException $error) {
        same([$class, $reason], [$error::class, $error->getMessage()], 'Rejected calculation');
        return;
    }
    throw new RuntimeException('Unexpected success: ' . $reason);
}

function cli(array $options): array
{
    $script = dirname(__DIR__) . '/usage-charge-preview.php';
    $process = proc_open([PHP_BINARY, '-n', $script, ...$options], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('CLI fixture could not start');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    same('', $stderr, 'CLI does not emit diagnostics');
    if (strlen($stdout) > 1024) {
        throw new RuntimeException('CLI output exceeds the fixture bound');
    }
    return [$exit, $stdout];
}

function wireMoney(string $amount): array
{
    return ['amount_minor' => $amount, 'currency' => 'IRR', 'currency_spec_version' => 1];
}

function wirePreview(array $inputs, string $charge): array
{
    [$quantity, $scale, $unitPrice, $rounding] = $inputs;
    return [
        'quantity_subunits' => $quantity,
        'subunits_per_unit' => $scale,
        'unit_price' => wireMoney($unitPrice),
        'rounding' => $rounding,
        'charge' => wireMoney($charge),
    ];
}

function jsonReport(string $state, ?string $reason, ?array $preview = null): string
{
    return json_encode([
        'schema_version' => 1, 'state' => $state, 'reason' => $reason, 'preview' => $preview,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
}

function flags(array $inputs): array
{
    [$quantity, $scale, $unitPrice, $rounding] = $inputs;
    return ["--quantity=$quantity", "--scale=$scale", "--unit-price-irr=$unitPrice", "--rounding=$rounding"];
}

/** Independent machine-integer oracle for small positive denominators and products that fit. */
function smallOracle(int $quantity, int $scale, int $price, string $mode): string
{
    $product = $quantity * $price;
    $floor = intdiv($product, $scale);
    $leftover = $product % $scale;
    $aboveHalf = 2 * $leftover > $scale;
    $atHalf = 2 * $leftover === $scale;
    $up = match ($mode) {
        'floor', 'toward_zero' => false,
        'ceiling', 'away_from_zero' => $leftover > 0,
        'half_away_from_zero' => $aboveHalf || $atHalf,
        'half_even' => $aboveHalf || ($atHalf && $floor % 2 === 1),
    };
    return (string) ($floor + (int) $up);
}

$modes = ['toward_zero', 'away_from_zero', 'floor', 'ceiling', 'half_away_from_zero', 'half_even'];
same($modes, Preview::ROUNDING_MODES, 'Published rounding choices');
$checks = 0;
for ($quantity = 0; $quantity <= 16; ++$quantity) {
    for ($scale = 1; $scale <= 13; ++$scale) {
        for ($price = 0; $price <= 12; ++$price) {
            foreach ($modes as $mode) {
                $inputs = [(string) $quantity, (string) $scale, (string) $price, $mode];
                same(wirePreview($inputs, smallOracle($quantity, $scale, $price, $mode)),
                    Preview::calculate(...$inputs), "Oracle $quantity × $price / $scale with $mode");
                ++$checks;
            }
        }
    }
}

$max = '9223372036854775807';
$almost = '9223372036854775806';
$below = '9223372036854775805';
$samples = [
    [['1536', '1024', '101', 'half_even'], '152'],
    [['1', '3', '1', 'toward_zero'], '0'],
    [['1', '3', '1', 'ceiling'], '1'],
    [['7', '2', '1', 'half_even'], '4'],
    [['9', '2', '1', 'half_even'], '4'],
    [['9', '2', '1', 'half_away_from_zero'], '5'],
    [['0', $max, $max, 'ceiling'], '0'],
    [[$max, '1', '0', 'away_from_zero'], '0'],
    [[$max, $max, $max, 'ceiling'], $max],
    [['9007199254740993', '1', '1', 'floor'], '9007199254740993'],
    [['9007199254740993', '2', '1', 'half_even'], '4503599627370496'],
    [[$max, '2', '1', 'half_even'], '4611686018427387904'],
    [['9007199254740993', '1000000000', '123456789', 'floor'], '1111999897873516'],
    [['9007199254740993', '1000000000', '123456789', 'ceiling'], '1111999897873517'],
    // (max - 1)^2 / (max - 2) is max + 1/(max - 2).
    [[$almost, $below, $almost, 'floor'], $max],
    [[$almost, $below, $almost, 'half_even'], $max],
    // max × (max - 2) / (max - 1) is (max - 1) - 1/(max - 1).
    [[$max, $almost, $below, 'floor'], $below],
    [[$max, $almost, $below, 'half_even'], $almost],
];
$hash = hash_init('sha256');
foreach ($samples as [$inputs, $expected]) {
    $preview = wirePreview($inputs, $expected);
    same($preview, Preview::calculate(...$inputs), 'Large or named boundary');
    $expectedWire = jsonReport('available', null, $preview);
    [$exit, $json] = cli(flags($inputs));
    same([0, $expectedWire], [$exit, $json], 'CLI exact result and canonical serialization');
    hash_update($hash, $json);
}

foreach (['', '01', '-0', '-1', '+1', '1.0', '1e3', '1,000', '۱', ' 1', "1\n", "1\0", "1\xff",
    str_repeat('9', 20), 1, 1.0, null, false, ['1']] as $bad) {
    foreach (['quantity', 'scale', 'unit_price'] as $index => $field) {
        $inputs = ['1', '1', '1', 'half_even'];
        $inputs[$index] = $bad;
        rejects(InvalidArgumentException::class, 'invalid_' . $field, $inputs);
    }
}
foreach (['', 'nearest', 'FLOOR', 'half_even ', null, false, 1, []] as $bad) {
    rejects(InvalidArgumentException::class, 'invalid_rounding', ['0', '1', '0', $bad]);
}
foreach ([
    [InvalidArgumentException::class, 'invalid_scale', ['0', '0', '0', 'floor']],
    [OverflowException::class, 'quantity_out_of_range', ['9223372036854775808', '1', '0', 'floor']],
    [OverflowException::class, 'scale_out_of_range', ['0', '9223372036854775808', '0', 'floor']],
    [OverflowException::class, 'unit_price_out_of_range', ['0', '1', '9223372036854775808', 'floor']],
    [OverflowException::class, 'charge_out_of_range', [$almost, $below, $almost, 'ceiling']],
    [OverflowException::class, 'charge_out_of_range', [$max, '1', $max, 'floor']],
] as [$class, $reason, $inputs]) {
    rejects($class, $reason, $inputs);
    [$exit, $json] = cli(flags($inputs));
    same([$class === OverflowException::class ? 3 : 2, jsonReport('rejected', $reason)], [$exit, $json], 'CLI rejection has no partial result');
    hash_update($hash, $json);
}

[$exit, $help] = cli(['--help']);
same(0, $exit, 'Help exit');
foreach (['--quantity=', '--scale=', '--unit-price-irr=', '--rounding=', ...$modes] as $documented) {
    same(true, str_contains($help, $documented), 'Help includes ' . $documented);
}
$sample = ['1536', '1024', '101', 'half_even'];
same([0, jsonReport('available', null, wirePreview($sample, '152'))],
    cli(array_reverse(flags($sample))), 'Flag order is immaterial');
foreach ([
    [[], 'invalid_arguments'],
    [['--help', '--quantity=1'], 'invalid_arguments'],
    [['--quantity', '1', '--scale=1', '--unit-price-irr=1'], 'invalid_arguments'],
    [['--quantity=1', '--quantity=0', '--unit-price-irr=1', '--rounding=ceiling'], 'invalid_arguments'],
    [['--quantity=1', '--scale=1', '--unit-price-irr=1', '--fixture-user=private-fixture-value'], 'invalid_arguments'],
    [['--quantity=' . str_repeat('9', 65), '--scale=1', '--unit-price-irr=1', '--rounding=ceiling'], 'invalid_arguments'],
    [flags(['01', '1', '1', 'floor']), 'invalid_quantity'],
    [flags(['1', '1', '1', 'private-fixture-value']), 'invalid_rounding'],
    [flags(['1', '1', '1.5', 'floor']), 'invalid_unit_price'],
] as [$options, $reason]) {
    same([2, jsonReport('rejected', $reason)], cli($options), 'CLI rejects malformed input without echoing it');
}

if (($argv[1] ?? null) === '--benchmark') {
    $timings = [];
    for ($batch = 0; $batch <= 7; ++$batch) {
        $start = hrtime(true);
        for ($i = 0; $i < 1000; ++$i) {
            Preview::calculate($max, $almost, $below, 'half_even');
        }
        if ($batch > 0) {
            $timings[] = (hrtime(true) - $start) / 1000000;
        }
    }
    sort($timings);
    printf("Wide rational preview: %.1f µs/op median (%.1f–%.1f).\n", $timings[3], min($timings), max($timings));
}
printf("CORE-037 passed on PHP %s (%d independent oracle cases, %d named results and CLI rejections).\n",
    PHP_VERSION, $checks, count($samples));
printf("CLI parity digest %s\n", hash_final($hash));
