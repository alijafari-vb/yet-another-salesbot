<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use DateTimeImmutable;
use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\IrrDisplay;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Pricing\CostPricePreview;
use InvalidArgumentException;

/** Compares supplied dated costs and a recorded price for the exact same scoped record. */
final class CommercialCostEvidence
{
    private const COST_FIELDS = ['direct_cost', 'overhead', 'fee'];

    /**
     * Each fact has its own source record, source unit and effective time. Canonical amounts may be zero.
     * A fact is comparable only when its explicit reference and scope agree with the requested record.
     *
     * @param string $reference Exact opaque record reference, validated without scalar coercion.
     * @param array<string, array{scope: ScopeRef, reference?: string, source_ref?: string, source?: string,
     *     unit?: string, amount?: Money|null, effective_at?: DateTimeImmutable}> $facts
     * @param array{mode: string, rate_bp: string, increment_toman: string}|null $scenario
     * @return array{schema_version: int, state: string, scope: ScopeRef, reference: string, as_of: string,
     *     facts: array<string, array>, unresolved_facts: list<string>, cost_basis: ?Money, price: ?Money,
     *     difference: ?Money, margin: ?ExactRatio, margin_reason: ?string, scenario: ?array, scenario_reason: ?string}
     */
    public static function inspect(
        ScopeRef $scope,
        mixed $reference,
        DateTimeImmutable $asOf,
        array $facts,
        ?array $scenario = null,
    ): array {
        $fields = ['price', ...self::COST_FIELDS];
        if ($scope->kind !== ScopeRef::KIND_STORE || self::token($reference) === null
            || array_diff(array_keys($facts), $fields) !== []) {
            throw new InvalidArgumentException('Cost evidence requires store scope, a record reference and named facts.');
        }
        $findings = [];
        $unresolved = [];
        $state = 'verified';
        foreach ($fields as $field) {
            $row = $facts[$field] ?? null;
            if ($row !== null) {
                if (!is_array($row) || !(($row['scope'] ?? null) instanceof ScopeRef)) {
                    throw new InvalidArgumentException('Recorded cost facts require explicit scope.');
                }
                $scope->assertSame($row['scope']);
            }
            $fact = self::fact($row ?? [], $reference, $asOf);
            $findings[$field] = $fact;
            if ($fact['state'] !== 'verified') {
                $unresolved[] = $field;
                $state = $fact['state'] === 'conflict' ? 'conflict' : ($state === 'verified' ? 'unknown' : $state);
            }
        }
        $cost = null;
        if (array_intersect($unresolved, self::COST_FIELDS) === []) {
            $cost = $findings['direct_cost']['amount']->add($findings['overhead']['amount'])->add($findings['fee']['amount']);
        }
        $price = $findings['price']['amount'];
        $difference = $cost !== null ? $price?->subtract($cost) : null;
        $margin = null;
        $marginReason = null;
        if ($difference === null) {
            $marginReason = 'comparison_basis_unavailable';
        } elseif ((string) $price->amountMinor === '0') {
            $marginReason = 'zero_price';
        } else {
            $margin = ExactRatio::fromStrings((string) $difference->amountMinor, (string) $price->amountMinor);
        }

        [$preview, $previewReason] = self::preview($scenario, $findings, $cost);
        return [
            'schema_version' => 1, 'state' => $state, 'scope' => $scope, 'reference' => $reference, 'as_of' => $asOf->format(DATE_ATOM),
            'facts' => $findings, 'unresolved_facts' => $unresolved, 'cost_basis' => $cost, 'price' => $price,
            'difference' => $difference, 'margin' => $margin, 'margin_reason' => $marginReason,
            'scenario' => $preview, 'scenario_reason' => $previewReason,
        ];
    }

    private static function fact(array $row, string $reference, DateTimeImmutable $asOf): array
    {
        $source = self::token($row['source'] ?? null);
        $sourceRef = self::token($row['source_ref'] ?? null);
        $record = self::token($row['reference'] ?? null);
        $unit = self::token($row['unit'] ?? null);
        $effectiveAt = $row['effective_at'] ?? null;
        $amount = $row['amount'] ?? null;
        if (($effectiveAt !== null && !$effectiveAt instanceof DateTimeImmutable)
            || ($amount !== null && (!$amount instanceof Money || $amount->compare(Money::irr('0')) < 0))) {
            throw new InvalidArgumentException('Cost facts require immutable time and nonnegative canonical money.');
        }
        $state = 'unknown';
        if ($record !== null && $record !== $reference) {
            $state = 'conflict';
            $reason = 'record_reference_conflict';
        } elseif ($record === null || $source === null || $sourceRef === null || $effectiveAt === null) {
            $reason = 'provenance_unavailable';
        } elseif ($unit !== Money::CURRENCY) {
            $reason = 'unit_unverified';
        } elseif ($effectiveAt > $asOf) {
            $reason = 'fact_after_as_of';
        } elseif ($amount === null) {
            $reason = 'amount_unavailable';
        } else {
            $state = 'verified';
            $reason = null;
        }
        return ['state' => $state, 'reason' => $reason, 'reference' => $record, 'source' => $source, 'source_ref' => $sourceRef,
            'unit' => $unit, 'effective_at' => $effectiveAt?->format(DATE_ATOM), 'amount' => $state === 'verified' ? $amount : null];
    }

    private static function preview(?array $parameters, array $facts, ?Money $cost): array
    {
        if ($parameters === null) {
            return [null, 'scenario_not_requested'];
        }
        foreach (['mode', 'rate_bp', 'increment_toman'] as $field) {
            if (!is_string($parameters[$field] ?? null)) {
                throw new InvalidArgumentException('An explicit cost scenario requires mode, rate and increment.');
            }
        }
        if ($cost === null) {
            return [null, 'cost_basis_unavailable'];
        }
        $direct = IrrDisplay::tomanV1($facts['direct_cost']['amount']);
        $other = IrrDisplay::tomanV1($cost->subtract($facts['direct_cost']['amount']));
        if (str_contains($direct, '.') || str_contains($other, '.')) {
            return [null, 'whole_toman_basis_required'];
        }
        return [CostPricePreview::calculate($direct, $other, $parameters['mode'], $parameters['rate_bp'], $parameters['increment_toman']), null];
    }

    private static function token(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 191 && preg_match('/\A[^\p{Z}\p{Cc}]+\z/u', $value) === 1 ? $value : null;
    }
}
