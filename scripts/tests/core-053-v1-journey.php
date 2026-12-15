<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers {
    function sendmessage(string $owner, string $text, ...$args): array
    {
        $GLOBALS['core053Deliveries'][] = [$owner, $text];
        return ['ok' => true];
    }
}

namespace Faoxima\Telegram\Support {
    function sendmessage(string $owner, string $text, ...$args): array
    {
        $GLOBALS['core053Replies'][] = [$owner, $text];
        return ['ok' => true];
    }
}

namespace {
    use Faoxima\Admin\Reporting\ManualSales;
    use Faoxima\Admin\Reporting\ManualSalesPeople as People;
    use Faoxima\Admin\Reporting\ManualSubscriptionRename as Rename;
    use Faoxima\Admin\Security\TelegramAccess;
    use Faoxima\Admin\Telegram\Handlers\ManualSaleConversation;
    use Faoxima\Services\Panels\ManagePanel;
    use Faoxima\Services\Renewal\ReservationStore;
    use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

    require_once __DIR__ . '/core-045-rebecca-writer-boundaries.php';

    function core053InstallTelegram(PDO $pdo): void
    {
        $pdo->exec("INSERT INTO shopSetting VALUES ('qr_disabled','1')");
        People::install($pdo);
    }

    function core053ManualJourney(PDO $pdo, Core041RebeccaFixture $fixture, bool $baseline = false): ?array
    {
        $GLOBALS['core053Deliveries'] = $GLOBALS['core053Replies'] = [];
        $GLOBALS['ManagePanel'] = new ManagePanel();
        $owner = People::createPerson($pdo, 'Current fixture owner');
        $debtor = People::createPerson($pdo, 'Historical fixture debtor');
        $admin = '101';
        $access = TelegramAccess::forSender($admin, [$admin]);
        $command = static function (string $input, bool $isCallback = true) use ($pdo, $access, $admin): void {
            $user = $pdo->query("SELECT * FROM user WHERE id='101'")->fetch(PDO::FETCH_ASSOC);
            $message = ['chat' => ['type' => 'private', 'id' => $admin]];
            $update = $isCallback ? ['callback_query' => ['data' => 'adminsale:' . $input, 'message' => $message]]
                : ['message' => $message + ['text' => $input]];
            core043Check(ManualSaleConversation::handle($pdo, $access, 'administrator', $update, $user),
                'Run the actual private manual sale conversation.');
        };
        $draftId = static fn (): string => json_decode($pdo->query("SELECT Processing_value FROM user WHERE id='101'")->fetchColumn(), true)['id'];
        $finance = static fn (): array => [$pdo->query('SELECT * FROM wallet_ledger ORDER BY id_user')->fetchAll(PDO::FETCH_ASSOC),
            $pdo->query('SELECT * FROM Payment_report ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            $pdo->query('SELECT id,Balance FROM user ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
        $originalBalances = $finance();
        $account = 9007199254740993;
        $route = '/api/users/by-id/' . $account;

        $command('new');
        $sale = $draftId();
        $name = 'journey-first';
        foreach ([$name, '4', '15', '4312'] as $entry) {
            $command($entry, false);
        }
        $command("status:$sale:paid");
        $fixture->set(array_replace(core044FixtureRoutes($name, $account), [$route => [503, '{}']]));
        $fixture->clearCalls();
        $command("finish:$sale");
        $command("finish:$sale");
        $writes = core043Writes($fixture);
        core043Check(ManualSales::find($pdo, $sale)['state'] === 'review' && ManualSales::history($pdo, $sale) === []
            && empty($GLOBALS['core053Deliveries']) && count($writes) === 1 && $writes[0][0] === 'POST',
            'Interrupted issue and a repeated command leave one original attempt under review.');
        $issued = json_decode($writes[0][2], true, flags: JSON_THROW_ON_ERROR);
        $live = ['id' => $account, 'username' => $name, 'status' => 'active', 'expire' => $issued['expire'],
            'data_limit' => $issued['data_limit'], 'used_traffic' => 0, 'subscription_url' => '/fixture/initial'];
        $fixture->set([$route => core044Json(200, $live)]);
        $fixture->clearCalls();
        $command("verify:$sale");
        $command("verify:$sale");
        $link = $fixture->origin . '/fixture/initial';
        core043Check(ManualSales::find($pdo, $sale)['state'] === 'delivered'
            && (string) ManualSales::history($pdo, $sale)[0]['amount'] === '4312'
            && count(ManualSales::history($pdo, $sale)) === 1 && count($GLOBALS['core053Deliveries']) === 1
            && str_contains($GLOBALS['core053Deliveries'][0][1], $link) && $fixture->calls() === [['GET', $route]],
            'The same-ID read-only issue recovery delivers once and records one receipt.');
        People::linkSubscription($pdo, $sale, $owner, $admin);
        People::linkOrderDebtor($pdo, $sale, $sale, $debtor, $admin);
        $history = static fn (): array => [ManualSales::find($pdo, $sale), ManualSales::history($pdo, $sale),
            $pdo->query('SELECT * FROM admin_manual_sale_price ORDER BY sale_id,revision')->fetchAll(PDO::FETCH_ASSOC)];
        $originalHistory = $history();

        $newName = 'journey-current';
        $newLive = array_replace($live, ['username' => $newName, 'subscription_url' => '/fixture/renamed']);
        $fixture->set(['/api/admin' => core043Admin(),
            "GET $route" => [...array_fill(0, 5, core044Json(200, $live)), core044Json(200, $newLive)],
            "PATCH $route" => core044Json(200, $newLive)]);
        $fixture->clearCalls();
        $intent = Rename::preview($pdo, $sale, $admin, $newName);
        core043Check(Rename::apply($pdo, $intent) === 'confirmed' && Rename::apply($pdo, $intent) === 'confirmed'
            && count(core043Writes($fixture)) === 1 && $history() === $originalHistory
            && ManualSales::subscription($pdo, $sale)['username'] === $newName,
            'Rename retains the original subscription, order, receipt and price records.');
        if (!$baseline) {
            $GLOBALS['core053Deliveries'] = [];
            $fixture->set([$route => core044Json(200, $newLive)]);
            $fixture->clearCalls();
            $command("subshare:$sale");
            core043Check(count($GLOBALS['core053Deliveries']) === 1
                && str_contains($GLOBALS['core053Deliveries'][0][1], '/fixture/renamed') && $fixture->calls() === [['GET', $route]],
                'Telegram shares the renamed account by the same numeric ID.');
            $fixture->set([$route => [503, '{}']]);
            $fixture->clearCalls();
            $command("subshare:$sale");
            core043Check(count($GLOBALS['core053Deliveries']) === 1 && $fixture->calls() === [['GET', $route]],
                'An unavailable current read does not send an old credential.');
        }

        $command("renew:$sale");
        $renew = $draftId();
        foreach (['7', '20', '5017'] as $entry) {
            $command($entry, false);
        }
        $command("status:$renew:paid");
        $fixture->set([$route => core044Json(200, $newLive), "PUT $route" => [200, '{}']]);
        $fixture->clearCalls();
        $command("finish:$renew");
        $command("finish:$renew");
        $journal = ReservationStore::opFind($pdo, $renew);
        $writes = core043Writes($fixture);
        core043Check(ManualSales::find($pdo, $renew)['state'] === 'review' && ManualSales::history($pdo, $renew) === []
            && ReservationStore::opStage($journal) === 'modify_sent' && count($writes) === 1 && $writes[0][0] === 'PUT',
            'An uncertain renewal retains the same order and journal without repeating the write or issuing a receipt.');
        $target = json_decode($journal['target_state'], true, flags: JSON_THROW_ON_ERROR);
        $renewed = array_replace($newLive, ['data_limit' => $target['data_limit'], 'expire' => $target['expire'],
            'subscription_url' => '/fixture/renewed']);
        $fixture->set([$route => core044Json(200, $renewed)]);
        $fixture->clearCalls();
        $start = hrtime(true);
        $command("verify:$renew");
        $elapsed = (hrtime(true) - $start) / 1e6;
        if ($baseline) {
            core043Check(ManualSales::find($pdo, $renew)['state'] === 'review' && ManualSales::history($pdo, $renew) === []
                && $fixture->calls() === [['GET', $route]], 'Baseline holds a same-ID renewal with rotated credential.');
            printf("CORE-053 baseline held renewal after %.2f ms and one read.\n", $elapsed);
            return null;
        }
        $command("verify:$renew");
        $sub = ManualSales::subscription($pdo, $sale);
        $order = ManualSales::find($pdo, $renew);
        core043Check($order['state'] === 'delivered' && $order['subscription_id'] === $sale && (string) $order['amount'] === '5017'
            && $sub['provider_id'] === (string) $account && $sub['username'] === $newName && $sub['link'] === $fixture->origin . '/fixture/renewed'
            && ReservationStore::opStage(ReservationStore::opFind($pdo, $renew)) === 'reconciled'
            && $history() === $originalHistory && count(ManualSales::history($pdo, $renew)) === 1
            && $fixture->calls() === [['GET', $route]] && $finance() === $originalBalances,
            'One read reconciles the original renewal with rotated credentials and an independent exact receipt.');
        core043Check(People::dossier($pdo, $debtor)['active']['paid'] === '4312'
            && $pdo->query("SELECT person_id FROM admin_manual_subscription_person WHERE subscription_id=" . $pdo->quote($sale))->fetchColumn() === $owner,
            'Historical debtor and current owner keep their distinct associations.');

        $command('new');
        $failed = $draftId();
        foreach (['journey-refused', '2', '15', '120'] as $entry) {
            $command($entry, false);
        }
        $command("status:$failed:paid");
        $fixture->set(['/api/user/journey-refused' => [404, '{"detail":"User not found"}'],
            'POST /api/v2/users' => [400, '{"detail":"invalid request body"}']]);
        $fixture->clearCalls();
        $command("finish:$failed");
        $command("finish:$failed");
        core043Check(ManualSales::find($pdo, $failed)['state'] === 'failed' && ManualSales::history($pdo, $failed) === []
            && count(core043Writes($fixture)) === 1 && $finance() === $originalBalances,
            'An exact pre-commit provider rejection produces a failed order without a receipt or a second write.');
        printf("CORE-053 stable journey PHP %s / %s passed. Same-ID renewal recovery %.2f ms.\n",
            PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $elapsed);
        return ['subscription' => $sale, 'renewal' => $renew, 'rejected' => $failed, 'owner' => $owner, 'debtor' => $debtor,
            'provider' => (string) $account, 'receipt' => $originalHistory[1]];
    }

    if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
        return;
    }

    $dsn = (string) getenv('FAOXIMA_TEST_DSN');
    core043Check(PHP_SAPI === 'cli'
        && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_053_v1_journey;charset=utf8mb4\z/', $dsn) === 1,
        'Use the exact isolated CORE-053 database.');
    define('RX_APP_RUNTIME_LOADED', true);
    define('RX_RN_VERIFY_DELAYS', '0');
    $pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $baseline = in_array('--baseline', $argv, true);
    $fixture = new Core041RebeccaFixture();
    try {
        core045Setup($pdo, $fixture->origin);
        $pdo->exec('ALTER TABLE user ADD step VARCHAR(32) DEFAULT \'home\', ADD Processing_value TEXT');
        $pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(8), panel_curl_timeout INT)");
        $pdo->exec("INSERT INTO setting VALUES ('off',5)");
        $pdo->exec('CREATE TABLE textbot (id_text VARCHAR(100), text TEXT)');
        $pdo->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value TEXT)');
        RebeccaAccountClaims::install($pdo);
        core053InstallTelegram($pdo);
        $pdo->denyDdl = true;
        core053ManualJourney($pdo, $fixture, $baseline);
    } finally {
        $fixture->stop();
    }
}
