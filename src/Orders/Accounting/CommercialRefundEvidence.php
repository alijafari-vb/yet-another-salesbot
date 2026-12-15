<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use DateTimeImmutable;
use Faoxima\Core\Money\ExactInteger;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Services\Fulfillment\RefundAmountCalculation;
use InvalidArgumentException;

/** Describes attributed funding, observed service bounds and recorded settlements for one supplied cycle. */
final class CommercialRefundEvidence
{
    private const MAX_RECORDS = 64;

    /**
     * Money observations are canonical IRR when their unit and source are present. Source tokens are opaque.
     * The selected cycle, component attribution and observation freshness come from the caller's evidence.
     *
     * @param array{scope: ScopeRef, invoice_ref?: string, cycle_ref?: string, payment_ref?: string,
     *     source?: string, unit?: string, amount?: Money|null} $cycle
     * @param list<array{scope: ScopeRef, ref?: string, invoice_ref?: string, cycle_ref?: string, payment_ref?: string,
     *     kind: 'renewal'|'extra', attribution: 'attributed'|'excluded'|'unknown', source?: string,
     *     unit?: string, amount?: Money|null}> $components
     * @param array{scope: ScopeRef, invoice_ref?: string, cycle_ref?: string, source?: string, observed_at?: DateTimeImmutable,
     *     freshness?: 'current'|'stale'|'unknown', traffic?: array, time?: array}|null $service
     * @param list<array{scope: ScopeRef, ref?: string, invoice_ref?: string, cycle_ref?: string, source?: string,
     *     unit?: string, amount?: Money|null}> $settlements
     * @param array{source: string, basis: Money, rounding: string}|null $comparison
     * @return array{schema_version: int, state: string, scope: ScopeRef, as_of: string, cycle: array, components: list<array>,
     *     funded_total: ?Money, service: array, recorded_settlements: list<array>, settlement_state: string,
     *     comparison: ?array, comparison_reason: ?string}
     */
    public static function inspect(
        ScopeRef $scope,
        array $cycle,
        array $components,
        ?array $service,
        array $settlements,
        DateTimeImmutable $asOf,
        ?array $comparison = null,
    ): array {
        if ($scope->kind !== ScopeRef::KIND_STORE || !array_is_list($components) || !array_is_list($settlements)
            || count($components) > self::MAX_RECORDS || count($settlements) > self::MAX_RECORDS) {
            throw new InvalidArgumentException('Refund evidence requires store scope and bounded record lists.');
        }
        self::assertScope($scope, $cycle);
        $invoiceRef = self::token($cycle['invoice_ref'] ?? null);
        $cycleRef = self::token($cycle['cycle_ref'] ?? null);
        $paymentRef = self::token($cycle['payment_ref'] ?? null);
        $original = self::amountEvidence($cycle) + ['invoice_ref' => $invoiceRef, 'cycle_ref' => $cycleRef, 'payment_ref' => $paymentRef];
        $identityKnown = $invoiceRef !== null && $cycleRef !== null;
        if (!$identityKnown || $paymentRef === null) {
            $original['state'] = 'unknown';
            $original['reason'] = 'funded_cycle_identity_unavailable';
        }

        $attributed = [];
        $seen = [];
        $funded = $original['state'] === 'verified' ? $original['amount'] : null;
        $fundingState = $original['state'];
        foreach ($components as $component) {
            self::assertScope($scope, $component);
            $kind = $component['kind'] ?? null;
            $attribution = $component['attribution'] ?? null;
            if (!in_array($kind, ['renewal', 'extra'], true) || !in_array($attribution, ['attributed', 'excluded', 'unknown'], true)) {
                throw new InvalidArgumentException('A refund component requires an explicit kind and attribution.');
            }
            $row = self::amountEvidence($component) + self::references($component) + ['kind' => $kind, 'attribution' => $attribution];
            $row['payment_ref'] = self::token($component['payment_ref'] ?? null);
            $duplicate = $row['ref'] !== null && isset($seen[$row['ref']]);
            if ($row['ref'] !== null) {
                $seen[$row['ref']] = true;
            }
            if ($duplicate) {
                $row['state'] = 'conflict';
                $row['reason'] = 'duplicate_component';
            } elseif ($attribution === 'excluded') {
                $row['state'] = 'excluded';
                $row['reason'] = 'excluded_by_supplied_attribution';
            } elseif ($attribution === 'attributed' && $identityKnown && self::differentCycle($row, $invoiceRef, $cycleRef)) {
                $row['state'] = 'conflict';
                $row['reason'] = 'component_cycle_conflict';
            } elseif (!$identityKnown || $attribution === 'unknown' || $row['ref'] === null || $row['payment_ref'] === null
                || $row['invoice_ref'] === null || $row['cycle_ref'] === null) {
                $row['state'] = 'unknown';
                $row['reason'] = 'component_attribution_unavailable';
            }
            $attributed[] = $row;
            if ($row['state'] === 'verified') {
                $funded = $funded?->add($row['amount']);
            } elseif ($row['state'] !== 'excluded') {
                $funded = null;
                $fundingState = $row['state'] === 'conflict' ? 'conflict' : $fundingState;
                if ($fundingState === 'verified') {
                    $fundingState = 'unknown';
                }
            }
        }

        $observed = self::service($scope, $service, $invoiceRef, $cycleRef, $asOf);
        $recorded = [];
        $seen = [];
        $settlementState = $settlements === [] ? 'none_supplied' : 'verified';
        foreach ($settlements as $settlement) {
            self::assertScope($scope, $settlement);
            $row = self::amountEvidence($settlement) + self::references($settlement);
            $duplicate = $row['ref'] !== null && isset($seen[$row['ref']]);
            if ($duplicate || ($identityKnown && self::differentCycle($row, $invoiceRef, $cycleRef))) {
                $row['state'] = 'conflict';
                $row['reason'] = $duplicate ? 'duplicate_settlement' : 'settlement_cycle_conflict';
            } elseif (!$identityKnown || $row['ref'] === null || $row['invoice_ref'] === null || $row['cycle_ref'] === null) {
                $row['state'] = 'unknown';
                $row['reason'] = 'settlement_link_unavailable';
            }
            if ($row['ref'] !== null) {
                $seen[$row['ref']] = true;
            }
            if ($row['state'] === 'conflict' || $settlementState === 'verified') {
                $settlementState = $row['state'];
            }
            $recorded[] = $row;
        }

        [$calculated, $comparisonReason] = self::comparison($comparison, $funded, $observed);
        $state = $fundingState === 'conflict' || $observed['state'] === 'conflict' ? 'conflict'
            : ($funded !== null && $observed['state'] === 'verified' ? 'verified' : 'unknown');
        return ['schema_version' => 1, 'state' => $state, 'scope' => $scope, 'as_of' => $asOf->format(DATE_ATOM),
            'cycle' => $original, 'components' => $attributed,
            'funded_total' => $funded, 'service' => $observed, 'recorded_settlements' => $recorded, 'settlement_state' => $settlementState,
            'comparison' => $calculated, 'comparison_reason' => $comparisonReason];
    }

