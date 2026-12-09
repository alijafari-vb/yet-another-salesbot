<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\Qr;
use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Telegram\Support\QrAndKeys;

const REL006_PAYLOAD = 'synthetic-qr-006';

function loadQrRuntime(bool $withVendor = true): void
{
    $root = dirname(__DIR__, 2);
    require $root . '/src/Core/Bootstrap/Autoloader.php';
    require $root . '/src/Core/Bootstrap/constants.php';
    Autoloader::register();
    if ($withVendor) {
        require $root . '/vendor/autoload.php';
    }
}

function callQrApi(string $style): void
{
    $_GET = ['bg' => '0', 'cur' => 'USDT', 'net' => 'TRC20'];
    $c = $cur = $g = $r = $result = $url = null;
    Qr::handle(0, $c, $cur, $g, false, 0, REL006_PAYLOAD, $r, $result, 128, $style, 0, 0, 0, $url);
}

function checkQr(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

if (PHP_SAPI === 'cli-server') {
    loadQrRuntime(($_GET['fault'] ?? '') !== 'library');
    header('Cache-Control: public, max-age=300');
    header('ETag: "fixture"');
    callQrApi('plain');
    return;
}

$mode = $argv[1] ?? '';
if ($mode === '--png') {
    loadQrRuntime();
    $route = $argv[2];
    if ($route === 'api-plain' || $route === 'api-fancy') {
        callQrApi($route === 'api-fancy' ? 'fancy' : 'plain');
    } else {
        $value = $route === 'telegram-blank' ? '' : [' ' . REL006_PAYLOAD . ' '];
        $result = QrAndKeys::createqrcode($value, $route === 'telegram-margin' ? 100 : 2);
        checkQr($result !== null, 'Telegram QR returned no image');
        echo $result->getString();
    }
    exit;
}
if ($mode === '--telegram-failure') {
    loadQrRuntime($argv[2] !== 'library');
    checkQr(QrAndKeys::createqrcode(REL006_PAYLOAD) === null, 'Telegram should return null on local failure');
    exit;
}

function qrChild(array $command, string $logFile, ?string $input = null): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $logFile, 'a']], $pipes);
    checkQr(is_resource($process), 'Unable to start QR test process');
    if ($input !== null) {
        fwrite($pipes[0], $input);
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $output];
}

$logFile = tempnam(sys_get_temp_dir(), 'rel-006-qr-');
checkQr($logFile !== false, 'Unable to allocate QR fixture log');
try {
    $decoder = getenv('REL006_QR_DECODER');
    if ($decoder !== false && $decoder !== '') {
        checkQr(is_executable($decoder), 'REL006_QR_DECODER must be an executable zbarimg path');
    }
    foreach (['api-plain' => 132, 'api-fancy' => 1024, 'telegram' => 504, 'telegram-margin' => 700, 'telegram-blank' => 504] as $route => $size) {
        [$exit, $png] = qrChild([PHP_BINARY, __FILE__, '--png', $route], $logFile);
        checkQr($exit === 0, "$route QR subprocess failed with exit $exit");
        $dimensions = getimagesizefromstring($png);
        checkQr($dimensions !== false && $dimensions[0] === $size && $dimensions[1] === $size
            && $dimensions['mime'] === 'image/png', "$route QR has unexpected format or dimensions");
        $image = imagecreatefromstring($png);
        checkQr($image !== false && imageistruecolor($image), "$route QR should be truecolor");
        unset($image);
        if ($decoder !== false && $decoder !== '') {
            [$decodeExit, $decoded] = qrChild([$decoder, '--quiet', '--raw', '-'], $logFile, $png);
            checkQr($decodeExit === 0 && rtrim($decoded, "\r\n") === ($route === 'telegram-blank' ? 'about:blank' : REL006_PAYLOAD),
                "$route QR payload could not be decoded");
        }
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    checkQr($socket !== false, 'Unable to allocate QR HTTP fixture socket');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'disable_functions=imagecreatetruecolor', '-S', $address, __FILE__],
        [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']], $pipes);
    checkQr(is_resource($server), 'Unable to start QR HTTP fixture');
    try {
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(20000);
        }
        checkQr($attempt < 50, 'QR HTTP fixture did not start');
        foreach (['library', 'renderer'] as $fault) {
            $curl = curl_init('http://' . $address . '/?fault=' . $fault);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_NOPROXY => '127.0.0.1', CURLOPT_TIMEOUT => 4,
            ]);
            $response = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            curl_close($curl);
            checkQr(is_string($response) && $status === 503, "API $fault failure should return 503");
            [$headers, $body] = explode("\r\n\r\n", $response, 2);
            checkQr(!preg_match('/^Location:|^ETag:/mi', $headers) && preg_match('/^Cache-Control: no-store\r?$/mi', $headers) === 1
                && preg_match('/^Content-Type: text\/plain; charset=utf-8\r?$/mi', $headers) === 1,
                "API $fault failure should not redirect or cache");
            checkQr($body === 'QR generation unavailable' && !str_contains($response, REL006_PAYLOAD),
                "API $fault failure should only return the generic error");
        }
    } finally {
        proc_terminate($server);
        proc_close($server);
    }

    foreach (['library', 'renderer'] as $fault) {
        $php = [PHP_BINARY];
        if ($fault === 'renderer') {
            array_push($php, '-d', 'disable_functions=imagecreatetruecolor');
        }
        [$exit, $output] = qrChild([...$php, __FILE__, '--telegram-failure', $fault], $logFile);
        checkQr($exit === 0 && $output === '', "Telegram $fault failure should return without an image");
    }
    checkQr(!str_contains((string) file_get_contents($logFile), REL006_PAYLOAD), 'QR failures should not log input');
    echo "REL-006 API and Telegram QR runtime passed (five PNGs, four local failures";
    echo ($decoder !== false && $decoder !== '') ? ", five decoded payloads).\n" : ", decode skipped: zbarimg not configured).\n";
} finally {
    unlink($logFile);
}
