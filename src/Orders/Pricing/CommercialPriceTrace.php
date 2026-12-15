<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Quotes\QuoteSnapshot;
use InvalidArgumentException;

/** Compares already-scoped price evidence. The supplied adjustments are comparison inputs. */
final class CommercialPriceTrace
{
    /**
     * An observation has a source token, its unit and an optional canonical Money amount.
     * Nested stage observations belong to the supplied offer. Each separate record has its own scope.
     *
     * @param array{scope: ScopeRef, kind: 'fixed'|'custom', offer_ref?: string, revision?: string, quote_ref?: string,
     *     source?: string, unit?: string, amount?: Money|null} $offer
     * @param list<array{key: string, source: string, change: ExactRatio|Money, rounding?: string,
     *     observed?: array{source?: string, unit?: string, amount?: Money|null}}> $adjustments
     * @param array{scope: ScopeRef, ref?: string, quote_ref?: string, payment_ref?: string, source?: string, unit?: string,
     *     amount?: Money|null, wallet?: Money|null, external?: Money|null}|null $checkout
     * @param array{scope: ScopeRef, ref?: string, checkout_ref?: string, source?: string, unit?: string,
     *     amount?: Money|null}|null $payment
     * @return array{schema_version: int, state: string, scope: ScopeRef, kind: string, offer_ref: ?string,
     *     catalog_revision: ?string, as_of: string, quote_ref: ?string, checkout_ref: ?string, payment_ref: ?string,
     *     first_divergent_stage: ?string, first_unverified_stage: ?string, stages: list<array>}
     */
    public static function inspect(
        ScopeRef $scope,
        array $offer,
        array $adjustments,
        ?QuoteSnapshot $quote,
        ?array $checkout,
        ?array $payment,
        DateTimeImmutable $asOf,
    ): array {
        if ($scope->kind !== ScopeRef::KIND_STORE || !in_array($offer['kind'] ?? null, ['fixed', 'custom'], true)) {
            throw new InvalidArgumentException('A price trace requires a store scope and an offer kind.');
        }
        if (!array_is_list($adjustments) || count($adjustments) > ExactRatio::MAX_FACTORS) {
            throw new InvalidArgumentException('Price adjustments must be a bounded list.');
        }
        self::assertScope($scope, $offer);
        $quote?->assertScope($scope);
        foreach ([$checkout, $payment] as $record) {
            if ($record !== null) {
                self::assertScope($scope, $record);
            }
        }

        $offerRef = self::token($offer['offer_ref'] ?? null);
        $revision = self::token($offer['revision'] ?? null);
        $expectedQuoteRef = self::token($offer['quote_ref'] ?? null);
        $stages = [];
        $offerEvidence = self::observation('offer', $offer, null);
        if ($offerRef === null || $revision === null) {
            $offerEvidence['state'] = 'unknown';
            $offerEvidence['reason'] = 'offer_identity_unavailable';
        }
        $stages[] = $offerEvidence;
        $expected = $offerEvidence['state'] === 'observed' ? $offerEvidence['observed'] : null;
        $reserved = array_fill_keys(['offer', 'quote', 'checkout', 'funding', 'payment'], true);
        foreach ($adjustments as $step) {
            if (!is_array($step) || ($key = self::token($step['key'] ?? null)) === null || isset($reserved[$key])) {
                throw new InvalidArgumentException('Price stage keys must be distinct.');
            }
            $reserved[$key] = true;
            $change = $step['change'] ?? null;
            $rounding = $step['rounding'] ?? null;
            if ($change instanceof ExactRatio) {
                if (!is_string($rounding)) {
                    throw new InvalidArgumentException('A price ratio requires explicit rounding.');
                }
                $adjusted = $change->multiply($expected ?? Money::irr('0'), $rounding);
            } elseif ($change instanceof Money && $rounding === null) {
                $adjusted = $expected?->add($change);
            } else {
                throw new InvalidArgumentException('A price adjustment requires exact money or a rounded ratio.');
            }
            $source = self::token($step['source'] ?? null);
            $expected = $source === null || $expected === null ? null : $adjusted;
            if ($expected !== null && $expected->compare(Money::irr('0')) < 0) {
                throw new InvalidArgumentException('Supplied adjustments produce a negative price.');
            }
            $observed = $step['observed'] ?? [];
            if (!is_array($observed)) {
                throw new InvalidArgumentException('A price stage observation must be an array.');
            }
            $stage = self::observation($key, $observed, $expected);
            if ($source === null || $expected === null) {
                $stage['state'] = 'unknown';
                $stage['reason'] = $source === null ? 'adjustment_source_unavailable' : 'prior_basis_unavailable';
            }
            $stages[] = $stage + ['calculation_source' => $source];
        }

        $quoteReason = self::quoteReason($quote, $expectedQuoteRef, $offerRef, $revision, $asOf);
        $quoteEvidence = self::observation('quote', ['source' => 'quote_snapshot', 'unit' => Money::CURRENCY,
            'amount' => $quote?->total], $expected);
        if ($quoteReason !== null || $expected === null) {
            $quoteEvidence['state'] = 'unknown';
            $quoteEvidence['reason'] = $quoteReason ?? 'prior_basis_unavailable';
        }
        $stages[] = $quoteEvidence + ['offer_ref' => $quote?->offerRef, 'catalog_revision' => $quote?->catalogRevision,
            'issued_at' => $quote?->issuedAt, 'expires_at' => $quote?->expiresAt];
        $quoteBasis = $quoteReason === null ? $quoteEvidence['observed'] : null;
        $verifiedQuoteRef = $quoteBasis !== null ? $quote?->quoteRef : null;

        $checkoutCandidate = self::token($checkout['ref'] ?? null);
        $checkoutLink = self::token($checkout['quote_ref'] ?? null);
        $checkoutPaymentRef = self::token($checkout['payment_ref'] ?? null);
        $checkoutEvidence = self::observation('checkout', $checkout ?? [], $quoteBasis);
        if ($checkoutCandidate === null || $checkoutLink === null || $verifiedQuoteRef === null) {
            $checkoutEvidence['state'] = 'unknown';
            $checkoutEvidence['reason'] = 'checkout_link_unavailable';
        } elseif ($checkoutLink !== $verifiedQuoteRef) {
            $checkoutEvidence['state'] = 'divergent';
            $checkoutEvidence['reason'] = 'checkout_quote_conflict';
        }
        $stages[] = $checkoutEvidence + ['linked_quote_ref' => $checkoutLink, 'linked_payment_ref' => $checkoutPaymentRef];
        $checkoutRef = $checkoutLink !== null && $checkoutLink === $verifiedQuoteRef ? $checkoutCandidate : null;

        $wallet = self::amount($checkout['wallet'] ?? null);
        $external = self::amount($checkout['external'] ?? null);
        $checkoutTotal = $checkoutEvidence['observed'];
        $split = $checkoutRef !== null && $checkoutTotal !== null && $wallet !== null && $external !== null
            ? $wallet->add($external) : null;
        $funding = self::observation('funding', ['source' => $checkoutEvidence['source'], 'unit' => $checkoutEvidence['unit'],
            'amount' => $split], $checkoutTotal);
        $stages[] = $funding + ['wallet' => $split !== null ? $wallet : null, 'external' => $split !== null ? $external : null];

        $paymentCandidate = self::token($payment['ref'] ?? null);
        $paymentLink = self::token($payment['checkout_ref'] ?? null);
        $paymentEvidence = self::observation('payment', $payment ?? [], $funding['state'] === 'equal' ? $external : null);
        if ($paymentCandidate === null || $paymentLink === null || $checkoutRef === null || $checkoutPaymentRef === null) {
            $paymentEvidence['state'] = 'unknown';
            $paymentEvidence['reason'] = 'payment_link_unavailable';
        } elseif ($paymentLink !== $checkoutRef || $paymentCandidate !== $checkoutPaymentRef) {
            $paymentEvidence['state'] = 'divergent';
            $paymentEvidence['reason'] = 'payment_checkout_conflict';
        } elseif ($funding['state'] !== 'equal') {
            $paymentEvidence['state'] = 'unknown';
            $paymentEvidence['reason'] = 'funding_basis_unavailable';
        }
        $stages[] = $paymentEvidence + ['linked_checkout_ref' => $paymentLink];

        $firstDivergence = $firstGap = null;
        foreach ($stages as $stage) {
            if ($stage['state'] === 'divergent') {
                $firstDivergence ??= $stage['key'];
            } elseif ($stage['state'] === 'unknown') {
                $firstGap ??= $stage['key'];
            }
        }
        return [
            'schema_version' => 1, 'state' => $firstDivergence !== null ? 'divergent' : ($firstGap === null ? 'verified' : 'unknown'),
            'scope' => $scope, 'kind' => $offer['kind'], 'offer_ref' => $offerRef, 'catalog_revision' => $revision,
            'as_of' => $asOf->format(DATE_ATOM),
            'quote_ref' => $quote?->quoteRef, 'checkout_ref' => $checkoutCandidate, 'payment_ref' => $paymentCandidate,
            'first_divergent_stage' => $firstDivergence, 'first_unverified_stage' => $firstGap, 'stages' => $stages,
        ];
    }

