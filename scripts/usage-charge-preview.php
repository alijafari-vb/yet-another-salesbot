<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Orders\Pricing\UsageChargePreview;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require_once dirname(__DIR__) . '/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

$args = $argv ?? [];
if (count($args) === 2 && $args[1] === '--help') {
    fwrite(STDOUT, <<<'HELP'
        Usage: php scripts/usage-charge-preview.php \
                 --quantity=N --scale=N --unit-price-irr=N --rounding=MODE

        Enter synthetic whole subunits, subunits per priced unit, and IRR per whole
        priced unit. Integers must use 1–19 ASCII digits with no leading zero
        except 0. Maximum 9223372036854775807. Scale must be positive.
        The charge is quantity × unit price / scale, rounded once to whole IRR.

        Modes: toward_zero, away_from_zero, floor, ceiling, half_away_from_zero, half_even.
        Exit 0 computed (or help), 2 invalid input, 3 exact-money range exceeded.
        HELP . "\n");
    exit(0);
}

$keys = ['--quantity', '--scale', '--unit-price-irr', '--rounding'];
$options = [];
$report = ['schema_version' => 1, 'state' => 'rejected', 'reason' => null, 'preview' => null];
$exit = 0;
try {
    if (count($args) !== count($keys) + 1) {
        throw new InvalidArgumentException('invalid_arguments');
    }
    foreach (array_slice($args, 1) as $argument) {
        if (strlen($argument) > 64 || !str_contains($argument, '=')) {
            throw new InvalidArgumentException('invalid_arguments');
        }
        [$name, $value] = explode('=', $argument, 2);
        if (!in_array($name, $keys, true) || array_key_exists($name, $options)) {
            throw new InvalidArgumentException('invalid_arguments');
        }
        $options[$name] = $value;
    }

    $report['preview'] = UsageChargePreview::calculate(
        $options['--quantity'],
        $options['--scale'],
        $options['--unit-price-irr'],
        $options['--rounding'],
    );
    $report['state'] = 'available';
} catch (InvalidArgumentException $error) {
    $report['reason'] = $error->getMessage();
    $exit = 2;
} catch (OverflowException $error) {
    $report['reason'] = $error->getMessage();
    $exit = 3;
}
fwrite(STDOUT, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
exit($exit);
