<?php

declare(strict_types=1);

namespace Faoxima\Orders\Catalog;

use Faoxima\Services\Subscriptions\PlanLabel;
use Faoxima\Services\Subscriptions\RawPlanTerms;

/** Adapts the same raw catalog terms to the existing channel representations. */
final class OfferPresentation
{
    /** @return array{traffic_gb: float, time_days: int} */
    public static function miniAppTerms(RawPlanTerms $raw): array
    {
        $fields = $raw->toArray();

        return [
            'traffic_gb' => (float) ($fields['Volume_constraint'] ?? 0),
            'time_days' => (int) ($fields['Service_time'] ?? 0),
        ];
    }

    /** @return list<string> */
    public static function telegramTerms(RawPlanTerms $raw, bool $showPrice): array
    {
        $fields = $raw->toArray();

        return $showPrice ? PlanLabel::terms($fields) : [PlanLabel::offer($fields)];
    }
}
