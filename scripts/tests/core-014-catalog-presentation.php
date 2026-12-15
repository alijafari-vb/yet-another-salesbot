<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing {
    function time(): int
    {
        return 1760000000;
    }
}

namespace {
    use Faoxima\Api\Handlers\ServicesHandler;
    use Faoxima\Orders\Catalog\OfferPresentation;
    use Faoxima\Orders\Pricing\CatalogDisplayPrice;
    use Faoxima\Orders\Pricing\ExchangePricing;
    use Faoxima\Orders\Pricing\ExchangeRates;
    use Faoxima\Orders\Pricing\PlanPrices;
    use Faoxima\Services\Subscriptions\RawPlanTerms;
    use Faoxima\Telegram\Keyboard\CatalogKeyboard;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    function catalogSame(mixed $expected, mixed $actual, string $case): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($case . ': ' . var_export($actual, true));
        }
    }

    function catalogStockFixture(PDO $pdo, bool $installed): void
    {
        // Adapt MySQL metadata and REGEXP while keeping the real queries against seeded stock rows.
        $pdo->sqliteCreateFunction('DATABASE', static fn (): string => 'main', 0);
        $pdo->sqliteCreateFunction('REGEXP', static fn (string $pattern, ?string $value): ?int =>
            $value === null ? null : preg_match('~' . $pattern . '~', $value), 2);
        $pdo->exec(<<<'SQL'
            ATTACH DATABASE ':memory:' AS information_schema;
            CREATE TABLE information_schema.COLUMNS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT,
                COLUMN_TYPE TEXT, IS_NULLABLE TEXT, EXTRA TEXT);
            CREATE TABLE information_schema.TABLES (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, TABLE_TYPE TEXT, ENGINE TEXT);
            CREATE TABLE information_schema.STATISTICS (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT, INDEX_NAME TEXT);
            CREATE TABLE invoice (source_panel_code TEXT);
            SQL);

        $stockTables = [
            'nm_config_stock' => [
                'id' => 'bigint unsigned', 'shelf_id' => '?bigint unsigned', 'codepanel' => 'varchar(191)',
                'codeproduct' => 'varchar(191)', 'tier' => 'varchar(32)', 'format' => 'varchar(32)', 'content' => 'mediumtext',
                'sub_link' => '?mediumtext', 'status' => "enum('active','reserved','delivered','disabled')",
                'assigned_user' => '?varchar(64)', 'assigned_invoice' => '?varchar(64)', 'assigned_mode' => '?varchar(64)',
                'created_at' => 'int unsigned', 'reserved_at' => '?int unsigned', 'delivered_at' => '?int unsigned',
            ],
            'nm_stock_shelves' => [
                'id' => 'bigint unsigned', 'source_codepanel' => 'varchar(191)', 'stock_codepanel' => 'varchar(191)',
                'codeproduct' => 'varchar(191)', 'product_name' => '?varchar(191)', 'volume_gb' => 'decimal(10,2)',
                'service_days' => 'int', 'status' => "enum('active','disabled')",
            ],
            'nm_config_stock_log' => [
                'id' => 'bigint unsigned', 'stock_id' => '?bigint unsigned', 'id_user' => '?varchar(64)',
                'id_invoice' => '?varchar(64)', 'action' => 'varchar(64)', 'payload' => '?mediumtext', 'created_at' => 'int unsigned',
            ],
        ];
        if (!$installed) {
            unset($stockTables['nm_config_stock_log']['payload']);
        }
        $addTable = $pdo->prepare("INSERT INTO information_schema.TABLES VALUES ('main', ?, 'BASE TABLE', 'InnoDB')");
        $addColumn = $pdo->prepare("INSERT INTO information_schema.COLUMNS VALUES ('main', ?, ?, ?, ?, ?)");
        $addPrimary = $pdo->prepare("INSERT INTO information_schema.STATISTICS VALUES ('main', ?, 'id', 'PRIMARY')");
        foreach ($stockTables as $table => $columns) {
            $definitions = [];
            $addTable->execute([$table]);
            $addPrimary->execute([$table]);
            foreach ($columns as $name => $type) {
                $nullable = str_starts_with($type, '?');
                $type = ltrim($type, '?');
                $sqliteType = match (true) {
                    $name === 'id' => 'INTEGER PRIMARY KEY',
                    str_starts_with($type, 'decimal') => 'REAL',
                    str_contains($type, 'int') => 'INTEGER',
                    default => 'TEXT',
                };
                $definitions[] = "$name $sqliteType";
                $addColumn->execute([$table, $name, $type, $nullable ? 'YES' : 'NO', $name === 'id' ? 'auto_increment' : '']);
            }
            $pdo->exec("CREATE TABLE $table (" . implode(', ', $definitions) . ')');
        }
        $addTable->execute(['invoice']);
        $addTable->execute(['marzban_panel']);
        $addColumn->execute(['invoice', 'source_panel_code', 'varchar(191)', 'YES', '']);
        $addColumn->execute(['marzban_panel', 'national_net_status', 'varchar(50)', 'NO', '']);
        $addColumn->execute(['marzban_panel', 'stock_source_panel', 'varchar(191)', 'YES', '']);
        $pdo->exec("INSERT INTO nm_config_stock (status, codepanel, codeproduct, tier, content) VALUES
            ('active', 'stock', 'offer', '10-20', 'https://stock-fixture.invalid/offer'),
            ('disabled', 'stock', 'unlimited', 'auto', 'https://stock-fixture.invalid/disabled'),
            ('active', 'stock', 'unlimited', '10-20', 'https://stock-fixture.invalid/different-tier'),
            ('active', 'stock', 'unlimited', 'auto', char(9) || char(10) || ' ')");
    }

    function catalogFixture(bool $stockInstalled = true): PDO
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $findInSet = static function (?string $value, ?string $list): int {
            if ($value === null || $list === null) {
                return 0;
            }
            $position = array_search($value, explode(',', $list), true);
            return $position === false ? 0 : $position + 1;
        };
        $pdo->sqliteCreateFunction('FIND_IN_SET', $findInSet, 2);
        $pdo->exec(<<<'SQL'
            CREATE TABLE setting (redis_enabled TEXT);
            INSERT INTO setting VALUES ('0');
            CREATE TABLE category (id INTEGER, remark TEXT, name TEXT, title TEXT);
            INSERT INTO category VALUES (17, 'fixture-category', 'alternative', '');
            CREATE TABLE marzban_panel (
                code_panel TEXT, name_panel TEXT, type TEXT, shop_features TEXT,
                national_net_status TEXT, stock_source_panel TEXT, fx_pricing_config TEXT, ip_limit_guard TEXT
            );
            INSERT INTO marzban_panel VALUES
                ('rb', 'fixture-grid', 'remnawave', '{"showprice":"1"}', 'off', NULL,
                 '{"enabled":"1","base_rate":100,"manual_rate":150,"round_step":1000}', 'onipguard'),
                ('compact', 'fixture-compact', 'marzban', '{"showprice":"0"}', 'off', NULL, NULL, 'off'),
                ('stock', 'fixture-stock', 'marzban', '{"showprice":"1"}', 'on_national_net', NULL, NULL, 'off');
            CREATE TABLE product (
                id INTEGER, code_product TEXT, name_product TEXT, price_product TEXT, role_prices TEXT,
                Volume_constraint TEXT, Service_time TEXT, Volume_unit TEXT, Volume TEXT,
                note TEXT, category TEXT, Location TEXT, agent TEXT, position INTEGER, hide_panel TEXT,
                ip_limit TEXT, symbolic_limit_enabled TEXT, symbolic_limit_users TEXT, hwid_limit TEXT
            );
            SQL);

        $insert = $pdo->prepare('INSERT INTO product VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $rows = [
            [8, 'unlimited', 'پلن داخلی', '80000', null, '0', '0', null, null, '', '17', '/all', 'allusers', 0, '[]', '0', '0', '0', '0'],
            [11, 'retail-only', 'مشتری', '1500', null, '5', '20', null, null, '', 'fixture-category', '/all', 'f', 1, '[]', '0', '0', '0', '0'],
            [4, 'offer', 'پیش‌فرض تست', '50000', '{"n":"33333.5","n2":"44444"}', '20', '60', null, null, '<b>fixture</b>', 'fixture-category', '/all', 'n, f, n2', 1, '[]', '3', '1', '2', '4'],
            [6, '', ' سرویس تست ', '1250.45', null, null, 'bad', ' mb ', '1.235', '', 'alternative', '/all', 'n', 2, '[]', '0', '0', '0', '0'],
            [7, str_repeat('x', 64), 'hidden Telegram', '2000', '{"n":"0"}', 'bad', null, 'bytes', null, '', '17', '/all', 'n', 2, '["fixture-grid"]', '0', '0', '0', '0'],
            [9, 'other-location', 'مکان دیگر', '100', null, '5', '20', null, null, '', '17', 'other', 'n', 1, '[]', '0', '0', '0', '0'],
        ];
        foreach ($rows as $row) {
            $insert->execute($row);
        }
        catalogStockFixture($pdo, $stockInstalled);
        $pdo->exec('PRAGMA query_only=ON');
        $GLOBALS['__fx_rate_memo'][FX_DEFAULT_PAIR] = ExchangeRates::fxRateRowToState(
            FX_DEFAULT_PAIR,
            ['rate' => 150, 'source' => 'fixture', 'fetched_at' => 1759999900],
        );

        return $pdo;
    }

    function catalogUser(string $case): array
    {
        return [
            'id' => 1,
            'agent' => $case === 'browser' ? 'f' : 'n',
            'pricediscount' => $case === 'browser' ? 0 : '7.5',
        ];
    }

    function catalogApi(string $case): void
    {
        global $pdo;
        $pdo = catalogFixture($case !== 'stock-incomplete');
        $data = match ($case) {
            'grid' => ['country_id' => 'rb', 'category_id' => '17'],
            'filtered' => ['id_panel' => 'rb', 'category_id' => '17', 'time_range_day' => '60'],
            'stock', 'stock-incomplete' => ['country_id' => 'stock'],
            'browser' => ['country_id' => 'compact'],
            default => throw new RuntimeException('Unknown catalog fixture case'),
        };
        (new ServicesHandler(catalogUser($case), $data))->handle();
    }

    function catalogTelegram(string $case): string
    {
        global $pdo;
        $pdo = catalogFixture();
        $location = match ($case) {
            'grid', 'grid-all' => 'fixture-grid',
            'compact' => 'fixture-compact',
            'stock' => 'fixture-stock',
            default => throw new RuntimeException('Unknown keyboard fixture case'),
        };
        return CatalogKeyboard::products(
            $pdo,
            ['users' => ['customsellvolume' => ['title' => 'دلخواه'], 'stateus' => ['backinfo' => 'بازگشت']]],
            1,
            $location,
            "SELECT * FROM product WHERE FIND_IN_SET(:location, Location) > 0 OR Location = '/all' ORDER BY id DESC",
            '7.5',
            'pick_',
            $case === 'compact',
            'back',
            'retained',
            'custom',
            'n',
            [':location' => $location],
            $case !== 'grid-all',
        );
    }

    function catalogApiProcess(string $case): string
    {
        // The real API response emitter exits, so capture each request in its own PHP process.
        $process = proc_open([PHP_BINARY, __FILE__, '--api', $case], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not launch the catalog API fixture.');
        }
        $json = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        catalogSame(0, proc_close($process), "$case API process");
        if ($json === false) {
            throw new RuntimeException('Could not read the catalog API fixture.');
        }
        return $json;
    }

    function catalogCapture(): array
    {
        $outputs = [];
        foreach (['grid', 'filtered', 'stock', 'browser'] as $case) {
            $outputs["api-$case"] = catalogApiProcess($case);
        }
        foreach (['grid', 'grid-all', 'compact', 'stock'] as $case) {
            $outputs["telegram-$case"] = catalogTelegram($case);
        }
        return $outputs;
    }

    if (($argv[1] ?? '') === '--api') {
        catalogApi($argv[2]);
    }
    if (($argv[1] ?? '') === '--capture') {
        echo json_encode(catalogCapture(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
        exit(0);
    }

    $output = array_map(static fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), catalogCapture());
    $api = $output['api-grid']['obj'];
    catalogSame(['offer', '', str_repeat('x', 64), 'unlimited'], array_column($api, 'id'), 'Mini App ordering, audience and visibility');
    $quote = $api[0]['fx_quote'];
    catalogSame(true, is_string($quote) && $quote !== '', 'Existing FX quote token');
    [$payload] = explode('.', $quote);
    $token = json_decode(ExchangePricing::fxBase64urlDecode($payload), true, flags: JSON_THROW_ON_ERROR);
    catalogSame('rb', $token['p'], 'FX quote panel');
    catalogSame(1760000000 + FX_QUOTE_TTL_SECONDS, $token['e'], 'FX quote expiry');
    catalogSame(true, ExchangePricing::fxQuoteTokenValid($quote, [
        'code_panel' => 'rb',
        'fx_pricing_config' => ['enabled' => '1', 'base_rate' => 100, 'manual_rate' => 150, 'round_step' => 1000],
    ], 'product'), 'FX quote signature and fingerprint');
    catalogSame([
        'id' => 'offer', 'name' => 'پیش‌فرض تست', 'description' => '<b>fixture</b>',
        'price' => 48000, 'base_price' => 33333.5, 'fx_enabled' => true, 'fx_quote' => $quote,
        'traffic_gb' => 20, 'time_days' => 60, 'category_id' => 17, 'country_id' => 'rb', 'time_range_id' => 60,
        'ip_limit' => 3, 'ip_limit_guard_active' => true, 'symbolic_limit_enabled' => true, 'symbolic_limit_users' => 2,
        'hwid_limit' => 4, 'hwid_limit_supported' => true,
    ], $api[0], 'Mini App response shape and fixed price');
    catalogSame([0, 0, 0], [$api[1]['traffic_gb'], $api[1]['time_days'], $api[2]['price']], 'Mini App malformed/null terms and zero override');
    catalogSame($api[0]['fx_quote'], $api[3]['fx_quote'], 'FX quote token is panel scoped');
    catalogSame(['offer'], array_column($output['api-filtered']['obj'], 'id'), 'Category and duration filtering');
    catalogSame(['offer'], array_column($output['api-stock']['obj'], 'id'), 'Mini App stock gate');
    $incomplete = json_decode(catalogApiProcess('stock-incomplete'), true, flags: JSON_THROW_ON_ERROR);
    catalogSame([], $incomplete['obj'], 'Incomplete stock metadata hides offers even when stock rows are present');
    catalogSame(false, $output['api-browser']['obj'][0]['fx_enabled'], 'FX disabled flag');
    catalogSame(null, $output['api-browser']['obj'][0]['fx_quote'], 'FX disabled token');

    $grid = $output['telegram-grid']['inline_keyboard'];
    catalogSame(['💵 قیمت', '48,000 تومان', '2,000 تومان', '111,000 تومان'], array_map(
        static fn (array $row): string => $row[2]['text'],
        array_slice($grid, 0, -1),
    ), 'Telegram price rounding, ordering and hide_panel gate');
    catalogSame('pick_offer-retained', $grid[1][0]['callback_data'], 'Stable callback code');
    catalogSame(['1.24 مگ', '—'], array_column(array_slice($grid[2], 0, 2), 'text'), 'Telegram invoice traffic fallback and unknown duration');
    catalogSame('pick_pid:6-retained', $grid[2][0]['callback_data'], 'Empty code fallback');
    catalogSame('pick_pid:7-retained', $output['telegram-grid-all']['inline_keyboard'][3][0]['callback_data'], 'Long code fallback');
    catalogSame(['💵 قیمت', '30,833 تومان'], array_map(
        static fn (array $row): string => $row[2]['text'],
        array_slice($output['telegram-stock']['inline_keyboard'], 0, -1),
    ), 'Telegram stock gate and no-FX price display');
    catalogSame(['20 گیگ · 60 روز', '1.24 مگ · —', '— · —', 'حجم نامحدود · زمان نامحدود', 'دلخواه', 'بازگشت'],
        array_map(static fn (array $row): string => $row[0]['text'], $output['telegram-compact']['inline_keyboard']),
        'Compact Telegram terms, custom and back actions');

    $roles = ['f', 'n', 'n2'];
    $products = [
        ['price_product' => '1200.75', 'role_prices' => '{"n":"123.45","n2":0}'],
        ['price_product' => '9007199254740993', 'role_prices' => '{"n":"-1"}'],
        ['price_product' => '0'],
        ['price_product' => '101.5', '_fx_applied' => 1, 'role_prices' => '{"n":"42"}'],
        ['role_prices' => '{"n":"42"}'],
    ];
    $enabledPanel = ['code_panel' => 'matrix', 'fx_pricing_config' => ['enabled' => true, 'base_rate' => 100, 'manual_rate' => 150, 'round_step' => 50]];
    foreach ([[], $enabledPanel] as $panel) {
        foreach ($products as $product) {
            foreach ($roles as $role) {
                foreach ([0, '0.5', '7.5', -5, 120] as $discount) {
                    $base = PlanPrices::forRole($product, $role);
                    $adjusted = ExchangePricing::fxApplyToProduct($product, $panel, $role)['price_product'] ?? null;
                    $miniApp = (float) $adjusted;
                    if ((int) $discount !== 0) {
                        $miniApp -= ($miniApp * (int) $discount) / 100;
                    }
                    $telegram = $adjusted;
                    if (intval($discount) !== 0) {
                        $telegram -= ($telegram * $discount) / 100;
                    }
                    catalogSame(
                        ['price' => ExchangePricing::fxFinalizeAmount($miniApp, $panel, 'product'), 'base_price' => (float) $base],
                        CatalogDisplayPrice::forMiniApp($product, $panel, $role, (int) $discount),
                        'Mini App pre-refactor numeric parity',
                    );
                    catalogSame(ExchangePricing::fxFinalizeAmount($telegram, $panel, 'product'),
                        CatalogDisplayPrice::forTelegram($product, $panel, $role, $discount), 'Telegram pre-refactor numeric parity');
                }
            }
        }
    }

    $terms = RawPlanTerms::fromRow(['Volume_constraint' => null, 'Volume' => '0.004', 'Volume_unit' => ' mb ', 'Service_time' => '0']);
    catalogSame(['traffic_gb' => 0.0, 'time_days' => 0], OfferPresentation::miniAppTerms($terms), 'Mini App null is zero at projection only');
    catalogSame(['0 مگ', 'نامحدود'], OfferPresentation::telegramTerms($terms, true), 'Telegram positive rounded zero differs from unlimited');
    catalogSame(['— · —'], OfferPresentation::telegramTerms(RawPlanTerms::fromRow([]), false), 'Omitted terms');
    printf("CORE-014 catalog presentation passed on PHP %s (8 endpoint captures, 300 strict pricing comparisons).\n", PHP_VERSION);
}
