<?php

declare(strict_types=1);

namespace Faoxima\Orders\Catalog;

use Faoxima\Orders\Pricing\PlanPrices;
use InvalidArgumentException;
use JsonSerializable;

/** One channel's ordered quote display evidence at an explicit fixture revision and time. */
final readonly class QuoteDisplaySnapshot implements JsonSerializable
{
    /** @var list<QuoteDisplayLine> */
    public array $lines;

    /** @param list<QuoteDisplayLine> $lines */
    public function __construct(
        public string $fixtureRef,
        public string $catalogRevision,
        public string $channel,
        public string $role,
        public int $capturedAt,
        public int $asOf,
        array $lines,
    ) {
        QuoteDisplayLine::validateRef($fixtureRef);
        QuoteDisplayLine::validateRef($catalogRevision);
        if (!in_array($channel, ['telegram', 'mini_app'], true) || !isset(PlanPrices::GROUPS[$role])
            || $capturedAt <= 0 || $asOf < $capturedAt) {
            throw new InvalidArgumentException('Invalid fixture channel, role or time context.');
        }
        if ($lines === [] || !array_is_list($lines)) {
            throw new InvalidArgumentException('A snapshot requires an ordered list of observations.');
        }

        $seen = [];
        $copy = [];
        foreach ($lines as $line) {
            if (!$line instanceof QuoteDisplayLine || $line->catalogRevision !== $catalogRevision
                || $line->channel !== $channel || $line->role !== $role || $line->capturedAt !== $capturedAt) {
                throw new InvalidArgumentException('Observation does not match the fixture context.');
            }
            if (isset($seen[$line->offerRef])) {
                throw new InvalidArgumentException('Duplicate offer observation.');
            }
            $seen[$line->offerRef] = true;
            $copy[] = $line;
        }
        $this->lines = $copy;
    }

    public function jsonSerialize(): array
    {
        return [
            'schema_version' => 1,
            'kind' => 'quote_display',
            'fixture_ref' => $this->fixtureRef,
            'catalog_revision' => $this->catalogRevision,
            'channel' => $this->channel,
            'role' => $this->role,
            'captured_at' => $this->capturedAt,
            'as_of' => $this->asOf,
            'lines' => $this->lines,
        ];
    }

    public function toJson(): string
    {
        return json_encode($this, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
