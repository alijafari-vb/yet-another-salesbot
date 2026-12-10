<?php

declare(strict_types=1);

use Faoxima\Api\Handlers\BaseHandler;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Orders\Checkout\CheckoutPreview;
use Faoxima\Orders\Checkout\Schema;
use Faoxima\Telegram\Keyboard\CheckoutKeyboard;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class FixtureStatement extends PDOStatement
{
    protected function __construct(private FixturePdo $owner)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->owner->trace[] = ['execute', $params];
        return parent::execute($params);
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
}

function fixtureConnection(): FixturePdo
{
    $dsn = getenv('FAOXIMA_TEST_DSN');
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false];
    if ($dsn === false) {
        $pdo = new FixturePdo('sqlite::memory:', options: $options);
    } else {
        if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_027_checkout_preview;charset=utf8mb4') {
            throw new InvalidArgumentException('Use the isolated CORE-027 CI database or unset the DSN for SQLite.');
        }
        $pdo = new FixturePdo(
            $dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'),
            $options + [PDO::ATTR_EMULATE_PREPARES => false],
        );
        same([], $pdo->query('SHOW FULL TABLES')->fetchAll(), 'CORE-027 fixture database must be empty');
    }
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FixtureStatement::class, [$pdo]]);
    return $pdo;
}

function walletTrace(string $owner): array
{
    return [['prepare', 'SELECT Balance FROM user WHERE id = ?'], ['execute', [$owner]]];
}

function observeError(callable $call): array
{
    set_error_handler(static function (int $level, string $message): never {
        throw new ErrorException($message, 0, $level);
    });
    try {
        $call();
    } catch (PDOException $error) {
        // Missing-table SQLSTATE and message vary by driver.
        return [$error::class];
    } catch (ErrorException $error) {
        return [$error::class, $error->getMessage()];
    } finally {
        restore_error_handler();
    }
    throw new RuntimeException('Expected preview to fail');
}

$pdo = fixtureConnection();
$pdo->trace = [];
$noTable = observeError(static fn () => Checkout::preview($pdo, [
    'final_price' => 100, 'id_user' => 'fixture', 'checkout_id' => 'fixture-error', 'status' => 'awaiting_choice',
]));
same([PDOException::class], $noTable, 'Wallet query failure still propagates');
same([walletTrace('fixture')[0]], $pdo->trace, 'Failed prepare has no execute');

$driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
$pdo->exec('CREATE TABLE user (id VARCHAR(200) PRIMARY KEY, Balance INT NOT NULL DEFAULT 0)');
$pdo->exec($driver === 'mysql' ? Schema::tableDdl() : <<<'SQL'
    CREATE TABLE checkout_order (
        checkout_id TEXT PRIMARY KEY, id_user TEXT, operation TEXT, op_key TEXT, target TEXT, final_price BIGINT,
        wallet_choice TEXT DEFAULT 'pending', wallet_amount BIGINT DEFAULT 0, external_amount BIGINT,
        status TEXT, expires_at INT DEFAULT 1760003600, created_at INT, updated_at INT
    )
    SQL);

$cases = [
    // fixture => final price, database balance (null means no row), status, enabled split wallet amount
    'split' => [50000, 12000, 'awaiting_choice', 12000],
    'external-two' => [100, 98, 'awaiting_choice', 98],
    'external-one' => [100, 99, 'awaiting_choice', 0],
    'exact-wallet' => [100, 100, 'awaiting_choice', 0],
    'greater-wallet' => [100, 101, 'awaiting_choice', 0],
    'zero-wallet' => [100, 0, 'awaiting_choice', 0],
    'negative-wallet' => [100, -15, 'awaiting_choice', 0],
    'missing-owner' => [100, null, 'awaiting_choice', 0],
    'zero-amount' => [0, 100, 'expired', 0],
    'negative-amount' => [-50, 20, 'expired', 0],
    'one-amount' => [1, 0, 'awaiting_choice', 0],
    'large-amount' => [9007199254740993, 2147483647, 'confirmed', 2147483647],
    'max-amount' => [PHP_INT_MAX, 1, 'awaiting_choice', 1],
    'min-amount' => [PHP_INT_MIN, -2147483648, 'expired', 0],
];

$insertUser = $pdo->prepare('INSERT INTO user (id, Balance) VALUES (?, ?)');
$insertCheckout = $pdo->prepare(
    'INSERT INTO checkout_order (checkout_id, id_user, operation, op_key, target, final_price, external_amount, status, expires_at, created_at, updated_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
);
foreach ($cases as $key => [$amount, $balance, $status]) {
    if ($balance !== null) {
        $insertUser->execute([$key, $balance]);
    }
    $insertCheckout->execute([
        "checkout-$key", $key, 'getconfigafterpay', 'getconfigafterpay|plan-demo', 'plan-demo',
        $amount, $amount, $status, 1760003600, 1760000000, 1760000000,
    ]);
}
$rows = $pdo->query(
    'SELECT checkout_id, id_user, operation, target, final_price, wallet_choice, wallet_amount, external_amount, status, expires_at
    FROM checkout_order',
)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$pdo->beginTransaction();

