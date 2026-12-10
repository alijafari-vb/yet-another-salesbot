<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing {
    function time(): int { return $GLOBALS['fixtureClock'] ?? 1760000000; }
    function mt_rand(int $low, int $high): int { return $high; }
}

namespace Faoxima\Orders\Discounts {
    function time(): int { return 1760000000; }
}

namespace Faoxima\Telegram\Handlers {
    function time(): int { return 1760000000; }
    function random_bytes(int $length): string { return str_repeat('U', $length); }
    function rand(int $low, int $high): int { return $low; }
}

namespace Faoxima\Core\Database {
    final class Db
    {
        public static function runtimeReady(): bool
        {
            return false;
        }

        public static function select(...$args): mixed
        {
            \record('select', $args);
            return match ($args[0]) {
                'setting', 'topicid' => [],
                'marzban_panel' => $GLOBALS['fixturePanel'],
                'DiscountSell' => $GLOBALS['fixtureCoupon'] ? 1 : 0,
                default => throw new \LogicException('Unstubbed select: ' . $args[0]),
            };
        }

        public static function rxTableValueExists(...$args): bool
        {
            \record('existing invoice', $args);
            return false;
        }

        public static function update(...$args): void
        {
            \record('update', $args);
        }
    }
}

namespace Faoxima\Admin\Keyboard {
    final class SharedCatalogLookupHelpers
    {
        public static function rxResolveProductForPanel(...$args): array
        {
            \record('resolve Telegram fixed product', $args);
            return $GLOBALS['fixtureProduct'];
        }
    }
}

namespace Faoxima\Api\Runtime {
    final class Response
    {
        public static function fail(int $status, string $message, mixed $obj = null): never
        {
            \record('API response', [$status, $message, $obj]);
            throw new \FixtureStop();
        }

        public static function badRequest(string $message): never
        {
            self::fail(400, $message);
        }
    }
}

namespace Faoxima\Services\Fulfillment {
    final class Purchase
    {
        public static function outstandingWalletInvoice(\PDO $pdo, ...$args): string
        {
            \record('API final product', $args);
            return 'synthetic-pending-order';
        }
    }
}

namespace Faoxima\Telegram\Support {
    final class ServiceProductIdentity
    {
        public static function recordPurchase(...$args): never
        {
            \record('Telegram final snapshot', $args);
            throw new \FixtureStop();
        }
    }
}

namespace {
    use Faoxima\Api\Handlers\PurchaseHandler;
    use Faoxima\Orders\Pricing\ExchangePricing;
    use Faoxima\Orders\Pricing\ExchangeRates;
    use Faoxima\Orders\Pricing\PurchasePriceStages;
    use Faoxima\Telegram\Handlers\ConfirmPurchase;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    final class FixtureStop extends RuntimeException
    {
    }

    function record(string $event, array $data = []): void
    {
        $GLOBALS['fixtureTrace'][] = [$event, $data];
    }

    function sendmessage(...$args): void
    {
        record('Telegram message', $args);
    }

    function rxRemoveMessageKeyboard(...$args): void
    {
        record('remove keyboard', $args);
    }

    function rx_log_event(...$args): void
    {
        record('log event', $args);
    }

    final class ManagePanel
    {
        public function DataUser(...$args): ?array
        {
            record('provider read stub', $args);
            return null;
        }
    }

    final class FixtureInvoice
    {
        public int $affected_rows = 1;

        public function bind_param(...$args): void
        {
            record('invoice parameters before driver casting', $args);
        }

        public function execute(): void
        {
            record('invoice execute stub');
        }

        public function close(): void
        {
            record('invoice close');
        }
    }

    final class FixtureMysqli
    {
        public function prepare(string $sql): FixtureInvoice
        {
            if (!str_starts_with($sql, 'INSERT IGNORE INTO invoice ')) {
                throw new LogicException('Unstubbed invoice SQL');
            }
            record('invoice prepare', [$sql]);
            return new FixtureInvoice();
        }
    }

    final class FixtureStatement extends PDOStatement
    {
        protected function __construct()
        {
        }

        public function execute(?array $params = null): bool
        {
            record('SQL execute', [$params]);
            return parent::execute($params);
        }
    }

    final class FixturePdo extends PDO
    {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            record('SQL prepare', [preg_replace('/\s+/', ' ', trim($query))]);
            if ($this->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' && str_contains($query, 'ON DUPLICATE KEY UPDATE')) {
                if (!str_starts_with($query, 'INSERT INTO fx_price_quote ')) {
                    throw new LogicException('Unexpected fixture upsert');
                }
                $query = explode(' ON DUPLICATE KEY UPDATE', $query)[0] . ' ON CONFLICT (user_id, context) DO UPDATE SET '
                    . 'amount = excluded.amount, meta = excluded.meta, created_at = excluded.created_at, expires_at = excluded.expires_at';
            }
            return parent::prepare($query, $options);
        }

