<?php

declare(strict_types=1);

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Telegram\Runtime\ManagedBotProvisioning;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[1], ['prepare-staging', 'connect-staging'], true)) {
    if (PHP_SAPI === 'cli') fwrite(STDERR, "Usage: php scripts/checkout-managed-bot.php prepare-staging|connect-staging <private-output.json>\n");
    else http_response_code(404);
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';

$temporary = null;
$exitCode = 0;
try {
    $directory = realpath(dirname($argv[2]));
    $application = dirname(__DIR__);
    if ($directory === false || !is_dir($directory) || !is_writable($directory) || ((int) fileperms($directory) & 0077) !== 0
        || $directory === $application || str_starts_with($directory, $application . '/')
        || (function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid())
        || !preg_match('/\A[A-Za-z0-9_-]+\.json\z/', basename($argv[2]))) {
        throw new DomainException('Use a private directory outside the application and a new JSON filename.');
    }
    $output = $directory . '/' . basename($argv[2]);
    if (file_exists($output) || is_link($output)) {
        throw new DomainException('The staging artifact already exists.');
    }
    require dirname(__DIR__) . '/config.php';
    if (!$pdo instanceof PDO) throw new RuntimeException('database_unavailable');
    $telegram = static function (string $token, string $method, array $fields): mixed {
        $client = new CurlRequest("https://api.telegram.org/bot$token/$method");
        $client->redactUrl();
        $client->requireTlsVerification();
        $client->setTimeout(8);
        $client->setHeaders(['Content-Type: application/json']);
        $response = $client->post(json_encode((object) $fields, JSON_THROW_ON_ERROR));
        $body = json_decode((string) $response['body'], true);
        if ($response['status'] !== 200 || ($body['ok'] ?? null) !== true) {
            throw new DomainException('Telegram could not verify the managed staging bot.');
        }
        return $body['result'] ?? null;
    };
    $channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo) ?: '{}';
    $origin = getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true) ?: '';
    $miniApp = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
    $publish = static function (array $prepared) use ($directory, $output, &$temporary): void {
        $json = json_encode($prepared, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        $mask = umask(0077);
        try {
            $name = $directory . '/.managed-' . bin2hex(random_bytes(8));
            $stream = @fopen($name, 'x');
        } finally {
            umask($mask);
        }
        if ($stream === false) throw new RuntimeException('artifact_create_failed');
        $temporary = $name;
        $streamOwner = fstat($stream)['uid'] ?? null;
        $directoryOwner = fileowner($directory);
        $written = is_int($streamOwner) && $streamOwner === $directoryOwner ? fwrite($stream, $json) : false;
        $closed = fclose($stream);
        if ($written !== strlen($json) || !$closed || !@link($temporary, $output)) {
            throw new RuntimeException('artifact_publish_failed');
        }
    };
    if ($argv[1] === 'prepare-staging') {
        $publish(ManagedBotProvisioning::prepare($pdo, $channels, $origin, $miniApp, $telegram));
    } else {
        ManagedBotProvisioning::connect($pdo, $channels, $origin, $miniApp,
            getenv('FAOXIMA_STAGING_WORKER_ORIGIN', true) ?: '', $telegram, $publish);
    }
    fwrite(STDOUT, $argv[1] === 'connect-staging'
        ? "Connected the managed bot and prepared the private staging configuration.\n"
        : "Prepared the private staging configuration.\n");
} catch (DomainException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    $exitCode = 3;
} catch (Throwable) {
    fwrite(STDERR, "Could not prepare the staging configuration.\n");
    $exitCode = 1;
} finally {
    if ($temporary !== null) unlink($temporary);
}
exit($exitCode);
