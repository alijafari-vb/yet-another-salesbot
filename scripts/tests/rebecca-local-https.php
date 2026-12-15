<?php

declare(strict_types=1);

use Faoxima\Services\Panels\Drivers\Rebecca;

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

if (($argv[1] ?? null) === '--fixture-server') {
    $context = stream_context_create(['ssl' => ['local_cert' => $argv[2], 'local_pk' => $argv[3]]]);
    $server = stream_socket_server('tcp://127.0.0.1:0', context: $context);
    if ($server === false) {
        exit(1);
    }
    echo stream_socket_get_name($server, false), PHP_EOL;
    fflush(STDOUT);
    while ($socket = @stream_socket_accept($server, 10)) {
        stream_set_timeout($socket, 3);
        if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
            $request = fgets($socket) ?: '';
            $headers = '';
            while (($line = fgets($socket)) !== false && trim($line) !== '') {
                $headers .= strtolower(trim($line)) . "\n";
            }
            $authorized = str_contains($headers, "authorization: bearer fixture-only\n");
            if ($authorized && $request === "GET /api/redirect HTTP/1.1\r\n") {
                fwrite($socket, "HTTP/1.1 302 Found\r\nLocation: /api/users/by-id/42\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            } else {
                $status = $authorized && $request === "GET /api/users/by-id/42 HTTP/1.1\r\n" ? '200 OK' : '403 Forbidden';
                $body = '{"id":42,"username":"fixture"}';
                fwrite($socket, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: "
                    . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
            }
        }
        fclose($socket);
    }
    exit;
}

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkLocalRebeccaHttps(bool $condition, string $failed): void
{
    if (!$condition) {
        throw new RuntimeException($failed);
    }
}

$dir = sys_get_temp_dir() . '/yasb-rebecca-tls-' . bin2hex(random_bytes(6));
checkLocalRebeccaHttps(mkdir($dir, 0700), 'Could not create fixture directory.');
$server = null;
$pipes = [];
try {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    checkLocalRebeccaHttps($key !== false, 'Could not allocate fixture key.');
    $csr = openssl_csr_new(['commonName' => 'rebecca-fixture.invalid'], $key, ['digest_alg' => 'sha256']);
    checkLocalRebeccaHttps($csr !== false, 'Could not create fixture request.');
    $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
    checkLocalRebeccaHttps($cert !== false && openssl_x509_export_to_file($cert, "$dir/cert.pem")
        && openssl_pkey_export_to_file($key, "$dir/key.pem"), 'Could not create fixture certificate.');
    chmod("$dir/key.pem", 0600);
    $server = proc_open([PHP_BINARY, __FILE__, '--fixture-server', "$dir/cert.pem", "$dir/key.pem"],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'a']], $pipes);
    checkLocalRebeccaHttps(is_resource($server), 'Could not start TLS fixture.');
    stream_set_timeout($pipes[1], 5);
    $address = trim(fgets($pipes[1]) ?: '');
    checkLocalRebeccaHttps(preg_match('~\A127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $address) === 1,
        'TLS fixture did not bind.');
    $url = 'https://' . str_replace('127.0.0.1', 'rebecca-fixture.invalid', $address);
    checkLocalRebeccaHttps(!Rebecca::claimTransportAvailable($url), 'HTTPS was accepted without explicit approval.');
    $numeric = str_replace('rebecca-fixture.invalid', '0x7f000002', $url);
    putenv("FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN=$numeric");
    checkLocalRebeccaHttps(!Rebecca::claimTransportAvailable($numeric), 'Ambiguous numeric host was accepted.');
    putenv("FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN=$url");
    checkLocalRebeccaHttps(Rebecca::claimTransportAvailable($url) && !Rebecca::claimTransportAvailable($url . '/other')
        && !Rebecca::claimTransportAvailable(str_replace('https:', 'http:', $url)), 'HTTPS approval was not exact.');
    $get = static fn (string $path): array => Rebecca::rebeccaApiRequest(
        ['panel' => ['url_panel' => $url], 'api_key' => 'fixture-only'], 'GET', $path, redactUrl: true, timeout: 2);
    putenv('HTTPS_PROXY=http://127.0.0.1:1');
    putenv('BOT_CURL_VERIFY_TLS=0');
    $untrusted = $get('/api/users/by-id/42');
    checkLocalRebeccaHttps($untrusted['status'] === 0 && !empty($untrusted['errno']),
        'The approved route accepted an untrusted certificate.');
    putenv("BOT_CURL_CAINFO=$dir/cert.pem");
    $reply = $get('/api/users/by-id/42');
    checkLocalRebeccaHttps($reply['status'] === 200 && json_decode($reply['body'], true)['id'] === 42,
        'A verified HTTPS identity could not reach the local fixture.');
    checkLocalRebeccaHttps($get('/api/redirect')['status'] === 302, 'The authenticated request followed a redirect.');
    $wrongName = str_replace('rebecca-fixture.invalid', 'wrong-name.invalid', $url);
    putenv("FAOXIMA_REBECCA_LOCAL_HTTPS_ORIGIN=$wrongName");
    $mismatch = Rebecca::rebeccaApiRequest(['panel' => ['url_panel' => $wrongName], 'api_key' => 'fixture-only'],
        'GET', '/api/users/by-id/42', redactUrl: true, timeout: 2);
    checkLocalRebeccaHttps($mismatch['status'] === 0 && !empty($mismatch['errno']),
        'A certificate for another HTTPS identity was accepted.');
    echo "Rebecca opt-in local HTTPS transport passed.\n";
} finally {
    if (isset($pipes[1])) fclose($pipes[1]);
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (glob("$dir/*") as $file) unlink($file);
    rmdir($dir);
}
