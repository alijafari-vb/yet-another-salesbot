<?php

declare(strict_types=1);

namespace Faoxima\Orders\Catalog;

/** An offline artifact renderer for synthetic review. */
final class QuoteDisplayPreview
{
    public static function render(QuoteDisplaySnapshot ...$snapshots): string
    {
        $sections = '';
        foreach ($snapshots as $snapshot) {
            $channel = $snapshot->channel === 'telegram' ? 'Telegram' : 'Mini App';
            $role = match ($snapshot->role) {
                'f' => 'Customer',
                'n' => 'Reseller',
                'n2' => 'Advanced reseller',
            };
            $captured = gmdate('Y-m-d H:i:s', $snapshot->capturedAt) . ' UTC';
            $asOf = gmdate('Y-m-d H:i:s', $snapshot->asOf) . ' UTC';
            $revision = self::escape($snapshot->catalogRevision);
            $fixture = self::escape($snapshot->fixtureRef);
            $cards = '';
            foreach ($snapshot->lines as $line) {
                $cards .= self::card($line);
            }

            $sections .= <<<HTML
                <section class="capture">
                  <header class="capture-header">
                    <h2>$channel <span>$role</span></h2>
                    <dl class="context"><div><dt>Fixture</dt><dd>$fixture</dd></div><div><dt>Revision</dt><dd>$revision</dd></div>
                      <div><dt>Captured</dt><dd>$captured</dd></div><div><dt>As of</dt><dd>$asOf</dd></div></dl>
                  </header>
                  <ul class="offers">$cards</ul>
                </section>
                HTML;
        }

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Quote display preview</title>
            <style>
            :root { color-scheme: light; font-family: system-ui, sans-serif; color: #172839; background: #edf2f5; }
            * { box-sizing: border-box; }
            body { margin: 0; }
            main { max-width: 76rem; margin: auto; padding: clamp(1rem, 3vw, 2.5rem); }
            h1, h2, h3, p, dl, dd { margin: 0; }
            h1 { font-size: clamp(1.75rem, 4vw, 2.5rem); letter-spacing: -.035em; }
            main > header p { margin: .55rem 0 1.75rem; color: #435668; }
            .capture { margin-block: 1.25rem; border: 1px solid #c8d6df; border-radius: 1rem; background: white; }
            .capture-header { padding: 1.1rem; border-bottom: 1px solid #dce5eb; }
            h2 { font-size: 1.25rem; margin-bottom: .65rem; }
            h2 span { color: #435668; font-size: .9rem; font-weight: 500; margin-inline-start: .45rem; }
            .context { display: flex; flex-wrap: wrap; gap: .6rem 1.4rem; }
            dt { color: #435668; font-size: .83rem; }
            dd { overflow-wrap: anywhere; }
            .offers { list-style: none; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
                gap: .75rem; margin: 0; padding: 1.1rem; }
            .offer { padding: .85rem; border: 1px solid #d1dce4; border-radius: .75rem; background: #f7fafb; min-width: 0; }
            h3, .amount { overflow-wrap: anywhere; }
            .amount { font-size: 1.18rem; font-weight: 650; }
            .price { min-height: 3.75rem; margin-block: .6rem .5rem; }
            .price small { color: #435668; display: block; }
            .state { display: inline-block; border-radius: .4rem; padding: .16rem .45rem; background: #e6edf2;
                color: #2f4a5f; font-size: .82rem; font-weight: 650; }
            [data-state="finite"] .state, [data-state="free"] .state { color: #20553b; background: #dceddf; }
            [data-state="indicative"] .state { color: #634609; background: #f5e9c9; }
            .terms > div { display: flex; gap: .5rem; justify-content: space-between; padding-block: .33rem;
                border-top: 1px solid #dce5eb; }
            .terms dd { text-align: end; min-width: 0; white-space: pre-wrap; }
            </style>
            </head>
            <body>
            <main>
              <header><h1>Quote display preview</h1><p>Synthetic catalog evidence for display only.</p></header>
              $sections
            </main>
            </body>
            </html>
            HTML;
    }

    private static function card(QuoteDisplayLine $line): string
    {
        $raw = $line->rawTerms->toArray();
        $ref = self::escape($line->offerRef);
        $name = $raw['name_product'] ?? null;
        $title = is_string($name) && trim($name) !== '' ? self::escape($name) : $ref;
        $terms = '';
        foreach (['Volume_constraint' => 'Capacity constraint', 'Volume' => 'Recorded volume',
            'Volume_unit' => 'Recorded volume unit', 'Service_time' => 'Recorded duration'] as $field => $label) {
            $value = array_key_exists($field, $raw) ? self::scalar($raw[$field]) : 'Unrecorded';
            $terms .= "<div><dt>$label</dt><dd><bdi>$value</bdi></dd></div>";
        }
        $state = $line->priceState;
        $label = match ($state) {
            'finite' => 'Recorded amount',
            'free' => 'Explicit zero · free display',
            'indicative' => 'Indicative amount',
            'unavailable' => 'Offer unavailable',
            'unknown' => 'Amount unknown',
        };
        $price = '';
        if (in_array($state, ['finite', 'free', 'indicative'], true)) {
            $amount = self::scalar($line->amount);
            $unit = $line->amountUnit === null ? 'Unit unknown' : self::escape($line->amountUnit);
            $provenance = $line->amountProvenance === 'legacy_display' ? 'Legacy catalog display' : 'Explicit fixture observation';
            $price = "<div class=\"amount\"><bdi>$amount</bdi></div><small>$unit · $provenance</small>";
        }

        return <<<HTML
            <li class="offer" data-state="$state" data-offer="$ref">
              <h3><bdi>$title</bdi></h3>
              <div class="price"><span class="state">$label</span>$price</div>
              <dl class="terms">$terms</dl>
            </li>
            HTML;
    }

    private static function scalar(bool|int|float|string|null $value): string
    {
        return match (true) {
            $value === null => 'Null',
            $value === '' => 'Empty',
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            default => self::escape((string) $value),
        };
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
