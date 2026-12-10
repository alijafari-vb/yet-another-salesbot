<?php

declare(strict_types=1);

namespace Faoxima\Orders\Catalog;

use Faoxima\Services\Subscriptions\RawPlanTerms;
use InvalidArgumentException;
use JsonSerializable;

/** A display observation. The original amount and terms carry no authority to charge. */
final readonly class QuoteDisplayLine implements JsonSerializable
{
    private const TERM_FIELDS = ['Volume_constraint', 'Volume', 'Volume_unit', 'Service_time', 'name_product'];

    public string $priceState;

    public function __construct(
        public string $offerRef,
        public string $catalogRevision,
        public string $channel,
        public string $role,
        public int $capturedAt,
        public RawPlanTerms $rawTerms,
        public bool $available,
        public bool|int|float|string|null $amount,
        public ?string $amountUnit,
        public string $amountProvenance,
    ) {
        self::validateRef($offerRef);
        self::validateRef($catalogRevision);
        if (!in_array($amountProvenance, ['legacy_display', 'fixture_explicit', 'unknown'], true)
            || ($amountUnit !== null && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $amountUnit) !== 1)) {
            throw new InvalidArgumentException('Invalid amount provenance or unit.');
        }
        foreach ($rawTerms->toArray() as $value) {
            self::validateScalar($value);
        }
        self::validateScalar($amount);
        $this->priceState = $this->describePrice();
    }

    /** @internal Used for opaque fixture identifiers shared by the snapshot and its lines. */
    public static function validateRef(string $value): void
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid fixture reference.');
        }
    }

    public function jsonSerialize(): array
    {
        $raw = $this->rawTerms->toArray();
        $terms = [];
        foreach (self::TERM_FIELDS as $field) {
            if (array_key_exists($field, $raw)) {
                $terms[$field] = self::typed($raw[$field]);
            }
        }

        return [
            'offer_ref' => $this->offerRef,
            'raw_terms' => $terms === [] ? (object) [] : $terms,
            'available' => $this->available,
            'price' => [
                'state' => $this->priceState,
                'observed_amount' => self::typed($this->amount),
                'unit' => $this->amountUnit,
                'provenance' => $this->amountProvenance,
            ],
        ];
    }

    private function describePrice(): string
    {
        if (!$this->available) {
            return 'unavailable';
        }
        if ($this->amountProvenance === 'unknown') {
            return 'unknown';
        }
        $amount = $this->amount;
        $zero = match (true) {
            is_int($amount), is_float($amount) => $amount >= 0 ? $amount == 0 : null,
            is_string($amount) && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amount) === 1 =>
                strspn($amount, '0.') === strlen($amount),
            default => null,
        };
        if ($zero === null) {
            return 'unknown';
        }
        if ($this->amountProvenance === 'legacy_display' || $this->amountUnit === null) {
            return 'indicative';
        }

        return $zero ? 'free' : 'finite';
    }

    private static function validateScalar(bool|int|float|string|null $value): void
    {
        if ((is_float($value) && !is_finite($value)) || (is_string($value) && preg_match('//u', $value) !== 1)) {
            throw new InvalidArgumentException('Fixture values must be finite and valid UTF-8.');
        }
    }

    private static function typed(bool|int|float|string|null $value): array
    {
        // Decimal strings carry integer digits intact through JavaScript JSON parsers.
        return ['type' => get_debug_type($value), 'value' => is_int($value) ? (string) $value : $value];
    }
}