    private static function service(ScopeRef $scope, ?array $observed, ?string $invoiceRef, ?string $cycleRef,
        DateTimeImmutable $asOf): array
    {
        if ($observed !== null) {
            self::assertScope($scope, $observed);
        }
        $row = self::references($observed ?? []);
        $source = self::token($observed['source'] ?? null);
        $time = $observed['observed_at'] ?? null;
        if ($time !== null && !$time instanceof DateTimeImmutable) {
            throw new InvalidArgumentException('Service observation time must be immutable.');
        }
        $freshness = $observed['freshness'] ?? 'unknown';
        if (!in_array($freshness, ['current', 'stale', 'unknown'], true)) {
            throw new InvalidArgumentException('Unsupported service observation freshness.');
        }
        $traffic = self::dimension($observed['traffic'] ?? null, 'bytes');
        $duration = self::dimension($observed['time'] ?? null, 'seconds');
        $state = 'unknown';
        if ($invoiceRef !== null && $cycleRef !== null && self::differentCycle($row, $invoiceRef, $cycleRef)) {
            $state = 'conflict';
            $reason = 'observation_cycle_conflict';
        } elseif ($source === null || $time === null || $invoiceRef === null || $cycleRef === null
            || $row['invoice_ref'] === null || $row['cycle_ref'] === null) {
            $reason = 'service_observation_unavailable';
        } elseif ($time > $asOf) {
            $state = 'conflict';
            $reason = 'observation_after_as_of';
        } elseif ($freshness !== 'current') {
            $reason = $freshness === 'stale' ? 'service_observation_stale' : 'observation_freshness_unknown';
        } elseif ($traffic['state'] === 'unknown' || $duration['state'] === 'unknown') {
            $reason = 'service_bound_unavailable';
        } else {
            $state = 'verified';
            $reason = null;
        }
        return $row + ['state' => $state, 'reason' => $reason, 'source' => $source, 'freshness' => $freshness,
            'observed_at' => $time?->format(DATE_ATOM), 'traffic' => $traffic, 'time' => $duration];
    }

