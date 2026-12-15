<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use DateTimeImmutable;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Orders\Pricing\CommercialPriceTrace;
use Faoxima\Orders\Quotes\QuoteSnapshot;
use Faoxima\Payments\Fulfillment\PaymentPolicy;
use InvalidArgumentException;
use OverflowException;

/** Projects caller-authorized native rows and independently supplied provenance into CORE-055. */
final class CommercialRecordedEvidence
{
    private const SOURCE_KEYS = ['checkout', 'payment', 'journal', 'payment_checkouts', 'invoice', 'history'];
    private const MAX_QUOTES = 64;

    /**
     * Each source is an already-authorized list of up to two native associative rows from one caller-owned snapshot.
     * Two rows signal ambiguity. A null or omitted source is unavailable. An empty list is an observed absence.
     * The checkout and payment witnesses bind their native IDs, scope, owner, unit and observation time.
     * A quote witness also binds checkout, quote, offer and original revision. The runtime checkout does not establish that link by itself.
     *
     * @param array<string, list<array>|null> $rows
     * @param array{units?: array, pricing?: array, refund?: array, cost?: array} $evidence See CORE-056 handoff for nested contracts.
     * @return array{schema_version: int, scope: ScopeRef, checkout_ref: string, as_of: string, checkout: array,
     *     payment: array, invoice: array, original_price: array, price: array, refund: array, cost: array}
     */
    public static function inspect(
        ScopeRef $scope,
        string $owner,
        string $checkoutRef,
        DateTimeImmutable $asOf,
        array $rows,
        array $evidence = [],
    ): array {
        if ($scope->kind !== ScopeRef::KIND_STORE || self::token($owner) === null || self::token($checkoutRef) === null
            || array_diff(array_keys($rows), self::SOURCE_KEYS) !== []) {
            throw new InvalidArgumentException('Recorded commercial evidence requires store scope, owner and exact checkout.');
        }
        foreach ($rows as $list) {
            if ($list !== null && (!is_array($list) || !array_is_list($list) || count($list) > 2
                || array_filter($list, 'is_array') !== $list)) {
                throw new InvalidArgumentException('A native source must be a bounded row list.');
            }
        }

        [$checkout, $checkoutState] = self::single($rows['checkout'] ?? null, 'checkout');
        if ($checkout !== null && (($checkout['checkout_id'] ?? null) !== $checkoutRef || ($checkout['id_user'] ?? null) !== $owner)) {
            $checkout = null;
            $checkoutState = self::state('conflict', 'checkout_identity_conflict');
        }
        if ($checkout === null) {
            $unknown = self::state('unknown', 'checkout_unavailable');
            return self::envelope($scope, $checkoutRef, $asOf, $checkoutState, $unknown, $unknown, $unknown,
                $unknown + ['trace' => null, 'quote_revisions' => []], $unknown + ['evidence' => null], $unknown + ['evidence' => null]);
        }

        $units = $evidence['units'] ?? [];
        $checkoutWitness = self::witness($units['checkout_order'] ?? null, $scope, $owner, $checkoutRef, $asOf);
        $checkoutAmount = self::amount($checkout['final_price'] ?? null, $checkoutWitness);
        $wallet = self::amount($checkout['wallet_amount'] ?? null, $checkoutWitness);
        $external = self::amount($checkout['external_amount'] ?? null, $checkoutWitness);
        $funding = self::funding($checkoutAmount['money'], $wallet['money'], $external['money']);
        $operation = self::token($checkout['operation'] ?? null);
        $paymentRef = self::token($checkout['payment_order_id'] ?? null);
        $checkoutState += ['ref' => $checkoutRef, 'operation' => $operation, 'payment_ref' => $paymentRef,
            'status' => self::token($checkout['status'] ?? null), 'recorded_at' => self::epoch($checkout['created_at'] ?? null),
            'amount' => $checkoutAmount, 'wallet' => $wallet, 'external' => $external, 'funding' => $funding];
        $payment = self::payment($rows, $checkout, $scope, $owner, $asOf, $units['Payment_report'] ?? null);
        [$invoice, $history] = self::invoice($rows, $checkout, $scope, $owner, $asOf, $units['invoice_sales_history'] ?? null);
        $price = self::price($evidence['pricing'] ?? null, $scope, $owner, $asOf, $checkoutState, $payment);
        $refund = self::refund($evidence['refund'] ?? null, $scope, $asOf, $invoice, $checkoutState, $payment);
        $cost = self::cost($evidence['cost'] ?? null, $scope, $checkoutRef, $asOf, $checkoutAmount);
        return self::envelope($scope, $checkoutRef, $asOf, $checkoutState, $payment, $invoice, $history, $price, $refund, $cost);
    }

