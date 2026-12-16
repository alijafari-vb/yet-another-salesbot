<?php
register_shutdown_function(static function (): void {
    $out = 0;
    $regex = "Variable_name IN ('Com_select','Com_insert','Com_update','Com_delete','Com_replace')";
    if (($GLOBALS['pdo'] ?? null) instanceof PDO) {
        $out += array_sum(array_column($GLOBALS['pdo']->query('SHOW SESSION STATUS WHERE ' . $regex)->fetchAll(PDO::FETCH_NUM), 1));
    }
    if (($GLOBALS['connect'] ?? null) instanceof mysqli) {
        $out += array_sum(array_column($GLOBALS['connect']->query('SHOW SESSION STATUS WHERE ' . $regex)->fetch_all(), 1));
    }
    file_put_contents(getenv('YASB_BENCH_INGRESS_COUNTER'), (string) $out);
});
