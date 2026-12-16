<?php

declare(strict_types=1);

function recoveryBenchPhase(PDO $pdo, string $phase, callable $work): mixed
{
    $statements = static function () use ($pdo): int {
        $readsAndWrites = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN
            ('Com_select','Com_insert','Com_update','Com_delete','Com_replace')");
        return array_sum(array_map('intval', $readsAndWrites->fetchAll(PDO::FETCH_KEY_PAIR)));
    };
    $before = $statements();
    $started = hrtime(true);
    $result = $work();
    $elapsed = (hrtime(true) - $started) / 1e6;
    $after = $statements();
    echo 'BENCH ' . json_encode([
        'phase' => $phase,
        'ms' => round($elapsed, 3),
        'sql' => $after - $before,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
    return $result;
}