$handler = new class extends BaseHandler {
    public function __construct()
    {
        // The adapter gets already-selected data, so it needs no unrelated setting lookup.
    }

    public function handle(): void
    {
        throw new LogicException('Fixture uses the existing payload method directly.');
    }

    public function payload(array $row, array $preview): array
    {
        return $this->checkoutPayload($row, $preview, $preview['can_use_wallet'] && $preview['status'] === 'awaiting_choice');
    }
};
$button = static fn (string $id, string $label, string $callback): array => ['text' => $label, 'callback_data' => $callback];
$text = static fn (string $id, string $default): string => $default;
$capture = ['query_error' => $noTable];
$mode = $argv[1] ?? '';
foreach ($cases as $key => [$amount, $balance, $status, $wallet]) {
    $id = "checkout-$key";
    $row = ['checkout_id' => $id] + $rows[$id];
    $pdo->trace = [];
    $preview = Checkout::preview($pdo, $row);
    same(walletTrace($key), $pdo->trace, "$key one wallet read with the exact owner");
    same([
        'checkout_id' => $id,
        'final_price' => $amount,
        'recorded_balance' => $balance ?? 0,
        'available_balance' => max(0, $balance ?? 0),
        'can_use_wallet' => $wallet > 0,
        'use_wallet' => ['wallet_amount' => $wallet, 'external_amount' => $amount - $wallet],
        'no_wallet' => ['wallet_amount' => 0, 'external_amount' => $amount],
        'status' => $status,
    ], $preview, "$key actual checkout and exact PHP types");
    if ($mode !== '--capture') {
        same($preview, CheckoutPreview::fromState($row, $amount, [
            'balance' => $balance ?? 0, 'available' => max(0, $balance ?? 0),
        ]), "$key pure projection");
    }
    $capture[$key] = [
        'preview' => $preview,
        'api' => $handler->payload($row, $preview),
        'telegram' => CheckoutKeyboard::choice($preview, $button, $text),
        'trace' => $pdo->trace,
    ];
    same(walletTrace($key), $pdo->trace, "$key adapter adds no query");
}

$row = ['checkout_id' => 41, 'id_user' => 'split', 'final_price' => '100.89', 'status' => 5];
$pdo->trace = [];
$cast = Checkout::preview($pdo, $row);
same([100, '41', '5'], [$cast['final_price'], $cast['checkout_id'], $cast['status']], 'Existing PHP casts, including truncation');
same(walletTrace('split'), $pdo->trace, 'Cast case wallet lookup');
$capture['legacy-casts'] = $cast;
$fallback = Checkout::preview(null, $row);
same([0, 0, false], [$fallback['recorded_balance'], $fallback['available_balance'], $fallback['can_use_wallet']], 'Non-PDO zero fallback');
$capture['without-pdo'] = $fallback;
foreach (['final_price', 'id_user', 'checkout_id', 'status'] as $missing) {
    $pdo->trace = [];
    $invalid = array_diff_key($row, [$missing => true]);
    $error = observeError(static fn () => Checkout::preview($pdo, $invalid));
    same([ErrorException::class, "Undefined array key \"$missing\""], $error, 'Original missing field warning');
    $trace = in_array($missing, ['checkout_id', 'status'], true) ? walletTrace('split') : [];
    same($trace, $pdo->trace, 'Original cast and query order on warning');
    $capture["missing-$missing"] = ['error' => $error, 'trace' => $trace];
}
$pdo->rollBack();

$json = json_encode($capture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($mode === '--capture') {
    echo $json, PHP_EOL;
    echo hash('sha256', serialize($capture)), PHP_EOL;
    exit;
}
same('ce461d033fd9d2970edac266f8375901b1843c32e421364a82bf208c6b3b3bc1', hash('sha256', $json), 'SETUP-023 legacy preview and adapter JSON bytes');
same('fca67108ec9b26e05937052772a2bc681f821b8ab04dcc00737a776b20296a25', hash('sha256', serialize($capture)), 'SETUP-023 exact PHP types and key order');

if ($mode === '--benchmark') {
    $row = ['checkout_id' => 'checkout-split', 'id_user' => 'split', 'final_price' => 50000, 'status' => 'awaiting_choice'];
    $state = ['balance' => 12000, 'available' => 12000];
    $operations = [
        'Checkout::preview including PDO' => static function () use ($pdo, $row): array {
            $pdo->trace = [];
            return Checkout::preview($pdo, $row);
        },
        'CheckoutPreview::fromState' => static fn () => CheckoutPreview::fromState($row, 50000, $state),
    ];
    foreach ($operations as $label => $operation) {
        $samples = [];
        for ($round = 0; $round < 10; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < 10000; $i++) {
                $operation();
            }
            if ($round > 0) {
                $samples[] = (hrtime(true) - $start) / 10000000;
            }
        }
        sort($samples);
        printf("%s: %.3f µs/op median (%.3f–%.3f)\n", $label, $samples[4], min($samples), max($samples));
    }
}
printf("CORE-027 checkout preview passed (PHP %s, %s, %d checkout rows).\n", PHP_VERSION, $driver, count($cases));
