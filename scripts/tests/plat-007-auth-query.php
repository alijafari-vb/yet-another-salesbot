<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime {
    function time(): int
    {
        return \PLAT007_NOW;
    }

    function hash_hmac(string $algo, string $data, string $key, bool $binary = false): string
    {
        if ($GLOBALS['plat007RejectHmac']) {
            throw new \LogicException('Malformed fixture reached HMAC.');
        }
        return \hash_hmac($algo, $data, $key, $binary);
    }
}

namespace {
    use Faoxima\Api\Runtime\Auth;

    require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

    const PLAT007_NOW = 1_780_000_000;

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function malformed(callable $validate, string $scenario): void
    {
        try {
            $validate();
        } catch (RuntimeException) {
            return;
        }
        throw new RuntimeException("$scenario was accepted");
    }

    function fixtureJson(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    function signed(array $fields, string $key): array
    {
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $name => $value) {
            $parts[] = $name . '=' . (is_array($value) ? fixtureJson($value) : $value);
        }
        $fields['hash'] = hash_hmac('sha256', implode("\n", $parts), $key);
        return $fields;
    }

    $key = '123456789:' . str_repeat('Ab1_-', 7);
    $derived = hash_hmac('sha256', $key, 'WebAppData', true);
    $user = ['id' => 12345678, 'first_name' => "نمونه + & /\n"];
    $phone = ['phone_number' => '+1 202 555 0100', 'user_id' => '12345678'];
    $init = [
        'auth_date' => PLAT007_NOW,
        'user' => fixtureJson($user),
        'extra_field' => 'متن + &=% and spaces',
        'start_param' => '',
    ];
    $contact = ['auth_date' => PLAT007_NOW, 'contact' => fixtureJson($phone), 'extra_field' => ''];
    $unsignedShape = 'hash=' . str_repeat('a', 64);

    // The following inputs only exercise parsing and cannot reach any cryptographic call.
    $GLOBALS['plat007RejectHmac'] = true;
    foreach ([
        'duplicate field' => '&note=first&note=second',
        'duplicate decoded field' => '&note=first&%6eote=second',
        'duplicate signature field' => '&%68ash=' . str_repeat('b', 64),
        'dot-normalized name' => '&some.note=value',
        'space-normalized name' => '&some+note=value',
        'NUL in name' => '&note%00suffix=value',
        'bracket expression' => '&note%5Bpart%5D=value',
        'empty name' => '&=value',
        'decoded equals in name' => '&note%3Dpart=value',
        'field without equals' => '&note',
        'empty segment' => '&&note=value',
        'trailing separator' => '&',
        'invalid percent escape in name' => '&not%ee%y=value',
        'invalid percent escape in value' => '&note=%ax',
        'invalid UTF-8' => '&note=%FF',
        'line feed' => '&note=part%0Apart',
        'carriage return' => '&note=part%0Dpart',
        'raw trailing newline' => "\n",
    ] as $case => $suffix) {
        $payload = $unsignedShape . $suffix;
        malformed(fn () => Auth::validateInitData($payload, $key), "Init: $case");
        malformed(fn () => Auth::validateContactResponse($payload, $key), "Contact: $case");
    }
    foreach ([
        'scalar then form' => '&contact=value&contact%5Bname%5D=fixture',
        'form then scalar' => '&contact%5Bname%5D=fixture&contact=value',
        'repeated form field' => '&contact%5Bname%5D=first&contact[%6Eame]=second',
        'unnamed form field' => '&contact%5B%5D=fixture',
        'nested form field' => '&contact%5Bname%5D%5Bsub%5D=fixture',
    ] as $case => $suffix) {
        malformed(fn () => Auth::validateContactResponse($unsignedShape . $suffix, $key), "Contact form: $case");
    }
    foreach ([
        ['note' => "part\npart"],
        ["note\r" => 'value'],
        ['some.note' => 'value'],
        ['note' => ["\xFF"]],
        ['note' => new stdClass()],
    ] as $fields) {
        $fields['hash'] = str_repeat('a', 64);
        malformed(fn () => Auth::validateInitData($fields, $key), 'Malformed decoded array');
    }
    $GLOBALS['plat007RejectHmac'] = false;

    foreach ([PHP_QUERY_RFC1738, PHP_QUERY_RFC3986] as $encoding) {
        $wire = http_build_query(array_reverse(signed($init, $derived), true), '', '&', $encoding);
        check(Auth::validateInitData($wire, $key) === $user, 'Canonical signed query preserves values and empty fields');
    }
    $decoded = signed(array_replace($init, ['user' => $user]), $derived);
    check(Auth::validateInitData($decoded, $key) === $user, 'Safe decoded array retains JSON field normalization');
    foreach ([$derived, $key] as $secret) {
        $wire = http_build_query(signed($contact, $secret), '', '&', PHP_QUERY_RFC3986);
        check(Auth::validateContactResponse($wire, $key) === $phone, 'Canonical signed contact JSON');
        $form = http_build_query(signed(array_replace($contact, ['contact' => $phone]), $secret), '', '&', PHP_QUERY_RFC3986);
        check(Auth::validateContactResponse($form, $key) === $phone, 'Canonical signed flat contact form');
    }

    $_POST['initData'] = " $wire";
    check(in_array($_POST['initData'], Auth::collectInitDataCandidates(), true), 'Candidate collection preserves signed query bytes');

    echo "PLAT-007 signed Telegram query regressions passed.\n";
}
