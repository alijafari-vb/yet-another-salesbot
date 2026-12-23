<?php

declare(strict_types=1);

function exerciseCheckoutCampaign(PDO $pdo, Closure $request, Closure $pay, Closure $deliver, array $shops,
    string $fixture, string $root, array $channels): void
{
    $script = "$fixture/scripts/checkout-campaign.php";
    $relayLog = "$fixture/campaign-sends.jsonl";
    $relayServerLog = "$fixture/campaign-relay.log";
    $messageFile = "$fixture/campaign-message.txt";
    verifyDraftApi(copy("$root/scripts/checkout-campaign.php", $script), 'Could not copy campaign CLI to the disposable app');
    file_put_contents($messageFile, 'پیام آزمایشی کمپین');
    $relay = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/campaign-telegram.php'],
        [2 => ['file', $relayServerLog, 'a']], $pipes, null,
        array_replace(getenv(), ['YASB_TEST_CAMPAIGN_RELAY_LOG' => $relayLog]));
    verifyDraftApi(is_resource($relay), 'Could not start the synthetic Telegram relay');
    try {
        $origin = '';
        for ($i = 0; $i < 50; $i++) {
            if (preg_match('~http://127\.0\.0\.1:[0-9]+~', file_get_contents($relayServerLog) ?: '', $address)) {
                $origin = $address[0];
                break;
            }
            usleep(100000);
        }
        verifyDraftApi($origin !== '', 'Synthetic Telegram relay did not listen');
        $environment = array_replace(getenv(), ['FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => json_encode($channels, JSON_THROW_ON_ERROR),
            'FAOXIMA_SELLER_BOT_FIXTURE_API' => $origin, 'FAOXIMA_SELLER_MINIAPP_URL' => 'https://fixture.invalid/app/seller.php']);
        $startCommand = static function (array $args) use ($script, $environment): array {
            $process = proc_open([PHP_BINARY, $script, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            verifyDraftApi(is_resource($process), 'Campaign CLI failed to start');
            return [$process, $pipes];
        };
        $finishCommand = static function (array $command, int $exit = 0): array {
            [$process, $pipes] = $command;
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            verifyDraftApi(proc_close($process) === $exit, 'Unexpected campaign result: ' . $err);
            return $exit === 0 ? json_decode($out, true, 16, JSON_THROW_ON_ERROR) : [];
        };
        $command = static fn (array $args, int $exit = 0): array => $finishCommand($startCommand($args), $exit);

        [, $alphaToken] = $shops['alpha'];
        [, $betaToken] = $shops['beta'];
        $alphaProof = signDraftCustomer(710002, $alphaToken);
        $preference = 'alpha&preference=campaign';
        $request($preference, signDraftCustomer(710002, $betaToken), 401, ['subscribed' => true, 'revision' => 0]);
        verifyDraftApi($request($preference, $alphaProof, 200) === ['subscribed' => false, 'revision' => 0],
            'Campaign consent must default to off');
        $request($preference, $alphaProof, 400, ['subscribed' => true, 'revision' => 0, 'chatId' => 710003]);
        foreach (['alpha' => [710008, $alphaToken], 'beta' => [710004, $betaToken]] as $name => [$last, $token]) {
            for ($id = 710001; $id <= $last; $id++) {
                verifyDraftApi($request("$name&preference=campaign", signDraftCustomer($id, $token), 200,
                    ['subscribed' => true, 'revision' => 0]) === ['subscribed' => true, 'revision' => 1],
                    'Explicit opt in must be saved for the active seller bot');
            }
        }

        $reference = 'fixture-campaign';
        $now = time();
        $start = $now - 120;
        $end = $now + 1800;
        foreach (['alpha' => 8, 'beta' => 4] as $name => $count) {
            verifyDraftApi($command(['preview', $name, $reference, '12']) === ['audience' => $count,
                'treatment' => intdiv($count, 2), 'control' => intdiv($count, 2)] && !is_file($relayLog),
                'Campaign preview must only count opted-in recipients');
            $command(['report', $name, $reference], 3);
            $create = ['create', $name, $reference, '12', (string) $start, (string) $end, $messageFile];
            verifyDraftApi($command($create)['status'] === 'created' && $command($create)['status'] === 'replayed',
                'Creating the same campaign must keep its fixed assignment');
        }
        $command(['create', 'alpha', $reference, '6', (string) $start, (string) $end, $messageFile], 3);
        verifyDraftApi($request($preference, $alphaProof, 200, ['subscribed' => false, 'revision' => 1])
            === ['subscribed' => false, 'revision' => 2], 'A treatment recipient must be able to unsubscribe after assignment');
        $request($preference, $alphaProof, 409, ['subscribed' => true, 'revision' => 0]);
        verifyDraftApi($request('beta&preference=campaign', signDraftCustomer(710002, $betaToken), 200)
            === ['subscribed' => true, 'revision' => 1], 'Unsubscribing from Alpha changed Beta consent');
        $request('alpha&preference=campaign', signDraftCustomer(710009, $alphaToken), 200, ['subscribed' => true, 'revision' => 0]);

        // These are normal signed payment callbacks. Pin fixture time before reporting the experiment window.
        foreach ([['alpha', 710007, 'alpha-treatment', 20], ['alpha', 710003, 'alpha-control', 22],
            ['alpha', 710008, 'alpha-before', -20], ['beta', 710003, 'beta-control', 24]] as [$name, $id, $ref, $offset]) {
            createFunnelOrder($pdo, $request, $pay, $deliver, $name, $shops[$name], $id, $ref,
                $start + $offset, $start + $offset + 2, null);
        }

        $firstWorker = $startCommand(['run', 'alpha', $reference]);
        $secondWorker = $startCommand(['run', 'alpha', $reference]);
        $finishCommand($firstWorker);
        $finishCommand($secondWorker);
        $beta = $command(['run', 'beta', $reference]);
        $alpha = $command(['run', 'alpha', $reference]);
        verifyDraftApi($alpha['groups'] === ['control' => ['assigned' => 4, 'paidCustomers' => 1],
            'treatment' => ['assigned' => 4, 'paidCustomers' => 1]]
            && $alpha['delivery'] === ['pending' => 0, 'sending' => 0, 'sent' => 2, 'review' => 1, 'opted_out' => 1, 'capped' => 0, 'closed' => 0],
            'Alpha assignment, outcomes, unsubscribe or ambiguous delivery did not match the experiment');
        verifyDraftApi($beta['groups'] === ['control' => ['assigned' => 2, 'paidCustomers' => 1],
            'treatment' => ['assigned' => 2, 'paidCustomers' => 0]] && $beta['delivery']['sent'] === 2,
            'Beta must keep its own control, purchases and subscriptions');
        $calls = array_map(static fn (string $line): array => json_decode($line, true, 8, JSON_THROW_ON_ERROR),
            file($relayLog, FILE_IGNORE_NEW_LINES));
        sort($calls);
        $expected = [];
        foreach ([101 => ['alpha', [710006, 710007, 710008]], 202 => ['beta', [710001, 710002]]] as $bot => [$name, $ids]) {
            foreach ($ids as $id) {
                $expected[] = [$bot, $id, "https://fixture.invalid/app/seller.php?channel=$name&section=campaigns"];
            }
        }
        verifyDraftApi($calls === $expected, 'Control members, revoked or late subscribers received messages, or a request was duplicated');

        // Choose a fixed second assignment whose treatment member 710008 was attempted above.
        $command(['create', 'alpha', 'fixture-capped', '2', (string) $start, (string) $end, $messageFile]);
        $capped = $command(['run', 'alpha', 'fixture-capped']);
        verifyDraftApi($capped['delivery']['capped'] === 1 && $capped['delivery']['sent'] === 0,
            'A second campaign must respect the per-bot cooldown');
        $command(['create', 'alpha', 'fixture-stopped', '4', (string) ($now + 60), (string) $end, $messageFile]);
        $scheduled = $command(['run', 'alpha', 'fixture-stopped']);
        verifyDraftApi($scheduled['state'] === 'scheduled' && $scheduled['delivery']['pending'] === 2, 'Scheduled sends must wait');
        $command(['stop', 'alpha', 'fixture-stopped']);
        verifyDraftApi($command(['run', 'alpha', 'fixture-stopped'])['state'] === 'stopped', 'Stopping must prevent later dispatch');
        $command(['create', 'alpha', 'fixture-expired', '4', (string) $start, (string) $end, $messageFile]);
        $pdo->prepare('UPDATE checkout_campaign SET ends_at=? WHERE tenant_id=21 AND bot_id=101 AND campaign_ref=?')
            ->execute([$now - 1, 'fixture-expired']);
        verifyDraftApi($command(['run', 'alpha', 'fixture-expired'])['state'] === 'expired' && count(file($relayLog)) === 5,
            'Expired, scheduled, stopped or capped work reached the transport');
        echo "Seller campaign passed: alpha control 4/treatment 4, beta control 2/treatment 2, zero sends to controls, four confirmed and one review without replay.\n";
    } finally {
        proc_terminate($relay);
        proc_close($relay);
        foreach ([$script, $relayLog, $relayServerLog, $messageFile] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}