    private static function payment(array $rows, array $checkout, ScopeRef $scope, string $owner, DateTimeImmutable $asOf, ?array $unit): array
    {
        $ref = self::token($checkout['payment_order_id'] ?? null);
        $op = self::token($checkout['operation'] ?? null);
        $key = self::text($checkout['op_key'] ?? null, 2000);
        if ($ref === null || $op === null || $key === null) {
            return self::state('unknown', 'original_payment_link_unavailable');
        }
        [$keyOperation, $keyTarget] = Checkout::keyParts($key);
        if ($keyOperation !== $op || $keyTarget === '' || !in_array($op, Checkout::operations(), true)
            || (($checkout['settle_order_id'] ?? '') !== '' && $checkout['settle_order_id'] !== $ref)) {
            return self::state('conflict', 'checkout_operation_or_settlement_conflict');
        }
        [$candidate, $candidateState] = self::single($rows['payment_checkouts'] ?? null, 'payment_checkout');
        [$report, $reportState] = self::single($rows['payment'] ?? null, 'payment_report');
        [$journal, $journalState] = self::single($rows['journal'] ?? null, 'payment_journal');
        foreach ([$candidateState, $reportState, $journalState] as $sourceState) {
            if ($sourceState['state'] === 'conflict') {
                return $sourceState + ['order_ref' => $ref];
            }
        }
        foreach ([[$candidate, $candidateState], [$report, $reportState], [$journal, $journalState]] as [$record, $sourceState]) {
            if ($record === null) {
                return $sourceState + ['order_ref' => $ref];
            }
        }

        $reportId = self::databaseId($report['id'] ?? null);
        $journalId = self::databaseId($journal['id'] ?? null);
        $boundId = self::databaseId($journal['payment_report_id'] ?? null);
        if (($candidate['checkout_id'] ?? null) !== $checkout['checkout_id'] || ($candidate['id_user'] ?? null) !== $owner
            || ($candidate['payment_order_id'] ?? null) !== $ref || ($report['id_order'] ?? null) !== $ref
            || ($report['id_user'] ?? null) !== $owner || ($report['id_invoice'] ?? null) !== $key
            || ($journal['id_order'] ?? null) !== $ref || ($journal['operation_type'] ?? null) !== $op
            || ($boundId !== null && $reportId !== null && $boundId !== $reportId)) {
            return self::state('conflict', 'payment_record_link_conflict') + ['order_ref' => $ref];
        }
        if ($reportId === null || $journalId === null || $boundId === null) {
            return self::state('unknown', 'exact_report_journal_link_unavailable') + ['order_ref' => $ref];
        }
        $amount = self::amount($report['price'] ?? null, self::witness($unit, $scope, $owner, $reportId, $asOf));
        $reportStatus = self::token($report['payment_Status'] ?? null);
        $state = match (true) {
            $reportStatus !== 'paid' => self::state('unknown', 'payment_confirmation_unavailable'),
            $amount['state'] !== 'verified' => self::state($amount['state'], $amount['reason']),
            default => self::state('verified'),
        };
        $reportTime = $report['time'] ?? null;
        $recordedAt = is_string($reportTime) ? PaymentPolicy::paymentCreatedAt($reportTime) : null;
        return $state + ['order_ref' => $ref, 'report_ref' => $reportId, 'journal_ref' => $journalId, 'report_status' => $reportStatus,
            'journal_status' => self::token($journal['state'] ?? null),
            'report_created_at' => self::epoch($recordedAt), 'journal_created_at' => self::epoch($journal['created_at'] ?? null),
            'journal_completed_at' => self::epoch($journal['completed_at'] ?? null), 'amount' => $amount];
    }

