<?php

declare(strict_types=1);

namespace Faoxima\Admin\Agents;

/** Counts the already loaded page. No repository or finance data is needed. */
final class AgentRequestOverview
{
    /**
     * @return array{states: array<string, int>, tiers: array<string, int>, unknownAge: int, oldestWaiting: ?int}
     */
    public static function summarize(array $rows, int $observedAt): array
    {
        $states = ['waiting' => 0, 'accept' => 0, 'reject' => 0, 'unknown' => 0];
        $tiers = ['n' => 0, 'n2' => 0, 'unknown' => 0];
        $unknownAge = 0;
        $oldestWaiting = null;
        foreach ($rows as $row) {
            $state = $row['status'] ?? null;
            $tier = $row['type'] ?? null;
            $states[is_string($state) && isset($states[$state]) ? $state : 'unknown']++;
            $tiers[is_string($tier) && isset($tiers[$tier]) ? $tier : 'unknown']++;

            $timestamp = self::recordedTimestamp($row['time'] ?? null);
            if ($timestamp === null || $timestamp > $observedAt) {
                $unknownAge++;
            } elseif ($state === 'waiting' && ($oldestWaiting === null || $timestamp < $oldestWaiting)) {
                $oldestWaiting = $timestamp;
            }
        }
        return ['states' => $states, 'tiers' => $tiers, 'unknownAge' => $unknownAge, 'oldestWaiting' => $oldestWaiting];
    }

    public static function recordedTimestamp(mixed $value): ?int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[0-9]{9,10}\z/', (string) $value)) {
            return null;
        }
        $timestamp = (int) $value;
        return $timestamp > 0 ? $timestamp : null;
    }
}