        public function exec(string $statement): int|false
        {
            if (str_starts_with($statement, 'CREATE TABLE IF NOT EXISTS fx_')) {
                record('FX schema check', [preg_match('/CREATE TABLE IF NOT EXISTS (\w+)/', $statement, $match) ? $match[1] : '']);
                if ($this->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                    return 0;
                }
            }
            return parent::exec($statement);
        }
    }

    function same(mixed $expected, mixed $actual, string $test): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($test . ': ' . var_export($actual, true));
        }
    }

    function openFixture(): FixturePdo
    {
        $dsn = getenv('FAOXIMA_TEST_DSN');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false];
        if ($dsn === false) {
            $pdo = new FixturePdo('sqlite::memory:', options: $options);
            $pdo->sqliteCreateFunction('FIND_IN_SET', static function ($value, $list): int {
                $position = array_search($value, explode(',', (string) $list), true);
                return $position === false ? 0 : $position + 1;
            }, 2);
            $pdo->sqliteCreateFunction('GET_LOCK', static fn ($key, $timeout): int => 1, 2);
            $pdo->sqliteCreateFunction('RELEASE_LOCK', static fn ($key): int => 1, 1);
            $pdo->exec('CREATE TABLE fx_price_quote (user_id VARCHAR(64), context VARCHAR(100), amount BIGINT, meta TEXT,
                created_at INTEGER, expires_at INTEGER, PRIMARY KEY (user_id, context))');
        } else {
            if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_029_purchase_price_stages;charset=utf8mb4') {
                throw new InvalidArgumentException('Use the isolated CORE-029 fixture database.');
            }
            $pdo = new FixturePdo($dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'),
                $options + [PDO::ATTR_EMULATE_PREPARES => false]);
            same([], $pdo->query('SHOW FULL TABLES')->fetchAll(), 'CORE-029 database must be empty');
        }
        foreach ([
            'CREATE TABLE product (code_product VARCHAR(64), name_product VARCHAR(64), Location VARCHAR(64), agent VARCHAR(64),
                price_product TEXT, role_prices TEXT, Volume_constraint TEXT, Service_time TEXT, category TEXT)',
            'CREATE TABLE DiscountSell (codeDiscount VARCHAR(64), agent VARCHAR(64), section VARCHAR(64), type VARCHAR(64), status VARCHAR(64),
                targeting_mode VARCHAR(64), target_user VARCHAR(64), code_product VARCHAR(64), code_panel VARCHAR(64), code_category VARCHAR(64),
                value_type VARCHAR(64), price VARCHAR(64))',
            'CREATE TABLE Giftcodeconsumed (id_user VARCHAR(64), code VARCHAR(64), released INT)',
            'CREATE TABLE order_discount_log (id_user VARCHAR(64), id_invoice VARCHAR(64), code VARCHAR(64), kind VARCHAR(64), value_type VARCHAR(64),
                value_raw DOUBLE, price_before BIGINT, discount_amount BIGINT, price_after BIGINT, section VARCHAR(64), created_at BIGINT)',
        ] as $statement) {
            $pdo->exec($statement);
        }
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FixtureStatement::class]);
        return $pdo;
    }

    function beforeCase(array $case): array
    {
        global $pdo, $textbotlang, $fixturePanel, $fixtureProduct, $fixtureCoupon;
        $fx = $case['fx'] ?? false;
        $fixtureCoupon = array_key_exists('coupon', $case);
        $fixturePanel = [
            'code_panel' => 'panel-demo', 'name_panel' => 'fixture-panel', 'type' => 'marzban', 'status' => 'active',
            'pricecustomvolume' => '{"n":107.25}', 'pricecustomtime' => '{"n":11.25}', 'customvolume' => '{"n":1}',
            'mainvolume' => '{"n":1}', 'maxvolume' => '{"n":30}', 'maintime' => '{"n":1}', 'maxtime' => '{"n":60}',
            'fx_pricing_config' => $fx ? '{"enabled":"1","base_rate":100,"manual_rate":150,"round_step":10}' : null,
        ];
        $fixtureProduct = [
            'code_product' => 'fixed-demo', 'name_product' => 'fixture', 'Location' => 'fixture-panel', 'agent' => 'n',
            'price_product' => $case['amount'] ?? '1000.5', 'role_prices' => $case['role'] ?? null,
            'Volume_constraint' => '3', 'Service_time' => '7', 'category' => 'all',
        ];
        $pdo->exec('DELETE FROM product');
        $pdo->prepare('INSERT INTO product VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_values($fixtureProduct));
        $pdo->exec('DELETE FROM DiscountSell');
        if ($fixtureCoupon) {
            $pdo->prepare('INSERT INTO DiscountSell VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(['demo-code', 'all', 'buy', '', 'active', 'none', '', 'all', '/all', 'all',
                    $case['coupon'], $case['coupon-value'] ?? '12.5']);
        }
        // Each test keeps its own stored quote context across the first confirmation and a repeat confirmation.
        $GLOBALS['__fx_context_memo'] = [];
        $GLOBALS['__fx_rate_memo'][FX_DEFAULT_PAIR] = ExchangeRates::fxRateRowToState(
            FX_DEFAULT_PAIR, ['rate' => 150, 'source' => 'fixture', 'fetched_at' => 1759999900],
        );
        $textbotlang = ['users' => ['customsellvolume' => ['title' => 'custom-demo'], 'backbtn' => 'back',
            'Discount' => ['discountapplied' => 'personal: %s']], 'Admin' => ['Discount' => ['invalidcodedis' => 'invalid']]];
        return ['id' => $case['id'], 'agent' => 'n', 'pricediscount' => $case['discount'] ?? '0', 'affiliates' => 'none'];
    }

    function miniApp(array $user, array $case, string $token = ''): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $data = ['country_id' => 'panel-demo', 'service_id' => 'fixed-demo', 'discount_code' => isset($case['coupon']) ? 'demo-code' : '',
            'fx_quote' => $token];
        if (!empty($case['custom'])) {
            $data['custom_service'] = ['traffic_gb' => 3, 'time_days' => 7];
        }
        (new PurchaseHandler($user, $data))->handle();
    }

    function telegram(array $user, array $case, string $carriedAmount): void
    {
        global $pdo, $textbotlang;
        $user += [
            'Processing_value' => '{"name_panel":"fixture-panel","nameconfig":"demo"}',
            'Processing_value_one' => empty($case['custom']) ? 'fixed-demo' : 'customvolume_7_3',
            'Processing_value_four' => "demo-code_$carriedAmount", 'Processing_value_tow' => 'fixture-user',
        ];
        $inputs = [
            'ManagePanel' => new ManagePanel(), 'connect' => new FixtureMysqli(), 'pdo' => $pdo, 'message_id' => 0,
            'from_id' => $user['id'], 'telegramRoute' => 'purchase_confirm', 'textbotlang' => $textbotlang, 'user' => $user,
            'datain' => isset($case['coupon']) ? 'confirmandgetserviceDiscount' : 'confirmandgetservice',
            'datatextbot' => [], 'paymentom' => 'confirm-keyboard', 'info_product' => [], 'result' => 'original',
        ];
        $args = [];
        foreach ((new ReflectionMethod(ConfirmPurchase::class, 'handle'))->getParameters() as $parameter) {
            $name = $parameter->getName();
            $inputs[$name] ??= null;
            $args[] = &$inputs[$name];
        }
        try {
            ConfirmPurchase::handle(...$args);
        } finally {
            record('Telegram by-reference values', [$inputs['priceproduct'], $inputs['result']]);
        }
    }

    function attempt(callable $run): array
    {
        $GLOBALS['fixtureTrace'] = [];
        set_error_handler(static function (int $level, string $message): bool {
            record('PHP warning', [$level, $message]);
            return true;
        });
        try {
            $run();
        } catch (FixtureStop) {
            // A local transport boundary records responses or stops before fulfillment.
        } catch (TypeError $error) {
            record('PHP type error', [$error->getMessage()]);
        } finally {
            restore_error_handler();
        }
        return $GLOBALS['fixtureTrace'];
    }

    function event(array $trace, string $kind): ?array
    {
        foreach ($trace as [$event, $data]) {
            if ($event === $kind) {
                return $data;
            }
        }
        return null;
    }

    function captureCase(array $case): array
    {
        $user = beforeCase($case);
        $initialToken = '';
        if (!empty($case['expired'])) {
            $panel = $GLOBALS['fixturePanel'];
            $GLOBALS['fixtureClock'] = 1759990000;
            $initialToken = ExchangePricing::fxQuoteToken($panel, 'product');
            same(true, ExchangePricing::fxQuoteStore($user['id'], ExchangePricing::fxQuoteContextKey('buy', 'fixed-demo'),
                1510, $panel, 'product'), 'Seed an expired Telegram quote');
            unset($GLOBALS['fixtureClock']);
        }
        $apiFirst = attempt(static fn () => miniApp($user, $case, $initialToken));
        $reply = event($apiFirst, 'API response');
        $token = $reply[2]['fx_quote'] ?? null;
        $apiLast = $token === null ? null : attempt(static fn () => miniApp($user, $case, $token));
        $carried = $case['carried'] ?? '800.25';
        $botFirst = attempt(static fn () => telegram($user, $case, $carried));
        $quoteMessage = event($botFirst, 'Telegram message')[1] ?? '';
        $updated = event($botFirst, 'update')[2] ?? null;
        $recheck = str_contains($quoteMessage, 'مبلغ فاکتور به‌روزرسانی شد');
        $botLast = $recheck
            ? attempt(static fn () => telegram($user, $case, $updated === null ? $carried : substr($updated, strlen('demo-code_'))))
            : null;
        return ['api-first' => $apiFirst, 'api-retry' => $apiLast, 'telegram-first' => $botFirst, 'telegram-retry' => $botLast];
    }

    $connect = new FixtureMysqli();
    $pdo = openFixture();
    $cases = [
        'fixed-role' => ['role' => '{"n":"865.5"}'],
        'fixed-zero' => ['amount' => '0'],
        'fixed-extreme' => ['amount' => '9007199254740993'],
        'fixed-negative' => ['amount' => '-100.5'],
        'fixed-fraction-discount' => ['discount' => '7.5'],
        'fixed-small-discount' => ['discount' => '0.5'],
        'fixed-negative-discount' => ['discount' => '-7.5'],
        'fixed-high-discount' => ['discount' => '125.5'],
        'fixed-malformed-price' => ['amount' => 'bad', 'discount' => '7'],
        'fixed-malformed-discount' => ['discount' => 'not-a-percent'],
        'fixed-numeric-prefix' => ['discount' => '7bad'],
        'fixed-coupon' => ['coupon' => 'percent'],
        'fixed-free-coupon' => ['coupon' => 'free', 'carried' => '0'],
        'fixed-coupon-personal' => ['coupon' => 'percent', 'discount' => '7.5'],
        'fixed-coupon-malformed-carried' => ['coupon' => 'percent', 'discount' => 7, 'carried' => 'bad'],
        'fixed-fx' => ['fx' => true, 'role' => '{"n":"865.5"}', 'discount' => '7.5'],
        'fixed-fx-stale' => ['fx' => true, 'expired' => true],
        'fixed-fx-malformed' => ['fx' => true, 'amount' => 'bad', 'discount' => '7'],
        'fixed-fx-coupon' => ['fx' => true, 'coupon' => 'amount', 'coupon-value' => '42.5'],
        'fixed-fx-coupon-personal' => ['fx' => true, 'coupon' => 'percent', 'discount' => '7'],
        'custom-plain' => ['custom' => true, 'discount' => '7.5'],
        'custom-fx' => ['custom' => true, 'fx' => true, 'discount' => '7.5'],
        'custom-coupon' => ['custom' => true, 'coupon' => 'amount', 'coupon-value' => '22.5'],
        'custom-fx-coupon' => ['custom' => true, 'fx' => true, 'coupon' => 'amount', 'coupon-value' => '22.5'],
    ];
    $capture = [];
    foreach ($cases as $name => $case) {
        $capture[$name] = captureCase($case + ['id' => $name]);
    }

    $mode = $argv[1] ?? '';
    $json = json_encode($capture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($mode === '--capture') {
        echo $json, PHP_EOL, hash('sha256', serialize($capture)), PHP_EOL;
        exit;
    }

    same('7f35ff7374915bb62c8616437192eec1a3d9094b02a9d0eca8233ef1d054b553',
        hash('sha256', $json), 'SETUP-025 real handler outputs and calls');
    same('41bf01e83c202d57ba108eb6b77418c6f1e70d55e347ca676ddf149ee8da85ef',
        hash('sha256', serialize($capture)), 'SETUP-025 exact PHP scalar types and call order');
    same('bad', PurchasePriceStages::miniAppPersonalAmount('bad', 0), 'Zero gate does not coerce an amount');
    same(93, PurchasePriceStages::miniAppPersonalAmount('100', 7), 'Exact existing integer result');
    same(7.5, PurchasePriceStages::personalDiscountDelta('100', '7.5'), 'Telegram keeps fractional delta');
    same(92.5, PurchasePriceStages::quoteCheckAmount('100', '7.5'), 'Quote check retains caller discount representation');
    echo 'CORE-029 checkout handler pricing passed (' . count($cases) . ' paired cases, ' . PHP_VERSION . ").\n";
}