    private static function invoice(array $rows, array $checkout, ScopeRef $scope, string $owner,
        DateTimeImmutable $asOf, ?array $unit): array
    {
        $meta = self::meta($checkout['meta'] ?? null);
        $ref = self::token($meta['invoice_id'] ?? null);
        $panel = self::text($meta['invoice_panel'] ?? null);
        [$invoice, $state] = self::single($rows['invoice'] ?? null, 'invoice');
        if ($ref === null || $panel === null) {
            $state = self::state('unknown', 'checkout_invoice_link_unavailable');
            return [$state, $state];
        }
        if ($invoice !== null && (($invoice['id_invoice'] ?? null) !== $ref || ($invoice['id_user'] ?? null) !== $owner
                || ($invoice['Service_location'] ?? null) !== $panel)) {
            $state = self::state('conflict', 'invoice_identity_conflict');
        }
        if ($state['state'] === 'conflict') {
            return [$state, self::state('unknown', 'invoice_link_unavailable')];
        }
        [$history, $historicalState] = self::single($rows['history'] ?? null, 'invoice_history');
        if ($history !== null) {
            if (($history['id_invoice'] ?? null) !== $ref || ($history['id_user'] ?? null) !== $owner) {
                $historicalState = self::state('conflict', 'invoice_history_identity_conflict');
            } else {
                $amount = self::amount($history['price_product'] ?? null, self::witness($unit, $scope, $owner, $ref, $asOf));
                $historicalState = self::state($amount['state'], $amount['reason']) + ['invoice_ref' => $ref, 'amount' => $amount,
                    'settled_at' => self::epoch($history['settled_at'] ?? null)];
            }
        }
        return [$invoice === null ? $state : $state + ['ref' => $ref, 'panel' => $panel], $historicalState];
    }