    private static function quoteReason(?QuoteSnapshot $quote, ?string $quoteRef, ?string $offerRef, ?string $revision,
        DateTimeImmutable $asOf): ?string
    {
        if ($quote === null || $quoteRef === null || $offerRef === null || $revision === null) {
            return 'quote_identity_unavailable';
        }
        if ($quote->quoteRef !== $quoteRef || $quote->offerRef !== $offerRef) {
            return 'quote_reference_conflict';
        }
        if ($quote->catalogRevision !== $revision) {
            return 'quote_revision_changed';
        }
        $time = $asOf->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $expired = $quote->expiryReachedAt($time);
        if ($expired === null) {
            return 'quote_expiry_unavailable';
        }
        return $expired || $time < $quote->issuedAt ? 'quote_outside_observed_window' : null;
    }

    /** @return array{key: string, state: string, reason: ?string, source: ?string, unit: ?string, expected: ?Money, observed: ?Money} */
    private static function observation(string $key, array $record, ?Money $expected): array
    {
        $source = self::token($record['source'] ?? null);
        $unit = self::token($record['unit'] ?? null);
        $amount = self::amount($record['amount'] ?? null);
        $reason = $source === null ? 'source_unavailable' : ($unit === Money::CURRENCY ? null : 'unit_unverified');
        $observed = $reason === null ? $amount : null;
        $reason ??= $observed === null ? 'amount_unavailable' : null;
        $state = 'unknown';
        if ($observed !== null) {
            $state = $expected === null ? 'observed' : ($observed->compare($expected) === 0 ? 'equal' : 'divergent');
            $reason = $state === 'divergent' ? 'amount_differs' : null;
        }
        return compact('key', 'state', 'reason', 'source', 'unit', 'expected', 'observed');
    }

    private static function amount(mixed $value): ?Money
    {
        if ($value !== null && (!$value instanceof Money || $value->compare(Money::irr('0')) < 0)) {
            throw new InvalidArgumentException('Price observations require nonnegative canonical money.');
        }
        return $value;
    }

    private static function assertScope(ScopeRef $scope, array $row): void
    {
        if (!(($row['scope'] ?? null) instanceof ScopeRef)) {
            throw new InvalidArgumentException('Price evidence requires explicit scope.');
        }
        $scope->assertSame($row['scope']);
    }

    private static function token(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 191 && preg_match('/\A[^\p{Z}\p{Cc}]+\z/u', $value) === 1 ? $value : null;
    }
}
