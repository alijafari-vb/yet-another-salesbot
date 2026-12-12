<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentBotInventory;

require (getenv('PLAT028_SOURCE_ROOT') ?: dirname(__DIR__, 2)) . '/src/bootstrap.php';
require __DIR__ . '/plat-027-agent-inventory.php';

function ids(array $listing): array
{
    return array_column($listing['rows'], 'id');
}

function checkQueries(array $statements, int $count, int $filters): void
{
    checkInventory(count($statements) === $count, 'Expected ' . $count . ' inventory statements');
    foreach ($statements as $statement) {
        checkInventory(str_starts_with($statement, 'SELECT ') && !preg_match('/bot_token|admin_ids|setting|hide_panel/i', $statement),
            'Only approved read projection');
    }
    checkInventory(substr_count($statements[0], '?') === $filters, 'Bound count predicates');
    if ($count > 1) {
        checkInventory(substr_count($statements[1], '?') === $filters + 2, 'Bound list predicates, limit and offset');
        checkInventory(!str_contains($statements[2], ' = ?') && !str_contains($statements[3], ' = ?'),
            'Duplicate flags have full inventory scope');
    }
}

function benchmarkDiscovery(InventoryFixturePdo $pdo, bool $baseline): void
{
    $cases = ['unfiltered-first' => ['1', []], 'unfiltered-last' => ['500', []]];
    if (!$baseline) {
        $cases += [
            'exact-handle' => ['1', ['handle' => '@SunshineBot']],
            'exact-owner' => ['2', ['owner' => '9001']],
            'combined' => ['1', ['handle' => 'SunshineBot', 'owner' => '9001']],
            'empty-handle' => ['1', ['handle' => 'MissingBot']],
        ];
    }
    $samples = array_fill_keys(array_keys($cases), []);
    for ($round = 0; $round < 8; $round++) {
        $names = array_keys($cases);
        for ($offset = 0; $offset < count($names); $offset++) {
            $name = $names[($round + $offset) % count($names)];
            [$page, $filters] = $cases[$name];
            $start = hrtime(true);
            for ($i = 0; $i < 25; $i++) {
                $pdo->statements = [];
                if ($baseline) {
                    AgentBotInventory::page($pdo, $page);
                } else {
                    AgentBotInventory::page($pdo, $page, $filters);
                }
            }
            if ($round > 0) {
                $samples[$name][] = (hrtime(true) - $start) / 25 / 1000000;
            }
        }
    }

    foreach ($cases as $name => [$page, $filters]) {
        $pdo->statements = [];
        $listing = $baseline ? AgentBotInventory::page($pdo, $page) : AgentBotInventory::page($pdo, $page, $filters);
        $queries = $pdo->statements;
        $times = $samples[$name];
        sort($times);
        $args = array_values(array_filter([
            isset($filters['handle']) ? strtolower(ltrim($filters['handle'], '@')) : null,
            $filters['owner'] ?? null,
        ], static fn (?string $value): bool => $value !== null));
        $handles = array_values(array_unique(array_map('strtolower', array_filter(array_column($listing['rows'], 'handle'))), SORT_STRING));
        $owners = array_values(array_unique(array_filter(array_column($listing['rows'], 'owner')), SORT_STRING));
        $plans = [];
        foreach ($queries as $index => $query) {
            $params = match ($index) {
                0 => $args,
                1 => [...$args, AgentBotInventory::PAGE_SIZE, ($listing['page'] - 1) * AgentBotInventory::PAGE_SIZE],
                2 => $handles,
                default => $owners,
            };
            $explain = $pdo->prepare('EXPLAIN ' . $query);
            foreach ($params as $position => $param) {
                $explain->bindValue($position + 1, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $explain->execute();
            $plan = $explain->fetch(PDO::FETCH_ASSOC);
            $plans[] = [$plan['type'], $plan['key'], (int) $plan['rows']];
        }
        printf("%s %s %.3f ms (%.3f–%.3f), %d reads, plans %s\n", $baseline ? 'base' : 'candidate',
            $name, $times[3], $times[0], $times[6], count($queries), json_encode($plans, JSON_THROW_ON_ERROR));
    }
}

$pdo = inventoryDatabase(true);
checkInventory($pdo->query('SELECT DATABASE()')->fetchColumn() === 'faoxima_plat_028_agent_inventory_discovery'
    && $pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Use the empty PLAT-028 discovery database');
createBots($pdo);
try {
    $mode = $argv[1] ?? '';
    if ($mode === '--benchmark-before' || $mode === '--benchmark') {
        seedBots($pdo, 10000, discovery: true);
        benchmarkDiscovery($pdo, $mode === '--benchmark-before');
        printf("PHP %s / SQL %s\n", PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
        return;
    }

    checkInventory(AgentBotInventory::page($pdo, '1', ['owner' => '9001'])['total'] === 0, 'Valid filter on an actually empty table');
    seedBots($pdo, 50, discovery: true);
    checkInventory(AgentBotInventory::filters(['handle' => '@SuNsHiNeBot', 'owner' => '9001']) === [
        'handle' => 'sunshinebot', 'owner' => '9001',
    ], 'Canonical URL values');

    $pdo->statements = [];
    $unfiltered = AgentBotInventory::page($pdo, '2');
    $unfilteredSql = $pdo->statements;
    $pdo->statements = [];
    checkInventory(AgentBotInventory::page($pdo, '2', ['handle' => '', 'owner' => '']) === $unfiltered
        && $pdo->statements === $unfilteredSql && count($unfilteredSql) === 4, 'Blank form retains exact unfiltered rows, SQL and counts');
    checkInventory($unfilteredSql[0] === 'SELECT COUNT(*) FROM botsaz'
        && $unfilteredSql[1] === 'SELECT id, id_user, username, time FROM botsaz ORDER BY id DESC LIMIT ? OFFSET ?', 'Legacy base statements');

    $pdo->statements = [];
    $bots = AgentBotInventory::page($pdo, '2', ['handle' => '@SuNsHiNeBot']);
    checkInventory($bots['page'] === 1 && $bots['pages'] === 1 && $bots['total'] === 2
        && ids($bots) === ['25', '1'], 'Full handle matches ignore ASCII case, count is filtered and page clamps');
    checkInventory($bots['rows'][0]['duplicateHandle'] && $bots['rows'][0]['duplicateOwner']
        && $bots['rows'][1]['duplicateHandle'] && !$bots['rows'][1]['duplicateOwner'], 'Flags include records outside the handle subset');
    checkQueries($pdo->statements, 4, 1);

    $pdo->statements = [];
    $ownerPage = AgentBotInventory::page($pdo, '2', ['owner' => '9001']);
    checkInventory($ownerPage['total'] === 24 && $ownerPage['page'] === 2 && $ownerPage['pages'] === 2
        && ids($ownerPage) === ['27', '26', '25', '2'], 'Recorded owner pagination and stable ID ordering');
    checkInventory($ownerPage['rows'][2]['duplicateHandle'] && $ownerPage['rows'][2]['duplicateOwner'],
        'Handle duplicate remains visible when other row has a different owner');
    checkQueries($pdo->statements, 4, 1);

    $pdo->statements = [];
    $both = AgentBotInventory::page($pdo, '1', ['handle' => 'sunshinebot', 'owner' => '9001']);
    checkInventory($both['total'] === 1 && ids($both) === ['25']
        && $both['rows'][0]['duplicateHandle'] && $both['rows'][0]['duplicateOwner'], 'Combined filters use intersection');
    checkQueries($pdo->statements, 4, 2);
    checkInventory(!str_contains(json_encode($both, JSON_THROW_ON_ERROR), 'synthetic-private'), 'Projection does not expose private fixture values');

    foreach ([
        [['handle' => 'onlyvalidbot'], '22'],
        [['owner' => '9003'], '22'],
        [['handle' => '@' . str_repeat('x', 32), 'owner' => '12345678901234567890'], '48'],
        [['handle' => 'OlderBot', 'owner' => '9001'], '2'],
    ] as [$filters, $id]) {
        checkInventory(ids(AgentBotInventory::page($pdo, '1', $filters)) === [$id], 'Exact match excludes padded, confusable and longer values');
    }
    foreach ([['handle' => 'sunshine'], ['handle' => 'MissingBot'], ['owner' => '900'], ['handle' => 'sunshinebot', 'owner' => '9999']] as $filters) {
        $pdo->statements = [];
        checkInventory(AgentBotInventory::page($pdo, '2', $filters) === [
            'rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1,
        ], 'A valid miss never falls back to the full inventory');
        checkQueries($pdo->statements, 1, count($filters));
    }

    foreach ([
        ['handle' => []], ['owner' => []], ['owner' => false], ['owner' => 9001], ['handle' => null], ['owner' => null],
        ['handle' => 'aa'], ['handle' => str_repeat('a', 33)], ['handle' => '@@SunshineBot'],
        ['handle' => 'SunshineBot '], ['handle' => 'OnlyvalıdBot'], ['handle' => 'Sunny%Bot'], ['handle' => '<handle>'],
        ['owner' => '09001'], ['owner' => '0'], ['owner' => '+9001'], ['owner' => '9001 '], ['owner' => "9001\n"],
        ['owner' => '۹۰۰۱'], ['owner' => str_repeat('9', 21)], ['handle' => '@SunshineBot', 'owner' => '0'],
    ] as $invalid) {
        $pdo->statements = [];
        try {
            AgentBotInventory::page($pdo, '1', $invalid);
            throw new RuntimeException('Invalid filter accepted');
        } catch (InvalidArgumentException $error) {
            checkInventory($pdo->statements === [], 'Malformed filter rejected before all inventory SQL');
        }
    }

    printf("PLAT-028 exact search, filtered paging and full duplicate evidence passed on PHP %s / SQL %s.\n",
        PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
} finally {
    $pdo->exec('DROP TABLE botsaz');
}