    private static function price(?array $pricing, ScopeRef $scope, string $owner, DateTimeImmutable $asOf,
        array $checkout, array $payment): array
    {
        $binding = $pricing['binding'] ?? null;
        $kind = $pricing['kind'] ?? null;
        $quotes = $pricing['quotes'] ?? [];
        $revisionSources = $pricing['revision_sources'] ?? [];
        if (!is_array($quotes) || !array_is_list($quotes) || count($quotes) > self::MAX_QUOTES
            || !is_array($revisionSources) || count($revisionSources) > self::MAX_QUOTES) {
            throw new InvalidArgumentException('Quote observations and their sources must be bounded.');
        }
        if ($binding === null) {
            return self::state('unknown', 'recorded_quote_binding_unavailable') + ['trace' => null, 'quote_revisions' => []];
        }
        $proof = self::source($binding, $scope, $owner, $checkout['ref'], $asOf);
        $quoteRef = self::token($binding['quote_ref'] ?? null);
        $offerRef = self::token($binding['offer_ref'] ?? null);
        $revision = self::token($binding['catalog_revision'] ?? null);
        if ($proof['state'] !== 'verified' || $quoteRef === null || $offerRef === null || $revision === null
            || !in_array($kind, ['fixed', 'custom'], true)) {
            $state = $proof['state'] === 'verified' ? self::state('unknown', 'recorded_quote_binding_incomplete') : $proof;
            return $state + ['trace' => null, 'quote_revisions' => []];
        }
        $selected = null;
        $revisions = [];
        foreach ($quotes as $quote) {
            if (!$quote instanceof QuoteSnapshot) {
                throw new InvalidArgumentException('Quote observations must use the admitted quote type.');
            }
            $quote->assertScope($scope);
            $original = $quote->quoteRef === $quoteRef;
            $issued = new DateTimeImmutable($quote->issuedAt);
            if ($original) {
                if ($selected !== null || $quote->offerRef !== $offerRef || $quote->catalogRevision !== $revision) {
                    return self::state('conflict', 'original_quote_binding_conflict') + ['trace' => null, 'quote_revisions' => []];
                }
                if ($issued > $proof['observed_at']) {
                    return self::state('conflict', 'original_quote_binding_predates_issue') + ['trace' => null, 'quote_revisions' => []];
                }
                $selected = $quote;
            }
            if ($quote->offerRef !== $offerRef || $issued > $asOf) {
                continue;
            }
            $observation = $original ? $proof : self::source($revisionSources[$quote->quoteRef] ?? [], $scope, $owner, $quote->quoteRef, $asOf);
            if ($observation['state'] !== 'verified' || $issued > $observation['observed_at']) {
                continue;
            }
            if (isset($revisions[$quote->quoteRef])) {
                return self::state('conflict', 'quote_revision_observation_ambiguous') + ['trace' => null, 'quote_revisions' => []];
            }
            $revisions[$quote->quoteRef] = ['quote_ref' => $quote->quoteRef, 'revision' => $quote->catalogRevision,
                'issued_at' => $quote->issuedAt, 'amount' => $quote->total, 'original' => $original];
        }
        usort($revisions, static fn (array $a, array $b): int => [$a['issued_at'], $a['quote_ref']] <=> [$b['issued_at'], $b['quote_ref']]);
        $base = $pricing['base'] ?? [];
        $offer = ['scope' => $scope, 'kind' => $kind, 'offer_ref' => $offerRef, 'revision' => $revision, 'quote_ref' => $quoteRef];
        $initial = self::state('unknown', 'price_source_unavailable');
        if ($base !== []) {
            $baseProof = self::source($base, $scope, $owner, $quoteRef, $asOf);
            $initial = self::amount($baseProof['state'] === 'verified' ? ($base['amount'] ?? null) : null,
                $baseProof + ['unit' => self::token($base['unit'] ?? null)]);
            $offer += self::traceAmount($initial);
        }
        $splitUsable = $checkout['funding']['reason'] !== 'funding_sum_out_of_range';
        $linkedCheckout = ['scope' => $scope, 'ref' => $checkout['ref'], 'quote_ref' => $quoteRef, 'payment_ref' => $checkout['payment_ref'],
            'wallet' => $splitUsable ? $checkout['wallet']['money'] : null,
            'external' => $splitUsable ? $checkout['external']['money'] : null] + self::traceAmount($checkout['amount']);
        $linkedPayment = $payment['state'] !== 'verified' ? null : ['scope' => $scope, 'ref' => $payment['order_ref'],
            'checkout_ref' => $checkout['ref']] + self::traceAmount($payment['amount']);
        $trace = CommercialPriceTrace::inspect($scope, $offer, $pricing['adjustments'] ?? [], $selected, $linkedCheckout, $linkedPayment, $asOf);
        $state = $splitUsable ? self::state($trace['state'], $trace['first_divergent_stage'] ?? $trace['first_unverified_stage'])
            : self::state('conflict', 'funding_sum_out_of_range');
        return $state
            + ['binding_source' => $proof['source'], 'initial_evidence' => $initial, 'trace' => $trace, 'quote_revisions' => $revisions];
    }

