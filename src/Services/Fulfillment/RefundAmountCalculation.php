<?php

declare(strict_types=1);

namespace Faoxima\Services\Fulfillment;

use Faoxima\Core\Money\ExactInteger;
use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\Money;
use InvalidArgumentException;

/** Arithmetic only. Attribution, evidence, approval and settlement belong to the caller. */
final class RefundAmountCalculation
{
    /** Evaluates the legacy expression on its already-attributed price and selected bounds. */
    public static function legacyRemaining(
        int|float $price,
        int $limit,
        int $expire,
        float $days,
        mixed $usedTraffic,
        int $now,
    ): int {
        $traffic = $limit > 0 ? max(0, min(1, ($limit - (int) $usedTraffic) / $limit)) : 1;
        $time = $expire <= 0 ? 1 : ($days > 0 ? max(0, min(1, ($expire - $now) / ($days * 86400))) : 0);
        return self::legacyFloor($price, $traffic, $time);
    }

    /**
     * Synthetic comparison over caller-verified bounds. Use the same unit within each bound
     * (seconds for time) and explicit null for a verified unbounded dimension.
     *
     * @param array{remaining: string, total: string}|null $traffic
     * @param array{remaining: string, total: string}|null $time
     * @return array{exact: Money, legacy_approximation: int, comparison: int}
     */
    public static function compareVerified(Money $amount, ?array $traffic, ?array $time, mixed $rounding): array
    {
        [$trafficRatio, $legacyTraffic] = self::verifiedFactor($traffic);
        [$timeRatio, $legacyTime] = self::verifiedFactor($time);
        $exact = ExactRatio::multiplyAll($amount, [$trafficRatio, $timeRatio], $rounding);

        // The native legacy approximation is evidence for comparison, never a Money input.
        $legacy = self::legacyFloor($amount->amountMinor->toInt(), $legacyTraffic, $legacyTime);
        return ['exact' => $exact, 'legacy_approximation' => $legacy, 'comparison' => $exact->amountMinor->toInt() <=> $legacy];
    }

    /** @return array{ExactRatio, int|float} */
    private static function verifiedFactor(?array $bounds): array
    {
        if ($bounds === null) {
            return [ExactRatio::fromStrings('1', '1'), 1];
        }
        if (count($bounds) !== 2) {
            throw new InvalidArgumentException('A bounded dimension requires remaining and total.');
        }
        $remaining = ExactInteger::parse($bounds['remaining'] ?? null);
        $total = ExactInteger::parse($bounds['total'] ?? null);
        $ratio = ExactRatio::fromStrings((string) $remaining, (string) $total);
        if ($remaining->compare(ExactInteger::parse('0')) < 0 || $remaining->compare($total) > 0) {
            throw new InvalidArgumentException('Remaining units must be within the verified bound.');
        }
        return [$ratio, max(0, min(1, $remaining->toInt() / $total->toInt()))];
    }

    private static function legacyFloor(int|float $price, int|float $traffic, int|float $time): int
    {
        return (int) floor($price * $traffic * $time);
    }
}
