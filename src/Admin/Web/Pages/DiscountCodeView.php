<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\Pagination;

/** Recorded lifecycle evidence for already-loaded admin rows, without eligibility checks. */
final class DiscountCodeView
{
    /** @return array{records: list<array>, expired: int, exhausted: int, unknown: int} */
    public static function summarize(array $rows, bool $gift, int $now): array
    {
        $summary = ['records' => [], 'expired' => 0, 'exhausted' => 0, 'unknown' => 0];
        foreach ($rows as $row) {
            $record = self::record($row, $gift, $now);
            $summary['records'][] = $record;
            $summary['expired'] += (int) ($record['expiryState'] === 'elapsed' || $record['storedExpired']);
            $summary['exhausted'] += (int) $record['exhausted'];
            $summary['unknown'] += (int) ($record['expiryState'] === 'unknown' || $record['cap'] === null || $record['used'] === null);
        }
        return $summary;
    }

    /** @return array{expiryState: string, expiry: ?int, cap: ?string, used: ?string, exhausted: bool, storedExpired: bool} */
    public static function record(array $row, bool $gift, int $now): array
    {
        $expiry = self::setting($row, $gift ? 'expire_at' : 'time', true);
        $cap = self::setting($row, $gift ? 'limituse' : 'limitDiscount', $gift);
        $used = self::digits($row[$gift ? 'limitused' : 'usedDiscount'] ?? null);
        // Keep calendar formatting within the four-digit Gregorian year range.
        $timestamp = $expiry !== null && self::compareDigits($expiry, '253402300799') <= 0 ? (int) $expiry : null;

        return [
            'expiryState' => match (true) {
                $timestamp === null => 'unknown',
                $timestamp === 0 => 'none',
                $timestamp <= $now => 'elapsed',
                default => 'scheduled',
            },
            'expiry' => $timestamp > 0 ? $timestamp : null,
            'cap' => $cap,
            'used' => $used,
            'exhausted' => $cap !== null && $cap !== '0' && $used !== null && self::compareDigits($used, $cap) >= 0,
            'storedExpired' => strtolower(trim((string) ($row['status'] ?? ''))) === 'expired',
        ];
    }

    public static function resetHref(string $searchKey, string $search, string $pageKey, int $page, array $date, string $anchor): string
    {
        $query = Pagination::fx_qs($date, [$searchKey => $search, $pageKey => $page > 1 ? $page : null]);
        return 'discounts.php' . ($query !== '' ? '?' . $query : '') . '#' . $anchor;
    }

    private static function setting(array $row, string $key, bool $nullMeansUnset): ?string
    {
        if (!array_key_exists($key, $row)) {
            return null;
        }
        $value = $row[$key];
        if ($value === '' || ($nullMeansUnset && $value === null)) {
            return '0';
        }
        return self::digits($value);
    }

    private static function digits(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $value = trim((string) $value);
        return preg_match('/\A[0-9]+\z/', $value) === 1 ? (ltrim($value, '0') ?: '0') : null;
    }

    private static function compareDigits(string $left, string $right): int
    {
        return (strlen($left) <=> strlen($right)) ?: strcmp($left, $right);
    }
}