    private static function refund(?array $input, ScopeRef $scope, DateTimeImmutable $asOf, array $invoice, array $checkout, array $payment): array
    {
        if ($input === null || $invoice['state'] !== 'verified' || $payment['state'] !== 'verified') {
            return self::state('unknown', 'attributed_funding_or_invoice_unavailable') + ['evidence' => null];
        }
        $funding = $checkout['funding'];
        if ($funding['state'] !== 'verified') {
            return self::state($funding['state'], $funding['reason']) + ['evidence' => null];
        }
        if ($payment['amount']['money']->compare($checkout['external']['money']) !== 0) {
            return self::state('conflict', 'external_funding_amount_conflict') + ['evidence' => null];
        }
        $cycle = $input['cycle'] ?? [];
        if (($cycle['invoice_ref'] ?? null) !== $invoice['ref'] || ($cycle['payment_ref'] ?? null) !== $payment['order_ref']) {
            $reason = !isset($cycle['invoice_ref'], $cycle['payment_ref'])
                ? self::state('unknown', 'refund_cycle_link_unavailable') : self::state('conflict', 'refund_cycle_link_conflict');
            return $reason + ['evidence' => null];
        }
        $report = CommercialRefundEvidence::inspect($scope, $cycle, $input['components'] ?? [], $input['service'] ?? null,
            $input['settlements'] ?? [], $asOf, $input['comparison'] ?? null);
        return self::state($report['state'], $report['comparison_reason']) + ['evidence' => $report];
    }

    private static function cost(?array $input, ScopeRef $scope, string $checkoutRef, DateTimeImmutable $asOf, array $price): array
    {
        if ($input === null) {
            return self::state('unknown', 'independent_cost_evidence_unavailable') + ['evidence' => null];
        }
        $facts = $input['facts'] ?? [];
        if (!is_array($facts) || array_key_exists('price', $facts)) {
            throw new InvalidArgumentException('Cost inputs supply the cost facts. Recorded price comes from checkout evidence.');
        }
        if ($price['money'] !== null) {
            $facts['price'] = ['scope' => $scope, 'reference' => $checkoutRef, 'source_ref' => $checkoutRef,
                'source' => $price['source'], 'unit' => Money::CURRENCY, 'amount' => $price['money'],
                'effective_at' => new DateTimeImmutable($price['observed_at'])];
        }
        $report = CommercialCostEvidence::inspect($scope, $checkoutRef, $asOf, $facts, $input['scenario'] ?? null);
        return self::state($report['state'], $report['unresolved_facts'] === [] ? null : 'cost_or_price_basis_unavailable')
            + ['evidence' => $report];
    }

    /** The trust in the witness comes from its issuing caller. This adapter enforces its exact associations. */
    private static function source(array $fact, ScopeRef $scope, string $owner, string $ref, DateTimeImmutable $asOf): array
    {
        $source = self::token($fact['source'] ?? null);
        $date = $fact['observed_at'] ?? null;
        if (!(($fact['scope'] ?? null) instanceof ScopeRef) || $source === null || !$date instanceof DateTimeImmutable
            || !isset($fact['owner'], $fact['ref'])) {
            return self::state('unknown', 'source_provenance_unavailable');
        }
        if (!$scope->equals($fact['scope']) || $fact['owner'] !== $owner || $fact['ref'] !== $ref) {
            return self::state('conflict', 'source_binding_conflict');
        }
        if ($date > $asOf) {
            return self::state('unknown', 'source_observed_after_as_of');
        }
        return self::state('verified') + ['source' => $source, 'observed_at' => $date];
    }

    private static function witness(?array $unit, ScopeRef $scope, string $owner, string $ref, DateTimeImmutable $asOf): array
    {
        return self::source($unit ?? [], $scope, $owner, $ref, $asOf) + ['unit' => self::token($unit['unit'] ?? null)];
    }

