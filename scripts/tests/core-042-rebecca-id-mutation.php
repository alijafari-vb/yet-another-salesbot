<?php

declare(strict_types=1);

use Faoxima\Services\Panels\Drivers\Rebecca;

require_once __DIR__ . '/core-041-rebecca-id-read.php';
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function core042Check(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
}

function core042Json(array $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core042Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_042_rebecca_id_mutation;charset=utf8mb4\z/', $dsn) === 1,
    'Use the empty CORE-042 disposable loopback database.');
$pdo = new PDO($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
core042Check($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty.');
$pdo->exec('CREATE TEMPORARY TABLE marzban_panel (id INT, name_panel VARCHAR(40), type VARCHAR(20), url_panel VARCHAR(250), api_key VARCHAR(40))
    DEFAULT COLLATE=utf8mb4_unicode_ci');

$fixture = new Core041RebeccaFixture();
$redirectTarget = null;
try {
    $redirectTarget = new Core041RebeccaFixture();
    $pdo->prepare("INSERT INTO marzban_panel VALUES (1, 'fixture', 'rebecca', ?, 'fixture-only'), (2, 'other', 'marzban', ?, 'fixture-only')")
        ->execute([$fixture->origin . '/', $fixture->origin]);
    $GLOBALS['setting'] = ['panel_curl_timeout' => 5];

    $path = '/api/users/by-id/42';
    $name = 'old_Name';
    $before = ['id' => 42, 'username' => $name, 'status' => 'limited', 'used_traffic' => 12, 'lifetime_used_traffic' => 48,
        'data_limit' => 12, 'expire' => 2_000_000_000, 'subscription_url' => '/fake/old_Name-key', 'credential_key' => 'fixture-only'];
    $terms = ['data_limit' => 96, 'expire' => 2_050_000_000, 'status' => 'active'];
    $updated = array_replace($before, $terms);
    $renamed = array_replace($before, ['username' => 'new_Name', 'subscription_url' => '/fake/new_Name-key']);
    $reset = array_replace($before, ['status' => 'active', 'used_traffic' => 0]);
    $writeCall = static fn (string $method, ?array $payload): array => [$method, $path . ($method === 'POST' ? '/reset' : ''),
        $payload === null ? '' : core042Json($payload), $payload === null ? '' : 'application/json'];
    $account = static fn (array $row, array $fields = []): array => [
        'id' => '42', 'username' => $row['username'], 'status' => $row['status'],
        'subscription_url' => isset($row['subscription_url']) ? $fixture->origin . $row['subscription_url'] : null,
    ] + array_intersect_key($row, array_flip($fields));
    $update = static fn (): array => Rebecca::rebeccaUpdateUserById('fixture', '42', $name, $terms);
    $rename = static fn (): array => Rebecca::rebeccaRenameUserById('fixture', '42', $name, 'new_Name');
    $resetUsage = static fn (): array => Rebecca::rebeccaResetUsageById('fixture', '42', $name);
    $samples = [];
    $run = static function (
        string $label, callable $invoke, array $pre, ?array $write, ?array $post, ?array $request, array $expected
    ) use ($fixture, $path, &$samples): void {
        $routes = ["GET $path" => $post === null ? $pre : [$pre, $post]];
        $calls = [['GET', $path]];
        if ($request !== null) {
            $routes["{$request[0]} {$request[1]}"] = $write;
            $calls[] = $request;
        }
        if ($post !== null) {
            $calls[] = ['GET', $path];
        }
        $fixture->set($routes);
        $fixture->clearCalls();
        $start = hrtime(true);
        $result = $invoke();
        if ($expected[0] === 'confirmed') {
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
        [$state, $reason, $code] = $expected;
        core042Check($result === ['state' => $state, 'reason' => $reason, 'http_code' => $code, 'account' => $expected[3] ?? null],
            "$label unexpected outcome.");
        core042Check($fixture->calls() === $calls, "$label unexpected HTTP trace.");
    };
    $ok = static fn (array $row): array => [200, core042Json($row)];
    $pre = $ok($before);
    $put = $writeCall('PUT', $terms);
    $patch = $writeCall('PATCH', ['username' => 'new_Name']);
    $post = $writeCall('POST', null);

    $run('renewal terms', $update, $pre, $ok($updated), $ok($updated), $put, ['confirmed', null, 200, $account($updated, array_keys($terms))]);
    $holdTerms = ['data_limit' => null, 'expire' => 0, 'status' => 'on_hold', 'on_hold_expire_duration' => 86_400];
    $held = array_replace($before, $holdTerms, ['expire' => null]);
    $run('hold duration and explicit nulls',
        static fn (): array => Rebecca::rebeccaUpdateUserById('fixture', '42', $name, $holdTerms),
        $pre, $ok(['id' => 42, 'username' => $name, 'status' => 'on_hold',
            'detail' => 'User mutation completed, but the full user detail response could not be generated.']),
        $ok($held), $writeCall('PUT', $holdTerms), ['confirmed', null, 200, $account($held, array_keys($holdTerms))]);
    $run('renewal zero quota and null expiry',
        static fn (): array => Rebecca::rebeccaUpdateUserById('fixture', '42', $name, ['data_limit' => 0, 'expire' => null]),
        $pre, $ok($held), $ok($held), $writeCall('PUT', ['data_limit' => 0, 'expire' => null]),
        ['confirmed', null, 200, $account($held, ['data_limit', 'expire'])]);
    $run('rename changes the observed link', $rename, $pre, $ok($renamed), $ok($renamed), $patch,
        ['confirmed', null, 200, $account($renamed)]);
    $noLink = array_diff_key($renamed, ['subscription_url' => true]);
    $run('rename with link unavailable after write', $rename, $pre, $ok($renamed), $ok($noLink), $patch,
        ['confirmed', null, 200, $account($noLink)]);
    $caseOnly = array_replace($before, ['username' => 'OLD_NAME']);
    $run('case-only rename with unchanged observed link',
        static fn (): array => Rebecca::rebeccaRenameUserById('fixture', '42', $name, 'OLD_NAME'),
        $pre, $ok($caseOnly), $ok($caseOnly), $writeCall('PATCH', ['username' => 'OLD_NAME']),
        ['confirmed', null, 200, $account($caseOnly)]);
    $run('reset verifies visible counter', $resetUsage, $pre, $ok($reset), $ok($reset), $post,
        ['confirmed', null, 200, $account($reset, ['used_traffic'])]);

    foreach ([
        'typed missing user' => [404, '{"detail":"User not found"}'],
        'unsupported read' => [404, '{"detail":"not found"}'],
        'preflight outage' => [503, '{"detail":"User not found"}'],
        'preflight redirect' => [302, '', 0, $redirectTarget->origin . '/trap'],
        'wrong preflight ID' => $ok(array_replace($before, ['id' => 43])),
        'wrong preflight name case' => $ok($caseOnly),
        'deleted account' => $ok(array_replace($before, ['status' => 'deleted'])),
        'invalid preflight success code' => [201, core042Json($before)],
        'invalid preflight shape' => [200, '[]'],
    ] as $label => $response) {
        $run($label, $rename, $response, null, null, null, ['rejected', 'account_unverified', null]);
    }
    foreach ([
        'masked reset preflight' => array_replace($before, ['used_traffic' => 0, 'lifetime_used_traffic' => 0]),
        'missing lifetime before reset' => array_diff_key($before, ['lifetime_used_traffic' => true]),
        'inconsistent lifetime before reset' => array_replace($before, ['lifetime_used_traffic' => 11]),
        'untyped usage' => array_replace($before, ['used_traffic' => '12']),
    ] as $label => $row) {
        $run($label, $resetUsage, $ok($row), null, null, null, ['rejected', 'usage_unverified', null]);
    }

    foreach ([
        'known invalid body' => [400, '{"detail":"invalid request body"}', 'invalid_request'],
        'known missing auth context' => [401, '{"detail":"missing admin context"}', 'permission_denied'],
        'known permission denial' => [403, '{"detail":"You\'re not allowed"}', 'permission_denied'],
        'account vanished before write' => [404, '{"detail":"User not found"}', 'account_absent'],
        'case-insensitive name collision' => [409, '{"detail":"User username already exists"}', 'username_conflict'],
        'generic bad request' => [400, '{"detail":"bad request"}', null],
        'generic forbidden' => [403, '<proxy>', null],
        'unknown write route' => [404, '{"detail":"not found"}', null],
        'generic collision' => [409, '{"detail":"conflict"}', null],
        'ambiguous error envelope' => [404, '{"detail":"User not found","unexpected":true}', null],
        'upstream error' => [503, '{"detail":"User not found"}', null],
        'internal error' => [500, '{"detail":"User username already exists"}', null],
        'invalid JSON after write' => [200, '<fixture>', null],
        'empty success' => [204, '', null],
        'mismatched ack code' => [201, core042Json($renamed), null],
        'mismatched ack name' => [200, core042Json($before), null],
        'mismatched ack ID' => [200, core042Json(array_replace($renamed, ['id' => '042'])), null],
        'invalid ack status' => [200, core042Json(array_replace($renamed, ['status' => 'deleted'])), null],
    ] as $label => [$code, $body, $reason]) {
        $expected = $reason === null ? ['uncertain', 'write_unconfirmed', $code] : ['rejected', $reason, $code];
        $run($label, $rename, $pre, [$code, $body], null, $patch, $expected);
    }
    $run('redirect after write', $rename, $pre, [307, '', 0, $redirectTarget->origin . '/trap'], null, $patch,
        ['uncertain', 'write_unconfirmed', 307]);
    core042Check($redirectTarget->calls() === [], 'No redirected request may reach the second origin.');

    foreach ([
        'postflight route disappears' => [404, '{"detail":"User not found"}'],
        'postflight outage' => [503, '{}'],
        'postflight name unchanged' => $pre,
        'postflight wrong ID' => $ok(array_replace($renamed, ['id' => 43])),
        'postflight wrong name case' => $ok(array_replace($renamed, ['username' => 'NEW_NAME'])),
    ] as $label => $response) {
        $run($label, $rename, $pre, $ok($renamed), $response, $patch, ['uncertain', 'postcondition_unverified', 200]);
    }
    foreach ([
        'unapplied renewal' => $before,
        'untyped quota' => array_replace($updated, ['data_limit' => '96']),
        'missing expiry' => array_diff_key($updated, ['expire' => true]),
    ] as $label => $row) {
        $run($label, $update, $pre, $ok($updated), $ok($row), $put, ['uncertain', 'postcondition_unverified', 200]);
    }
    foreach ([
        'masked reset postflight' => array_replace($reset, ['lifetime_used_traffic' => 0]),
        'missing lifetime after reset' => array_diff_key($reset, ['lifetime_used_traffic' => true]),
        'unapplied reset' => $before,
    ] as $label => $row) {
        $run($label, $resetUsage, $pre, $ok($reset), $ok($row), $post, ['uncertain', 'postcondition_unverified', 200]);
    }

    $fixture->clearCalls();
    $rejected = static function (array $result, string $reason) use ($fixture): void {
        core042Check($result === ['state' => 'rejected', 'reason' => $reason, 'http_code' => null, 'account' => null]
            && $fixture->calls() === [], "Expected local rejection ($reason) with no HTTP.");
    };
    foreach (['0', '-1', '+42', '042', ' 42', '۴۲', '42/reset', '42e0', '9223372036854775808', 42, true, 42.0, null] as $id) {
        $rejected(Rebecca::rebeccaResetUsageById('fixture', $id, $name), 'invalid_id');
    }
    foreach (['ab', 'ab/c', 'ab c', 'éclair', str_repeat('x', 33), null, 123] as $invalidName) {
        $rejected(Rebecca::rebeccaRenameUserById('fixture', '42', $invalidName, 'new_Name'), 'invalid_username');
        $rejected(Rebecca::rebeccaRenameUserById('fixture', '42', $name, $invalidName), 'invalid_username');
    }
    $rejected(Rebecca::rebeccaRenameUserById('fixture', '42', $name, $name), 'invalid_username');
    foreach ([[], ['note' => 'fixture'], ['username' => 'new_Name'], ['expire' => '123'],
        ['data_limit' => -1], ['data_limit' => 10.0], ['status' => null], ['status' => 'deleted'], ['on_hold_expire_duration' => 2],
        ['status' => 'on_hold', 'expire' => 0], ['status' => 'on_hold', 'on_hold_expire_duration' => 1],
        ['status' => 'on_hold', 'expire' => 1, 'on_hold_expire_duration' => 1],
        ['status' => 'on_hold', 'expire' => null, 'on_hold_expire_duration' => 0]] as $changes) {
        $rejected(Rebecca::rebeccaUpdateUserById('fixture', '42', $name, $changes), 'invalid_update');
    }
    foreach (['other', 'Fixture', 'unknown'] as $binding) {
        $rejected(Rebecca::rebeccaResetUsageById($binding, '42', $name), 'panel_unavailable');
    }
    $pdo->prepare("INSERT INTO marzban_panel VALUES (3, 'fixture', 'rebecca', ?, 'fixture-only')")->execute([$redirectTarget->origin]);
    $rejected($rename(), 'panel_unavailable');
    $pdo->exec('DELETE FROM marzban_panel WHERE id=3');

    $setBinding = $pdo->prepare('UPDATE marzban_panel SET url_panel = ?, api_key = ? WHERE id=1');
    foreach (['http://external.invalid', $fixture->origin . '?x=y', $fixture->origin . '#frag', $fixture->origin . '/a\\b',
        str_replace('://', '://user:pass@', $fixture->origin)] as $url) {
        $setBinding->execute([$url, 'fixture-only']);
        $rejected($rename(), 'panel_unavailable');
    }
    $setBinding->execute([$fixture->origin . '/', 'fixture only']);
    $rejected($rename(), 'panel_unavailable');
    $tls = getenv('BOT_CURL_VERIFY_TLS');
    putenv('BOT_CURL_VERIFY_TLS=0');
    try {
        $setBinding->execute([str_replace('http:', 'https:', $fixture->origin), 'fixture-only']);
        $rejected($rename(), 'panel_unavailable');
    } finally {
        putenv($tls === false ? 'BOT_CURL_VERIFY_TLS' : "BOT_CURL_VERIFY_TLS=$tls");
    }
    $setBinding->execute([$fixture->origin . '/', 'fixture-only']);

    $differentPanel = ['id' => 999, 'name_panel' => 'fixture', 'url_panel' => $fixture->origin,
        'code_panel' => null, 'api_key' => 'fixture-only'];
    $rejected(Rebecca::rebeccaRenameUserById('fixture', '42', $name, 'new_Name', $differentPanel), 'panel_unavailable');
    core042Check(Rebecca::rebeccaObserveBoundUser('fixture', '42', $name, $differentPanel) === null
        && $fixture->calls() === [], 'A changed local panel must stop both bound reads and writes.');

    foreach (['9007199254740993', '9223372036854775807'] as $id) {
        $largePath = "/api/users/by-id/$id";
        $largeBefore = array_replace($before, ['id' => (int) $id]);
        $largeAfter = array_replace($renamed, ['id' => (int) $id]);
        $fixture->set(["GET $largePath" => [$ok($largeBefore), $ok($largeAfter)], "PATCH $largePath" => $ok($largeAfter)]);
        $fixture->clearCalls();
        $result = Rebecca::rebeccaRenameUserById('fixture', $id, $name, 'new_Name');
        core042Check($result['state'] === 'confirmed' && $result['account'] === array_replace($account($largeAfter), ['id' => $id])
            && $fixture->calls() === [['GET', $largePath], ['PATCH', $largePath, $patch[2], $patch[3]], ['GET', $largePath]],
            'Large signed 64-bit ID must remain exact on the wire and in the result.');
    }

    core042Check($pdo->query('SELECT url_panel FROM marzban_panel WHERE id=1')->fetchColumn() === $fixture->origin . '/',
        'By-ID mutations leave the local panel URL unchanged.');
    $fixture->set(["/api/user/$name" => $pre, "PUT /api/v2/users/$name" => $ok($updated), "POST /api/user/$name/reset" => [204, '']]);
    $fixture->clearCalls();
    $legacyRead = Rebecca::rebeccaGetUser('fixture', $name);
    $legacyUpdate = Rebecca::rebeccaUpdateUser('fixture', $name, ['expire' => 4_102_444_800]);
    $legacyReset = Rebecca::rebeccaResetUsage('fixture', $name);
    core042Check($legacyRead['status'] && $legacyRead['usage_bytes'] === 12 && $legacyUpdate['status']
        && $legacyReset['status'] && $legacyReset['raw']['status'] === 204, 'Legacy username call outcomes.');
    core042Check($fixture->calls() === [['GET', "/api/user/$name"], ['PUT', "/api/v2/users/$name", '{"expire":4102444800}', 'application/json'],
        ['POST', "/api/user/$name/reset", '', '']], 'Legacy username wire parity.');

    $run('timed out write', $rename, $pre, [200, core042Json($renamed), 5_200_000], null, $patch,
        ['uncertain', 'write_unconfirmed', null]);
    sort($samples);
    printf("CORE-042 checks passed. Verified mutations: %d; median loopback duration %.2f ms.\n",
        count($samples), $samples[intdiv(count($samples), 2)]);
} finally {
    $redirectTarget?->stop();
    $fixture->stop();
}
