<?php

declare(strict_types=1);

namespace Faoxima\Payments\Crypto {
    final class ManualCrypto
    {
        public static function crypto_create_invoice(...$args): array
        {
            $GLOBALS['rel007']['invoices'][] = $args;
            return [
                'ok' => true, 'order_id' => 'order-007', 'amount_coin' => '1.234',
                'network' => 'synthetic TRON', 'wallet' => REL007_WALLET,
                'expires_at' => time() + 600, 'final_amount_irt' => 13500,
            ];
        }
    }
}

namespace Faoxima\Payments\Settlement {
    final class PendingInvoices
    {
        public static function updatePaymentMessageId($response, $orderId): void
        {
            $GLOBALS['rel007']['updates'][] = [$response, $orderId];
        }
    }
}

namespace Faoxima\Telegram\Support {
    final class InfoCardRenderer
    {
        public static function isQrDisabled(): bool
        {
            return $GLOBALS['rel007']['scenario'] === 'disabled';
        }
    }

    final class MessageTemplates
    {
        public static function get(string $key, array $fields = [], array $blocks = []): string
        {
            if ($fields !== []) {
                $GLOBALS['rel007']['invoice_fields'] = $fields;
            }
            return $key;
        }

        public static function plain(string $key): string
        {
            return $key;
        }
    }
}

namespace Faoxima\Telegram\Handlers\Gateways {
    function file_put_contents(string $path, string $contents): int|false
    {
        $image = imagecreatefromstring($contents);
        $GLOBALS['rel007']['raw_qr'][] = $image !== false && imageistruecolor($image);
        return \file_put_contents($path, $contents);
    }
}

namespace {
    use Faoxima\Core\Bootstrap\Autoloader;
    use Faoxima\Telegram\Handlers\Gateways\DigitalTronPayment;

    const REL007_WALLET = 'synthetic-wallet-007';

    function checkDigitalTron(bool $condition, string $test): void
    {
        if (!$condition) {
            throw new RuntimeException($test);
        }
    }

    function telegram(...$args): never
    {
        throw new LogicException('Unexpected network boundary');
    }

    function rxSendMediaWithCaption($action, $payload, $unused, &$delivery): array
    {
        $GLOBALS['rel007']['photo'][] = [$action, $payload['chat_id'], $payload['caption'], $payload['reply_markup']];
        if ($GLOBALS['rel007']['scenario'] === 'throw-before-send') {
            throw new RuntimeException('Synthetic delivery failure before send');
        }
        $bytes = file_get_contents($payload['photo']->getFilename());
        file_put_contents(REFACTORED_LEGACY_ROOT . '/delivered.png', $bytes);
        return ['ok' => true, 'result' => ['message_id' => 701]];
    }

    function sendmessage($chatId, $message, $keyboard, $mode): array
    {
        $GLOBALS['rel007']['text'][] = [$chatId, $message, $keyboard, $mode];
        return ['ok' => true, 'result' => ['message_id' => 702]];
    }