    private static function amount(mixed $value, array $witness): array
    {
        $raw = is_int($value) ? (string) $value : $value;
        $raw = is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]{0,18})(?:\.[0-9]{1,18})?\z/', $raw) === 1 ? $raw : null;
        $value = ['recorded' => $raw, 'unit' => $witness['unit'] ?? null, 'source' => $witness['source'] ?? null,
            'observed_at' => ($witness['observed_at'] ?? null)?->format(DATE_ATOM), 'money' => null];
        if ($witness['state'] !== 'verified') {
            return self::state($witness['state'], $witness['reason']) + $value;
        }
        $unit = $value['unit'];
        if (!in_array($unit, ['IRR', 'toman_v1'], true)) {
            return self::state('unknown', 'amount_unit_unverified') + $value;
        }
        if ($raw === null) {
            return self::state('unknown', 'amount_invalid_or_unavailable') + $value;
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        if (strlen($fraction) > ($unit === 'toman_v1' ? 1 : 0)) {
            return self::state('unknown', 'amount_not_exact_in_rial') + $value;
        }
        $rial = $unit === 'toman_v1' ? ltrim($whole . ($fraction === '' ? '0' : $fraction), '0') : $whole;
        try {
            $value['money'] = Money::irr($rial === '' ? '0' : $rial);
        } catch (OverflowException) {
            return self::state('unknown', 'amount_out_of_range') + $value;
        }
        return self::state('verified') + $value;
    }

    private static function funding(?Money $total, ?Money $wallet, ?Money $external): array
    {
        if ($total === null || $wallet === null || $external === null) {
            return self::state('unknown', 'funding_amount_unavailable');
        }
        try {
            $sum = $wallet->add($external);
        } catch (OverflowException) {
            return self::state('conflict', 'funding_sum_out_of_range');
        }
        return $sum->compare($total) === 0 ? self::state('verified') : self::state('conflict', 'funding_amount_conflict');
    }

    private static function traceAmount(array $value): array
    {
        return ['source' => $value['source'], 'unit' => $value['money'] === null ? null : Money::CURRENCY, 'amount' => $value['money']];
    }

    private static function single(?array $rows, string $source): array
    {
        return match (count($rows ?? [])) {
            1 => [$rows[0], self::state('verified')],
            2 => [null, self::state('conflict', $source . '_ambiguous')],
            default => [null, self::state('unknown', $source . ($rows === null ? '_unavailable' : '_absent'))],
        };
    }

    private static function envelope(ScopeRef $scope, string $checkoutRef, DateTimeImmutable $asOf, array $checkout, array $payment,
        array $invoice, array $history, array $price, array $refund, array $cost): array
    {
        return ['schema_version' => 1, 'scope' => $scope, 'checkout_ref' => $checkoutRef, 'as_of' => $asOf->format(DATE_ATOM),
            'checkout' => $checkout, 'payment' => $payment, 'invoice' => $invoice, 'original_price' => $history,
            'price' => $price, 'refund' => $refund, 'cost' => $cost];
    }

    private static function state(string $state, ?string $reason = null): array
    {
        return compact('state', 'reason');
    }

    private static function meta(mixed $value): array
    {
        return is_string($value) && strlen($value) <= 65535 ? Checkout::meta(['meta' => $value]) : [];
    }

    private static function epoch(mixed $value): ?string
    {
        $text = is_int($value) ? (string) $value : $value;
        return is_string($text) && preg_match('/\A[1-9][0-9]{0,9}\z/', $text) === 1 ? gmdate(DATE_ATOM, (int) $text) : null;
    }

    private static function databaseId(mixed $value): ?string
    {
        $text = is_int($value) ? (string) $value : $value;
        return is_string($text) && preg_match('/\A[1-9][0-9]{0,19}\z/', $text) === 1 ? $text : null;
    }

    private static function token(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= 200 && preg_match('/\A[^\p{Cc}\p{Z}]+\z/u', $value) === 1 ? $value : null;
    }

    private static function text(mixed $value, int $maxBytes = 1200): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= $maxBytes && preg_match('/\A[^\p{Cc}]+\z/u', $value) === 1 ? $value : null;
    }
}
