<?php

declare(strict_types=1);

namespace Faoxima\Orders\Quotes;

use Faoxima\Core\Money\IrrDisplay;
use Faoxima\Core\Scope\ScopeRef;

/** Internal presentation of canonical quote evidence for a caller-authorized scope. */
final class QuoteReadView
{
    /**
     * @return array{
     *     quote_ref: string, offer_ref: string, catalog_revision: string,
     *     issued_at: string, expires_at: ?string, as_of: string, expiry_reached: ?bool,
     *     total: array{amount_minor: string, currency: string, currency_spec_version: int},
     *     total_toman: string,
     *     lines: list<array{
     *         amount: array{amount_minor: string, currency: string, currency_spec_version: int},
     *         amount_toman: string, terms: list<array{key: string, value: ?string}>
     *     }>
     * }
     */
    public static function fromSnapshot(QuoteSnapshot $snapshot, ScopeRef $expectedScope, mixed $asOf): array
    {
        $snapshot->assertScope($expectedScope);
        $expiryReached = $snapshot->expiryReachedAt($asOf);

        $lines = [];
        foreach ($snapshot->lines as $line) {
            $lines[] = [
                'amount' => $line->amount->jsonSerialize(),
                'amount_toman' => IrrDisplay::tomanV1($line->amount),
                'terms' => $line->terms,
            ];
        }

        return [
            'quote_ref' => $snapshot->quoteRef,
            'offer_ref' => $snapshot->offerRef,
            'catalog_revision' => $snapshot->catalogRevision,
            'issued_at' => $snapshot->issuedAt,
            'expires_at' => $snapshot->expiresAt,
            'as_of' => $asOf,
            'expiry_reached' => $expiryReached,
            'total' => $snapshot->total->jsonSerialize(),
            'total_toman' => IrrDisplay::tomanV1($snapshot->total),
            'lines' => $lines,
        ];
    }
}
