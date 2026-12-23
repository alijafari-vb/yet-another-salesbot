<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\{CheckoutChannels, SellerLocalPolicy};

// Only the synthetic registrations of the policy runner are available to these two processes.
if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require dirname(__DIR__, 3) . '/src/bootstrap.php';
    restore_exception_handler();
    ini_set('display_errors', 'stderr');
    $db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Missing test database'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $channels = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'));
    $name = $argv[1];
    $actor = $channels[$name]['registrationOwner'];
    $run = static fn (array $body) => SellerLocalPolicy::handle($db, $name, $channels, null, $actor, $body);
    foreach (['off', 'inherit'] as $mode) {
        $current = $run(['phase' => 'read']);
        $reference = bin2hex(random_bytes(16));
        echo "review\n";
        if (!fgets(STDIN)) exit(1);
        $review = $run(['phase' => 'review', 'id' => $current['actions']['n59']['id'],
            'reference' => $reference, 'values' => ['set3_bulk' => $mode]]);
        echo "commit\n";
        if (!fgets(STDIN)) exit(1);
        $saved = $run(['phase' => 'commit', 'token' => $review['token'], 'reference' => $reference]);
        if ($saved['inputs']['set3_bulk']['value'] !== $mode) exit(1);
    }
    exit(0);
}

// Both shops start with no local revisions. Synchronize before the first insert into each sparse index.
$workers = [];
try {
    foreach (['blue', 'green'] as $name) {
        $worker = proc_open([PHP_BINARY, __FILE__, $name], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        checkPolicy(is_resource($worker), "Cannot start $name");
        $workers[$name] = [$worker, ...$pipes];
    }
    foreach (['review', 'commit', 'review', 'commit'] as $phase) {
        foreach ($workers as $name => [, , $out]) {
            $waiting = [$out];
            $write = $error = null;
            checkPolicy(stream_select($waiting, $write, $error, 15) === 1 && fgets($out) === "$phase\n",
                "Worker $name failed before $phase");
        }
        foreach ($workers as [, $in]) fwrite($in, "continue\n");
    }
} finally {
    $codes = [];
    foreach ($workers as $name => [$worker, $input, $output]) {
        fclose($input);
        fclose($output);
        $codes[$name] = proc_close($worker);
    }
}
checkPolicy($codes === ['blue' => 0, 'green' => 0], 'Concurrent owner write failed');
checkPolicy((int) $db->query('SELECT COUNT(*) FROM checkout_local_policy')->fetchColumn() === 4
    && (int) $db->query('SELECT COUNT(*) FROM checkout_local_review')->fetchColumn() === 0,
    'Lost or duplicated local revision');
echo "Parallel first reviews and commits preserved both seller histories.\n";
