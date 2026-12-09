<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime {
    function time(): int
    {
        return \PLAT005_FIXTURE_NOW;
    }

    function hash_hmac(string $algorithm, string $data, string $key, bool $binary = false): string
    {
        if ($GLOBALS['plat005RejectHmac']) {
            throw new \LogicException('Invalid credential or signature shape reached HMAC.');
        }
        return \hash_hmac($algorithm, $data, $key, $binary);
    }
}

namespace {
    use Faoxima\Api\Runtime\Auth;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    const PLAT005_FIXTURE_NOW = 1_780_000_000;
    const FIXTURE_PHONE = '+1 202 555 0100';

    function check(bool $condition, string $description): void
    {
        if (!$condition) {
            throw new RuntimeException($description);
        }
    }

    function rejects(callable $validate, string $case, string $expected = RuntimeException::class): void
    {
        try {
            $validate();
        } catch (InvalidArgumentException|RuntimeException $error) {
            check($error::class === $expected, "$case raised the wrong exception type");
            return;
        }
        throw new RuntimeException("$case was accepted");
    }

    function fixtureJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    function signedFixture(array $fields, string $fixtureKey): array
    {
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $name => $value) {
            // Fixtures can also supply the decoded array form supported by initData.
            $parts[] = $name . '=' . match (true) {
                is_array($value) => fixtureJson($value),
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $parts), $fixtureKey);
        return $fields;
    }

    function query(array $data): string
    {
        return http_build_query($data, '', '&', PHP_QUERY_RFC3986);
    }

    $now = PLAT005_FIXTURE_NOW;
    $key = '123456789:' . str_repeat('Ab1_-', 7);
    $webAppKey = hash_hmac('sha256', $key, 'WebAppData', true);
    $id = 81001234;
    $user = ['id' => $id, 'first_name' => 'آزمایشی &notin; + /'];
    $init = [
        'user' => fixtureJson($user),
        'query_id' => 'fixture+=/&',
        'auth_date' => $now,
        'start_param' => '',
    ];
    $contact = ['user_id' => (string) $id, 'phone_number' => FIXTURE_PHONE];
    $contactData = ['auth_date' => $now, 'contact' => fixtureJson($contact), 'empty_field' => ''];
    $initQuery = query(array_reverse(signedFixture($init, $webAppKey), true));
    $contactQuery = query(signedFixture($contactData, $webAppKey));

    // Test the invalid-key guard with an ordinary fixture and prevent any HMAC with a bad credential.
    $GLOBALS['plat005RejectHmac'] = true;
    foreach (['', ' ', 'placeholder', '12345:' . str_repeat('Ab1_-', 7), $key . "\n", substr($key, 0, -1)] as $invalidKey) {
        rejects(fn () => Auth::validateInitData($initQuery, $invalidKey), 'Init data with an invalid bot credential');
        rejects(fn () => Auth::validateContactResponse($contactQuery, $invalidKey), 'Contact with an invalid bot credential');
    }
    $GLOBALS['plat005RejectHmac'] = false;

    check(Auth::validateInitData($initQuery, $key) === $user, 'Encoded Unicode init data, empty field and sort order');
    $decodedInput = signedFixture(array_replace($init, ['user' => ['id' => (string) $id]]), $webAppKey);
    check(Auth::validateInitData($decodedInput, $key) === ['id' => (string) $id], 'Preserve the supported array and decimal-string identity');
    check(Auth::validateContactResponse($contactQuery, $key) === $contact, 'WebAppData-derived contact signature');
    check(Auth::validateContactResponse(query(signedFixture($contactData, $key)), $key) === $contact, 'Direct bot-token contact signature');
    $phoneOnly = ['phone_number' => FIXTURE_PHONE];
    $formContact = ['auth_date' => $now, 'contact' => $phoneOnly];
    check(Auth::validateContactResponse(query(signedFixture($formContact, $webAppKey)), $key) === $phoneOnly, 'Phone-only form contact retains its return shape');

    rejects(fn () => Auth::validateInitData('', $key), 'Empty init query', InvalidArgumentException::class);
    rejects(fn () => Auth::validateInitData(query($init), $key), 'Missing init hash', InvalidArgumentException::class);
    rejects(fn () => Auth::validateContactResponse(query($contactData), $key), 'Missing contact hash', InvalidArgumentException::class);

    $GLOBALS['plat005RejectHmac'] = true;
    foreach (['', 'a', 123, ['shape'], str_repeat('A', 64), str_repeat('g', 64), str_repeat('a', 64) . "\n"] as $badHash) {
        rejects(fn () => Auth::validateInitData($init + ['hash' => $badHash], $key), 'Malformed init hash');
        rejects(fn () => Auth::validateContactResponse(query($contactData + ['hash' => $badHash]), $key), 'Malformed contact hash');
    }
    $GLOBALS['plat005RejectHmac'] = false;
    $wrongKey = '123456789:' . str_repeat('Cd2_-', 7);
    rejects(fn () => Auth::validateInitData($initQuery, $wrongKey), 'Wrong init signing key');
    rejects(fn () => Auth::validateContactResponse($contactQuery, $wrongKey), 'Wrong contact signing key');
    $changedInit = str_replace('fixture%2B%3D%2F%26', 'changed', $initQuery);
    check($changedInit !== $initQuery, 'Fixture changes a signed field');
    rejects(fn () => Auth::validateInitData($changedInit, $key), 'Modified signed value');

    $overflow = substr_replace((string) PHP_INT_MAX, '8', -1);
    foreach ([null, false, true, 1.0, [$id], ['id' => $id], 0, -1, '01', '+1', '1e3', ' 1', '۱۲', $overflow] as $badId) {
        $data = array_replace($init, ['user' => fixtureJson(['id' => $badId])]);
        rejects(fn () => Auth::validateInitData(query(signedFixture($data, $webAppKey)), $key), 'Malformed JSON user ID');
        $data = array_replace($contactData, ['contact' => fixtureJson(['user_id' => $badId] + $phoneOnly)]);
        rejects(fn () => Auth::validateContactResponse(query(signedFixture($data, $key)), $key), 'Malformed contact ID even with phone present');
    }
    foreach (['{"id":' . $overflow . '}', '{}', '{"first_name":"fixture"}'] as $badUser) {
        $data = array_replace($init, ['user' => $badUser]);
        rejects(fn () => Auth::validateInitData(query(signedFixture($data, $webAppKey)), $key), 'Missing or out-of-range JSON integer ID');
    }
    foreach ([PHP_INT_MAX, (string) PHP_INT_MAX] as $maxId) {
        $data = array_replace($init, ['user' => fixtureJson(['id' => $maxId])]);
        check(Auth::validateInitData(query(signedFixture($data, $webAppKey)), $key)['id'] === $maxId, 'Maximum PHP ID is accepted exactly');
    }

    $malformedWireDates = [[$now], '', '0', '01', '-1', '+1', "1\n", $overflow, str_repeat('9', 90)];
    foreach ([false, true, 1.0, ...$malformedWireDates] as $badDate) {
        $data = array_replace($init, ['auth_date' => $badDate]);
        rejects(fn () => Auth::validateInitData(signedFixture($data, $webAppKey), $key), 'Malformed init date');
    }
    foreach ($malformedWireDates as $badDate) {
        $data = array_replace($contactData, ['auth_date' => $badDate]);
        rejects(fn () => Auth::validateContactResponse(query(signedFixture($data, $key)), $key), 'Malformed contact date');
    }
    foreach ([-3601 => false, -3600 => true, 30 => true, 31 => false] as $offset => $accepted) {
        $payload = query(signedFixture(array_replace($init, ['auth_date' => $now + $offset]), $webAppKey));
        if ($accepted) {
            check(Auth::validateInitData($payload, $key) === $user, 'Init date boundary accepted');
        } else {
            rejects(fn () => Auth::validateInitData($payload, $key), 'Init date outside bounds');
        }
    }
    foreach ([-86401 => false, -86400 => true, 30 => true, 31 => false] as $offset => $accepted) {
        $payload = query(signedFixture(array_replace($contactData, ['auth_date' => $now + $offset]), $key));
        if ($accepted) {
            check(Auth::validateContactResponse($payload, $key) === $contact, 'Contact date boundary accepted');
        } else {
            rejects(fn () => Auth::validateContactResponse($payload, $key), 'Contact date outside bounds');
        }
    }

    echo "PLAT-005 Telegram auth validation regressions passed.\n";
}
