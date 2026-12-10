<?php

declare(strict_types=1);

namespace Faoxima\Orders\Catalog;

use Faoxima\Orders\Pricing\PlanPrices;

/** Summarizes catalog metadata from the page and its already-loaded reference lists. */
final class CatalogCoverage
{
    public static function summarize(array $rows, array $categoryRemarks, array $panelTypeMap): array
    {
        $tiers = array_fill_keys(array_keys(PlanPrices::GROUPS), ['offered' => 0, 'override' => 0, 'base' => 0, 'unknown' => 0]);
        $category = ['matched' => 0, 'missing' => 0, 'unmatched' => 0];
        $location = $category + ['all' => 0];
        $categories = array_fill_keys(array_filter($categoryRemarks, 'is_string'), true);
        unset($panelTypeMap['/all']);
        $seenCategories = [];
        $seenLocations = [];
        $unknownAudience = 0;
        $overrideReview = 0;
        foreach ($rows as $row) {
            $groups = PlanPrices::audience($row['agent'] ?? null);
            $unknownAudience += (int) ($groups === []);

            $rawOverrides = $row['role_prices'] ?? null;
            $overrides = PlanPrices::overrides($row);
            $review = $overrides === [] && $rawOverrides !== null && trim((string) $rawOverrides) !== ''
                && !is_array(json_decode((string) $rawOverrides, true));
            foreach ($groups as $role) {
                ++$tiers[$role]['offered'];
                $override = $overrides[$role] ?? null;
                // This is the existing PlanPrices selection predicate. A non-finite selected
                // amount has an origin but cannot provide a reliable numeric display.
                $usesOverride = is_numeric($override) && $override >= 0;
                $review = $review || ($override !== null && $override !== '' && !self::isDisplayNumber($override));
                $origin = $usesOverride ? 'override' : 'base';
                $evidence = $usesOverride ? $override : ($row['price_product'] ?? null);
                ++$tiers[$role][self::isDisplayNumber($evidence) ? $origin : 'unknown'];
            }
            $overrideReview += (int) $review;

            self::references($row['category'] ?? null, $categories, $category, $seenCategories);
            $rawLocation = $row['Location'] ?? null;
            if ($rawLocation === '/all') {
                ++$location['all'];
            } else {
                self::references($rawLocation, $panelTypeMap, $location, $seenLocations);
            }
        }
        $category['matched'] = count($seenCategories);
        $location['matched'] = count($seenLocations);

        return [
            'shown' => count($rows),
            'tiers' => $tiers,
            'category' => $category,
            'location' => $location,
            'unknown_audience' => $unknownAudience,
            'override_review' => $overrideReview,
        ];
    }

    private static function isDisplayNumber(mixed $value): bool
    {
        return is_numeric($value) && $value >= 0 && is_finite((float) $value);
    }

    private static function references(mixed $raw, array $known, array &$summary, array &$seen): void
    {
        $tokens = array_filter(array_map('trim', explode(',', (string) $raw)), static fn (string $token): bool => $token !== '');
        if ($tokens === []) {
            ++$summary['missing'];
            return;
        }

        $unmatched = false;
        foreach ($tokens as $token) {
            if (array_key_exists($token, $known)) {
                $seen[$token] = true;
            } else {
                $unmatched = true;
            }
        }
        $summary['unmatched'] += (int) $unmatched;
    }
}
