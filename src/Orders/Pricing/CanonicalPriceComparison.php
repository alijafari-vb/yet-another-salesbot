<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\Money;
use InvalidArgumentException;

/** Compares two caller-specified rounding schedules over synthetic canonical inputs. */
final class CanonicalPriceComparison
{
    /**
     * @param list<array{ratio: ExactRatio, rounding: string}> $stages
     * @return array{initial: Money, stages: list<array{ratio: ExactRatio, rounding: string, amount: Money}>,
     *     final_rounding: string, staged: Money, single_round: Money, comparison: int}
     */
    public static function compare(Money $initial, array $stages, mixed $finalRounding): array
    {
        if (!array_is_list($stages) || count($stages) > ExactRatio::MAX_FACTORS) {
            throw new InvalidArgumentException('Adjustment stages must be a bounded list.');
        }

        $ratios = [];
        $trace = [];
        $staged = $initial;
        foreach ($stages as $stage) {
            if (!is_array($stage) || count($stage) !== 2 || !(($stage['ratio'] ?? null) instanceof ExactRatio)
                || !is_string($stage['rounding'] ?? null)) {
                throw new InvalidArgumentException('Each stage requires a ratio and an explicit rounding mode.');
            }
            $ratio = $stage['ratio'];
            $rounding = $stage['rounding'];
            $staged = $ratio->multiply($staged, $rounding);
            $ratios[] = $ratio;
            $trace[] = ['ratio' => $ratio, 'rounding' => $rounding, 'amount' => $staged];
        }

        $single = ExactRatio::multiplyAll($initial, $ratios, $finalRounding);
        return [
            'initial' => $initial,
            'stages' => $trace,
            'final_rounding' => $finalRounding,
            'staged' => $staged,
            'single_round' => $single,
            'comparison' => $staged->compare($single),
        ];
    }
}