    if (($argv[1] ?? '') === '--worker') {
        $scenario = $argv[2];
        define('REFACTORED_LEGACY_ROOT', $argv[3]);
        require __DIR__ . '/../../vendor/autoload.php';
        require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
        Autoloader::register();
        checkDigitalTron(chdir(REFACTORED_LEGACY_ROOT), 'Unable to isolate relative background paths');
        $GLOBALS['rel007'] = ['scenario' => $scenario, 'invoices' => [], 'updates' => [], 'raw_qr' => [], 'photo' => [], 'text' => []];
        $fixture = &$GLOBALS['rel007'];
        $currency = $reason = $result = null;
        $handled = DigitalTronPayment::handle(
            $currency, [], ['fixture', 'TRX'], '', 77, '', '', $reason, $result,
            ['Processing_value' => '12300', 'Processing_value_tow' => 'one', 'Processing_value_one' => 'two'],
        );
        checkDigitalTron($handled === true && $fixture['invoices'] === [[77, 12300, 'TRX', 'one|two']],
            'Exactly one synthetic invoice with the original terms');
        $fields = $fixture['invoice_fields'];
        checkDigitalTron($fields['order_id'] === 'order-007' && $fields['wallet'] === REL007_WALLET
            && $fields['amount'] === '1.23' && $fields['amount_irt'] === '13,500' && $fields['currency'] === 'TRX',
            'Original order, wallet and displayed amount');
        checkDigitalTron($fixture['raw_qr'] === ($scenario === 'disabled' ? [] : [true]), 'Direct writer must produce truecolor only when enabled');

        $expectedPhoto = in_array($scenario, ['photo', 'throw-before-send'], true) ? 1 : 0;
        $expectedText = $scenario === 'photo' ? 0 : 1;
        checkDigitalTron(count($fixture['photo']) === $expectedPhoto && count($fixture['text']) === $expectedText, 'Expected one delivered message');
        $message = $expectedText ? $fixture['text'][0] : $fixture['photo'][0];
        $keyboard = json_decode($message[$expectedText ? 2 : 3], true, flags: JSON_THROW_ON_ERROR)['inline_keyboard'];
        checkDigitalTron($keyboard[0][0]['copy_text']['text'] === REL007_WALLET && $keyboard[0][1]['copy_text']['text'] === '1.23'
            && $keyboard[1][0]['callback_data'] === 'digitaltron_submit_order-007'
            && $keyboard[2][0]['callback_data'] === 'crypto_cancel_order-007', 'Original keyboard and callbacks');
        $expectedId = $expectedText ? 702 : 701;
        checkDigitalTron($fixture['updates'] === [[['ok' => true, 'result' => ['message_id' => $expectedId]], 'order-007']],
            'Exactly one update from the successful delivery');
        checkDigitalTron(glob(REFACTORED_LEGACY_ROOT . '/cryptoqr_*.png') === [], 'Temporary QR is removed after success or fallback');
        exit;
    }

    function digitalTronChild(array $command, string $logFile): array
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $logFile, 'a']], $pipes);
        checkDigitalTron(is_resource($process), 'Unable to start synthetic handler subprocess');
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), $output];
    }

    $dir = sys_get_temp_dir() . '/rel-007-' . bin2hex(random_bytes(6));
    checkDigitalTron(mkdir($dir, 0700), 'Unable to create synthetic fixture directory');
    $logFile = $dir . '/fixture.log';
    try {
        $decoder = getenv('REL007_QR_DECODER');
        foreach (['photo', 'disabled', 'no-background', 'throw-before-send'] as $scenario) {
            @unlink($dir . '/images.jpeg');
            @unlink($dir . '/delivered.png');
            if ($scenario !== 'no-background') {
                $background = imagecreatetruecolor(800, 720);
                checkDigitalTron($background !== false, 'Unable to create synthetic background');
                imagefill($background, 0, 0, 0xe7fff7);
                checkDigitalTron(imagejpeg($background, $dir . '/images.jpeg'), 'Unable to save synthetic background');
                unset($background);
            }
            [$exit, $output] = digitalTronChild([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, '--worker', $scenario, $dir], $logFile);
            if ($exit !== 0) {
                fwrite(STDERR, (string) file_get_contents($logFile));
            }
            checkDigitalTron($exit === 0 && $output === '', "DigitalTron $scenario failed in subprocess (exit $exit)");
            if ($scenario !== 'photo') {
                checkDigitalTron(!file_exists($dir . '/delivered.png'), 'Fallback must deliver text only');
                continue;
            }

            $png = getimagesize($dir . '/delivered.png');
            checkDigitalTron($png !== false && $png[0] === 800 && $png[1] === 720 && $png['mime'] === 'image/png',
                'Delivered image is the composed PNG');
            if ($decoder !== false && $decoder !== '') {
                checkDigitalTron(is_executable($decoder), 'REL007_QR_DECODER must be an executable zbarimg path');
                [$decodeExit, $decoded] = digitalTronChild([$decoder, '--quiet', '--raw', $dir . '/delivered.png'], $logFile);
                checkDigitalTron($decodeExit === 0 && rtrim($decoded, "\r\n") === REL007_WALLET, 'Decoded wallet payload changed');
            }
        }
        checkDigitalTron(!str_contains((string) file_get_contents($logFile), REL007_WALLET), 'Synthetic payload appeared in logs');
        echo $decoder !== false && $decoder !== ''
            ? "REL-007 DigitalTron QR, decoded wallet, cleanup and three fallbacks passed.\n"
            : "REL-007 DigitalTron QR, cleanup and three fallbacks passed (QR decoder not configured).\n";
    } finally {
        foreach (glob($dir . '/*') as $path) {
            unlink($path);
        }
        rmdir($dir);
    }
}
