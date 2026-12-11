<?php

declare(strict_types=1);

namespace Faoxima\Services\Fulfillment {
    function time(): int { return 1760000017; }
}

namespace Faoxima\Payments\Settlement {
    function random_bytes(int $length): string { return str_repeat('r', $length); }
}

namespace {
    use Faoxima\Admin\Reporting\ManualSales;
    use Faoxima\Core\Money\ExactRatio;
    use Faoxima\Core\Money\Money;
    use Faoxima\Services\Fulfillment\RefundAmountCalculation as Calculation;
    use Faoxima\Services\Fulfillment\SubscriptionRefunds as Refunds;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
    restore_exception_handler();

    const NOW = 1760000017;

    function same(mixed $expected, mixed $actual, string $test): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException($test . ': ' . var_export($actual, true));
        }
    }

    final class RefundStatement extends PDOStatement
    {
        protected function __construct(private FixturePdo $owner)
        {
        }

        public function execute(?array $params = null): bool
        {
            $this->owner->trace[] = ['execute', $params];
            return parent::execute($params);
        }

        public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
        {
            $this->owner->trace[] = ['bind', $param, $value, $type];
            return parent::bindValue($param, $value, $type);
        }
    }

    final class FixturePdo extends PDO
    {
        public array $trace = [];

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->trace[] = ['prepare', $query];
            return parent::prepare($query, $options);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $this->trace[] = ['query', $query];
            return parent::query($query, $fetchMode, ...$fetchModeArgs);
        }

        public function exec(string $statement): int|false
        {
            $this->trace[] = ['exec', $statement];
            return parent::exec($statement);
        }

        public function beginTransaction(): bool
        {
            $this->trace[] = ['begin'];
            return parent::beginTransaction();
        }

        public function commit(): bool
        {
            $this->trace[] = ['commit'];
            return parent::commit();
        }

        public function rollBack(): bool
        {
            $this->trace[] = ['rollback'];
            return parent::rollBack();
        }
    }

    final class FixtureProvider
    {
        /** @var list<array> */
        public array $responses = [];

        public function __construct(private FixturePdo $pdo)
        {
        }

        public function DataUser(string $panel, string $name, string $mode, string $id): array
        {
            $this->pdo->trace[] = ['provider read stub', $panel, $name, $mode, $id];
            return array_shift($this->responses) ?? throw new LogicException('Unexpected provider read.');
        }

        public function RemoveUser(string $panel, string $name): array
        {
            $this->pdo->trace[] = ['provider removal stub', $panel, $name];
            return ['status' => 'successful'];
        }
    }

    function database(): FixturePdo
    {
        $dsn = getenv('FAOXIMA_TEST_DSN');
        if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_033_refund_calculation;charset=utf8mb4') {
            throw new InvalidArgumentException('Use the isolated CORE-033 loopback fixture database.');
        }

        $pdo = new FixturePdo($dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        same(false, $pdo->query('SHOW FULL TABLES')->fetchColumn(), 'Fixture schema must start empty');
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RefundStatement::class, [$pdo]]);
        foreach ([
            'CREATE TABLE marzban_panel (name_panel VARCHAR(40) PRIMARY KEY, type VARCHAR(20))',
            "CREATE TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(40), Status VARCHAR(40),
                name_product VARCHAR(40), Service_location VARCHAR(40), Service_time VARCHAR(40), price_product VARCHAR(40),
                time_sell VARCHAR(40) DEFAULT '1700000000', discount_amount VARCHAR(40), discount_code VARCHAR(40),
                user_info TEXT, source_panel_code VARCHAR(40), bottype VARCHAR(40)) ENGINE=InnoDB",
            'CREATE TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40),
                username VARCHAR(40), description TEXT, status VARCHAR(25)) ENGINE=InnoDB',
            'CREATE TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(40),
                status VARCHAR(20), type VARCHAR(30), value TEXT, price VARCHAR(40), time VARCHAR(40), output TEXT) ENGINE=InnoDB',
            'CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT) ENGINE=InnoDB',
            'CREATE TABLE wallet_ledger (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10),
                amount INT, balance_after INT, category VARCHAR(40), description TEXT, id_order VARCHAR(40), ref_table VARCHAR(40), ref_id VARCHAR(40)) ENGINE=InnoDB',
            'CREATE TABLE nm_config_stock (assigned_invoice VARCHAR(40)) ENGINE=InnoDB',
            'CREATE TABLE queued_renewal (id_invoice VARCHAR(40), status VARCHAR(30))',
            "CREATE TABLE setting (redis_enabled VARCHAR(20))",
            "INSERT INTO setting VALUES ('off')",
            "INSERT INTO user VALUES ('10', 1000)",
            "INSERT INTO marzban_panel VALUES ('fixture-generic', 'marzban'), ('fixture-rebecca', 'rebecca')",
        ] as $statement) {
            $pdo->exec($statement);
        }
        return $pdo;
    }

    function observe(FixturePdo $pdo, callable $call): array
    {
        $pdo->trace = [];
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        });
        try {
            $outcome = ['return' => $call()];
        } catch (TypeError | ErrorException $error) {
            $outcome = ['error' => [$error::class, $error->getMessage()]];
        } finally {
            restore_error_handler();
        }
        return [$outcome, $pdo->trace];
    }

    function evidence(array $invoice, array $replace = []): array
    {
        return [
            'status' => 'active', 'panel_user_id' => '46',
            'rebecca_refund_evidence' => $replace + [
                'username' => $invoice['username'], 'status' => 'active', 'usage_bytes' => 250,
                'data_limit' => 1000, 'expire' => NOW + 43200,
            ],
        ];
    }

    function amountCase(FixturePdo $pdo, array $invoice, array $live): array
    {
        return [
            'amount' => observe($pdo, static fn () => Refunds::automaticAmount($pdo, $invoice, $live, NOW)),
            'quote' => observe($pdo, static fn () => Refunds::automaticQuote($pdo, $invoice, $live)),
        ];
    }

    function invoiceFixture(string $id): array
    {
        return ['id_invoice' => $id, 'id_user' => '10', 'username' => $id, 'Status' => 'active', 'name_product' => 'plan',
            'Service_location' => 'fixture-generic', 'Service_time' => '1', 'price_product' => '10000'];
    }

    function addEvent(FixturePdo $pdo, array $invoice, string $kind, string $price, string $time, array $terms = [],
        array $output = [], string $state = 'done', ?string $rawValue = null): void
    {
        $pdo->prepare('INSERT INTO service_other (id_user, username, status, type, value, price, time, output) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$invoice['id_user'], $invoice['username'], $state, $kind,
                $rawValue ?? json_encode(['invoice_id' => $invoice['id_invoice']] + $terms, JSON_THROW_ON_ERROR),
                $price, $time, json_encode($output, JSON_THROW_ON_ERROR)]);
    }

    $pdo = database();
    $plain = invoiceFixture('terms');
    $generic = ['status' => 'active', 'data_limit' => '1000', 'used_traffic' => '500', 'expire' => NOW + 43200];
    $rebecca = ['Service_location' => 'fixture-rebecca'] + $plain;
    $cases = [
        'bounded' => [$plain, $generic],
        'no-bounds' => [$plain, ['status' => 'active']],
        'time-only' => [$plain, ['data_limit' => 0] + $generic],
        'traffic-only' => [$plain, ['expire' => 0] + $generic],
        'on-hold' => [$plain, ['status' => 'on_hold']],
        'over-capacity' => [$plain, ['used_traffic' => '2010'] + $generic],
        'negative-usage-clamp' => [$plain, ['used_traffic' => '-100'] + $generic],
        'future-time-clamp' => [$plain, ['expire' => NOW + 90000] + $generic],
        'zero-paid' => [['price_product' => '0'] + $plain, $generic],
        'negative-paid' => [['price_product' => '-10'] + $plain, $generic],
        'large-paid' => [['price_product' => '9007199254740995'] + $plain, ['expire' => 0] + $generic],
        'max-paid' => [['price_product' => '9223372036854775807'] + $plain, ['expire' => 0] + $generic],
        'fractional-paid-and-term' => [['price_product' => '10000.98', 'Service_time' => '1.5'] + $plain,
            ['data_limit' => '1000.9', 'used_traffic' => '250.8'] + $generic],
        'malformed-paid' => [['price_product' => 'bad'] + $plain, $generic],
        'malformed-term' => [['Service_time' => 'bad'] + $plain, $generic],
        'malformed-traffic' => [$plain, ['used_traffic' => new stdClass()] + $generic],
        'malformed-unused-traffic' => [$plain, ['used_traffic' => new stdClass(), 'data_limit' => 0] + $generic],
        'expiry-at-quote-minute' => [$plain, ['expire' => NOW - 37] + $generic],
        'expiry-at-now' => [$plain, ['expire' => NOW] + $generic],
        'expiry-one-second-after' => [$plain, ['expire' => NOW + 1] + $generic],
        'manual-invoice' => [['bottype' => ManualSales::INVOICE_TYPE] + $plain, $generic],
        'unknown-provider-state' => [$plain, ['status' => 'Unsuccessful']],
        'rebecca-known' => [$rebecca, evidence($rebecca)],
        'rebecca-unknown-usage' => [$rebecca, evidence($rebecca, ['usage_bytes' => null])],
        'rebecca-zero-or-masked-usage' => [$rebecca, evidence($rebecca, ['usage_bytes' => 0])],
        'rebecca-malformed-usage' => [$rebecca, evidence($rebecca, ['usage_bytes' => '250'])],
        'rebecca-wrong-identity' => [$rebecca, evidence($rebecca, ['username' => 'other'])],
        'rebecca-unknown-expired' => [$rebecca, evidence($rebecca, ['usage_bytes' => null, 'expire' => NOW - 37])],
        'rebecca-known-expired' => [$rebecca, evidence($rebecca, ['status' => 'expired', 'expire' => NOW - 37])],
        'rebecca-bad-term-expired' => [['Service_time' => 'bad'] + $rebecca, evidence($rebecca, ['expire' => NOW - 37])],
        'rebecca-on-hold-unknown' => [$rebecca, ['status' => 'on_hold', 'panel_user_id' => '46']],
        'rebecca-on-hold-stock' => [['source_panel_code' => 'fixture-stock', 'user_info' => 'fixture'] + $rebecca, ['status' => 'on_hold']],
    ];

    foreach (['reset', 'additive', 'reserved', 'before-and-after', 'overflow-extras'] as $name) {
        $row = invoiceFixture($name);
        if ($name !== 'overflow-extras') {
            $plan = ['status' => true, 'plan' => ['policy' => $name === 'additive' ? 'carry_all' : 'reset_all']];
            addEvent($pdo, $row, 'extend_user', '8000', (string) (NOW - 30), ['Service_time' => '2'],
                $name === 'reserved' ? ['queued' => true] + $plan : $plan);
        }
        if ($name === 'before-and-after') {
            addEvent($pdo, $row, 'extra_user', '9000', (string) (NOW - 90));
            addEvent($pdo, $row, 'extra_user', '2000.9', (string) (NOW - 20));
            addEvent($pdo, $row, 'extra_time_user', '1000', (string) (NOW - 30));
            addEvent($pdo, $row, 'extra_user', '8000', (string) (NOW - 10), state: 'pending');
            addEvent($pdo, $row, 'extra_user', '8000', (string) (NOW - 10), rawValue: 'malformed');
            addEvent($pdo, ['id_user' => '20'] + $row, 'extra_user', '8000', (string) (NOW - 10));
        }
        if ($name === 'overflow-extras') {
            $row['price_product'] = (string) PHP_INT_MAX;
            addEvent($pdo, $row, 'extra_user', '5000', (string) (NOW - 20));
        }

        $cases["event-$name"] = [$row, $generic];
    }
    $capture = [];
    foreach ($cases as $label => [$invoice, $live]) {
        $capture[$label] = amountCase($pdo, $invoice, $live);
    }

    $provider = new FixtureProvider($pdo);
    $bindInvoice = $pdo->prepare('INSERT INTO invoice (id_invoice, id_user, username, Status, name_product, Service_location,
        Service_time, price_product, source_panel_code, user_info) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    foreach (['quote-changed', 'unknown-evidence', 'lost-evidence', 'known-approval', 'queued', 'stock', 'national', 'manual'] as $case) {
        $invoice = ['Service_location' => 'fixture-rebecca'] + invoiceFixture($case);
        $stock = in_array($case, ['stock', 'national'], true);
        $status = $case === 'national' ? 'nm_refund_pending' : 'active';
        $bindInvoice->execute([$case, '10', $case, $status, 'plan', 'fixture-rebecca', '1', '10000',
            $stock ? 'fixture-stock' : null, json_encode(['username' => $case, 'panel_user_id' => '46'], JSON_THROW_ON_ERROR)]);
        if ($case === 'queued') {
            $pdo->prepare("INSERT INTO queued_renewal VALUES (?, 'pending')")->execute([$case]);
        }
        $id = $case === 'national' ? Refunds::registerNational($pdo, $case) : Refunds::register($pdo, $case, '10', 'fixture', '46')['id'];
        $known = evidence($invoice);
        $unknown = evidence($invoice, ['usage_bytes' => null]);
        $provider->responses = match ($case) {
            'quote-changed' => [$known],
            'unknown-evidence' => [$unknown],
            'lost-evidence' => [$known, $unknown],
            'known-approval' => [$known, $known],
            'manual' => [$unknown, $unknown],
            default => [],
        };
        $requested = match ($case) {
            'lost-evidence', 'known-approval' => 3753,
            'stock', 'national' => 10000,
            'manual' => 3400,
            default => 1,
        };
        $capture["approve-$case"] = observe($pdo, static fn () => Refunds::approve($pdo, $provider, $id, $requested, $case !== 'manual', 'fixture-admin'));
        same([], $provider->responses, "All expected synthetic provider observations were consumed for $case");
        $capture["approve-$case"][2] = Refunds::request($pdo, $id);
    }
    $capture['recorded-credits'] = $pdo->query('SELECT ref_id, amount, balance_after FROM wallet_ledger ORDER BY id')
        ->fetchAll(PDO::FETCH_ASSOC);

    $json = json_encode($capture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $digest = hash('sha256', serialize($capture));
    if (($argv[1] ?? '') === '--capture') {
        echo $json, PHP_EOL, $digest, PHP_EOL;
        exit;
    }
    same('7dd12af9f371c75ce8ac9410f6a13d97c46c10b2d73d9aed2bffdef0d70f050f', hash('sha256', $json), 'SETUP-028 captured outputs and ordered effects');
    same('f6cd77c534c5aa74838722b6356ba49872fb249c372cc7cc08487f82f73f1abf', $digest, 'SETUP-028 exact PHP scalar types');
    foreach ([
        'quote-changed' => 'quote_changed', 'unknown-evidence' => 'manual_amount_required',
        'lost-evidence' => 'manual_amount_required', 'known-approval' => 'refunded', 'queued' => 'queued_renewal',
        'stock' => 'refunded', 'national' => 'refunded', 'manual' => 'refunded',
    ] as $case => $expected) {
        same($expected, $capture["approve-$case"][0]['return']['status'] ?? null, "Approve $case outcome");
    }
    same(['known-approval', 'stock', 'national', 'manual'], array_column($capture['recorded-credits'], 'ref_id'), 'Only approved fixture paths post credits');
    same('waiting', $capture['approve-lost-evidence'][2]['status'], 'Changed evidence restores the unstarted claim');

    $bound = static fn (string $remaining, string $total): array => ['remaining' => $remaining, 'total' => $total];
    foreach ([
        ['1000', $bound('2', '3'), $bound('3', '7'), ExactRatio::FLOOR, '285', 285, 0],
        ['1000', $bound('2', '3'), $bound('3', '7'), ExactRatio::CEILING, '286', 285, 1],
        ['100', $bound('29', '100'), null, ExactRatio::FLOOR, '29', 28, 1],
        ['9007199254740995', $bound('1', '2'), null, ExactRatio::FLOOR, '4503599627370497', 4503599627370498, -1],
        ['9223372036854775807', $bound('1', '1'), null, ExactRatio::FLOOR, '9223372036854775807', PHP_INT_MIN, 1],
        ['-5', null, $bound('1', '2'), ExactRatio::HALF_EVEN, '-2', -3, 1],
        ['9007199254740995', null, $bound('0', '9223372036854775807'), ExactRatio::FLOOR, '0', 0, 0],
    ] as [$value, $traffic, $time, $mode, $expected, $legacy, $ordering]) {
        $result = Calculation::compareVerified(Money::irr($value), $traffic, $time, $mode);
        same([$expected, $legacy, $ordering], [(string) $result['exact']->amountMinor, $result['legacy_approximation'], $result['comparison']],
            "Synthetic exact comparison for $value");
    }
    foreach ([
        $bound('-1', '7'), $bound('9', '7'), $bound('0', '0'), $bound('1.5', '7'),
        $bound('0', '1e3'), ['remaining' => 1, 'total' => '7'], ['total' => '2'], $bound('0', '9223372036854775808'),
    ] as $invalid) {
        try {
            Calculation::compareVerified(Money::irr('1000'), null, $invalid, ExactRatio::FLOOR);
        } catch (InvalidArgumentException | OverflowException) {
            continue;
        }
        throw new RuntimeException('Invalid canonical bounds accepted.');
    }
    try {
        Calculation::compareVerified(Money::irr('0'), null, null, null);
        throw new RuntimeException('Missing rounding mode accepted.');
    } catch (InvalidArgumentException) {
    }

    if (($argv[1] ?? '') === '--benchmark') {
        $value = Money::irr('12501');
        $traffic = $bound('177', '997');
        $time = $bound('65023', '86400');
        [$price, $limit, $expire, $days, $used] = [12501, 997, NOW + 65023, 1.0, 820];
        $operations = [
            'baseline inline arithmetic' => static function () use ($price, $limit, $expire, $days, $used): int {
                $traffic = $limit > 0 ? max(0, min(1, ($limit - (int) $used) / $limit)) : 1;
                $time = $expire <= 0 ? 1 : ($days > 0 ? max(0, min(1, ($expire - NOW) / ($days * 86400))) : 0);
                return (int) floor($price * $traffic * $time);
            },
            'extracted legacy arithmetic' => static fn () => Calculation::legacyRemaining($price, $limit, $expire, $days, $used, NOW),
            'synthetic exact comparison' => static fn () => Calculation::compareVerified($value, $traffic, $time, ExactRatio::FLOOR),
        ];
        foreach ($operations as $name => $operation) {
            $samples = [];
            for ($batch = 0; $batch < 8; ++$batch) {
                $start = hrtime(true);
                for ($i = 0; $i < 3000; ++$i) {
                    $operation();
                }
                if ($batch > 0) {
                    $samples[] = (hrtime(true) - $start) / 3000000;
                }
            }
            sort($samples);
            printf("%s: %.3f µs/op median (%.3f–%.3f)\n", $name, $samples[3], min($samples), max($samples));
        }
    }

    printf("CORE-033 refund parity passed (%d amount/quote pairs and 8 approval attempts, PHP %s).\n", count($cases), PHP_VERSION);
}
