<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DomainException;

final class LegacyManualReceiptHistory
{
    public static function receipts(string $id, int $billed, bool $paid, int $revision, array $events): array
    {
        if ($billed < 0 || $billed > ManualSales::MAX_PRICE) {
            throw new DomainException('legacy_amount_requires_review');
        }
        $price = $billed;
        foreach ($events as $event) {
            if ($event['action'] === 'price') {
                $price = self::amount($event['old_amount']);
                break;
            }
        }

        $open = null;
        $receipts = [];
        foreach ($events as $index => $event) {
            if ((int) $event['revision'] !== $index + 1) {
                throw new DomainException('legacy_journal_requires_review');
            }
            $key = "legacy:$id:{$event['revision']}";
            $amount = filter_var((string) $event['amount'], FILTER_VALIDATE_INT);
            $actor = (string) $event['actor_id'];
            if ($event['action'] === 'received' && $open === null && $amount === $price && $amount > 0) {
                $open = $key;
                $receipts[] = [$key, $amount, null, $actor, $event['reason'], $event['occurred_at']];
            } elseif ($event['action'] === 'reversed' && $open !== null && $amount === -$price) {
                $receipts[] = [$key, $price, $open, $actor, $event['reason'], $event['occurred_at']];
                $open = null;
            } elseif ($event['action'] === 'price' && $open === null && (string) $price === (string) $event['old_amount']) {
                $price = self::amount($event['new_amount']);
            } else {
                throw new DomainException('legacy_journal_requires_review');
            }
        }
        // A legacy payment flag by itself is insufficient to seed a monetary receipt.
        if ($billed > 0 && $paid && $events === [] && $revision === 0) {
            throw new DomainException('legacy_settlement_without_receipt');
        }
        // Zero-price legacy orders can have a settlement marker without a receipt.
        if (count($events) !== $revision || $price !== $billed || ($open !== null) !== ($billed > 0 && $paid)) {
            throw new DomainException('legacy_journal_requires_review');
        }

        return $receipts;
    }

    private static function amount(int|string|null $value): int
    {
        $amount = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => ManualSales::MAX_PRICE]]);
        if ($amount === false) {
            throw new DomainException('legacy_amount_requires_review');
        }
        return $amount;
    }
}