    /** An explicit unbounded observation supplies no fraction. Unknown bounds cannot enter the calculation. */
    private static function dimension(?array $data, string $unit): array
    {
        $state = $data['state'] ?? 'unknown';
        $recordedUnit = self::token($data['unit'] ?? null);
        if (!in_array($state, ['known', 'unbounded', 'unknown'], true)) {
            throw new InvalidArgumentException('Unsupported service bound state.');
        }
        if ($recordedUnit !== $unit || $state === 'unknown') {
            return ['state' => 'unknown', 'unit' => $recordedUnit, 'bound' => null];
        }
        if ($state === 'unbounded') {
            if (isset($data['remaining']) || isset($data['total'])) {
                throw new InvalidArgumentException('An unbounded observation cannot supply finite quantities.');
            }
            return ['state' => $state, 'unit' => $unit, 'bound' => null];
        }
        $remaining = ExactInteger::parse($data['remaining'] ?? null);
        $total = ExactInteger::parse($data['total'] ?? null);
        $zero = ExactInteger::parse('0');
        if ($total->compare($zero) <= 0 || $remaining->compare($zero) < 0 || $remaining->compare($total) > 0) {
            throw new InvalidArgumentException('A finite service bound requires positive total and remaining within it.');
        }
        return ['state' => $state, 'unit' => $unit, 'bound' => ['remaining' => (string) $remaining, 'total' => (string) $total]];
    }

    private static function comparison(?array $input, ?Money $funded, array $service): array
    {
        if ($input === null) {
            return [null, 'comparison_not_requested'];
        }
        $source = self::token($input['source'] ?? null);
        $basis = $input['basis'] ?? null;
        $rounding = $input['rounding'] ?? null;
        if ($source === null || !$basis instanceof Money || $basis->compare(Money::irr('0')) < 0 || !is_string($rounding)) {
            throw new InvalidArgumentException('An explicit comparison requires source, nonnegative money and rounding.');
        }
        if ($funded === null || $service['state'] !== 'verified') {
            return [null, 'funding_or_observation_unavailable'];
        }
        if ($basis->compare($funded) > 0) {
            return [null, 'comparison_basis_exceeds_attributed_funding'];
        }
        $values = RefundAmountCalculation::compareVerified($basis, $service['traffic']['bound'], $service['time']['bound'], $rounding);
        return [['source' => $source, 'basis' => $basis, 'rounding' => $rounding, 'amount' => $values['exact']], null];
    }

    private static function references(array $record): array
    {
        return ['ref' => self::token($record['ref'] ?? null), 'invoice_ref' => self::token($record['invoice_ref'] ?? null),
            'cycle_ref' => self::token($record['cycle_ref'] ?? null)];
    }

    private static function differentCycle(array $row, string $invoiceRef, string $cycleRef): bool
    {
        return ($row['invoice_ref'] !== null && $row['invoice_ref'] !== $invoiceRef)
            || ($row['cycle_ref'] !== null && $row['cycle_ref'] !== $cycleRef);
    }

    private static function amountEvidence(array $record): array
    {
        $source = self::token($record['source'] ?? null);
        $unit = self::token($record['unit'] ?? null);
        $amount = $record['amount'] ?? null;
        if ($amount !== null && (!$amount instanceof Money || $amount->compare(Money::irr('0')) < 0)) {
            throw new InvalidArgumentException('Refund observations require nonnegative canonical money.');
        }
        $reason = $source === null ? 'source_unavailable' : ($unit === Money::CURRENCY ? null : 'unit_unverified');
        $reason ??= $amount === null ? 'amount_unavailable' : null;
        return ['state' => $reason === null ? 'verified' : 'unknown', 'reason' => $reason, 'source' => $source,
            'unit' => $unit, 'amount' => $reason === null ? $amount : null];
    }

    private static function assertScope(ScopeRef $scope, mixed $row): void
    {
        if (!is_array($row) || !(($row['scope'] ?? null) instanceof ScopeRef)) {
            throw new InvalidArgumentException('Refund evidence requires explicit scope.');
        }
        $scope->assertSame($row['scope']);
    }

    private static function token(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 191 && preg_match('/\A[^\p{Z}\p{Cc}]+\z/u', $value) === 1 ? $value : null;
    }
}
