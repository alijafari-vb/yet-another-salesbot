<?php

declare(strict_types=1);

namespace Faoxima\Orders\Catalog;

use Faoxima\Orders\Pricing\CatalogDisplayPrice;
use Faoxima\Services\Subscriptions\RawPlanTerms;

/** Presents already-selected legacy catalog rows for the two existing read paths. */
final class CatalogReadView
{
    /** @return array{price: float|int, base_price: float, traffic_gb: float, time_days: int} */
    public static function forMiniApp(array $row, array $panel, string $role, int $discount): array
    {
        $pricing = CatalogDisplayPrice::forMiniApp($row, $panel, $role, $discount);
        return $pricing + OfferPresentation::miniAppTerms(RawPlanTerms::fromRow($row));
    }

    /** @return array{amount: mixed, terms: list<string>} */
    public static function forTelegram(array $row, array $panel, ?string $role, mixed $discount, bool $showPrice): array
    {
        $amount = CatalogDisplayPrice::forTelegram($row, $panel, $role, $discount);
        return [
            'amount' => $amount,
            'terms' => OfferPresentation::telegramTerms(RawPlanTerms::fromRow($row), $showPrice),
        ];
    }
}
