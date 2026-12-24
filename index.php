<?php

if (!defined('REFACTORED_LEGACY_ROOT')) {
    define('REFACTORED_LEGACY_ROOT', __DIR__);
}
require_once REFACTORED_LEGACY_ROOT . '/src/Core/Logging/functions.php';
@chdir(REFACTORED_LEGACY_ROOT);

$telegramRoot = REFACTORED_LEGACY_ROOT . '/src/Telegram';

try {
    require_once REFACTORED_LEGACY_ROOT . '/src/bootstrap.php';

    // legacy runtime bootstrap (file scope): configuration, Telegram client, application functions and keyboards
    $version = file_get_contents('version');
    date_default_timezone_set('Asia/Tehran');
    $new_marzban = isset($new_marzban) ? $new_marzban : false;
    ini_set('default_charset', 'UTF-8');
    ini_set('error_log', 'error_log');
    ini_set('memory_limit', '-1');
    if (!defined('FAOXIMA_LAZY_MYSQLI')) {
        define('FAOXIMA_LAZY_MYSQLI', true);
    }
    require_once 'config.php';
    require_once REFACTORED_LEGACY_ROOT . '/lib/WebhookAuth.php';
    FaoximaWebhookAuth::enforce((string) ($APIKEY ?? ''));
    if (!defined('RX_DEFER_UPDATE_DEDUPE')) {
        define('RX_DEFER_UPDATE_DEDUPE', true);
    }
    require_once 'botapi.php';
    require_once 'jdf.php';
    require_once 'function.php';
    if (isset($update_id) && is_numeric($update_id) && $update_id > 0) {
        $delivery = \Faoxima\Telegram\Runtime\WebhookDelivery::class;
        try {
            if (!$pdo instanceof PDO) {
                throw new RuntimeException('telegram_database_unavailable');
            }
            $lock = $delivery::begin($pdo, (string) $update_id);
        } catch (Throwable $error) {
            error_log('[webhook] update acceptance deferred: ' . $error::class);
            http_response_code(503);
            exit;
        }
        if ($lock === null) {
            http_response_code(200);
            exit;
        }
        $webhookFailed = false;
        register_shutdown_function(static function () use ($pdo, $lock, $delivery, $update_id, &$webhookFailed): void {
            $fatal = error_get_last();
            try {
                if (!$webhookFailed && http_response_code() < 500
                    && !in_array($fatal['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                    $delivery::complete($pdo, (string) $update_id);
                }
            } catch (Throwable $error) {
                if (!headers_sent()) {
                    http_response_code(503);
                }
                error_log('[webhook] update completion was not recorded: ' . $error::class);
            } finally {
                try {
                    $delivery::release($pdo, $lock);
                } catch (Throwable $error) {
                    error_log('[webhook] update lock was not cleared: ' . $error::class);
                }
            }
        });
    }
    if (isset($lock) && is_array($update)) {
        $legacyChannels = (string) getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS');
        if ($legacyChannels !== '') {
            $legacyName = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
            $legacyParsed = \Faoxima\Orders\Checkout\CheckoutChannels::parse($legacyChannels);
            $legacyOwner = is_array($admin_ids ?? null) ? (int) ($admin_ids[0] ?? 0) : 0;
            if (\Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks::handleLegacyUpdate(
                $pdo, $legacyParsed, $legacyName, $update, null, $legacyOwner > 0 ? $legacyOwner : null)) {
                return;
            }
        }
    }
    if (isset($lock) && is_array($update) && \Faoxima\Telegram\Runtime\ManagedBotRequest::handle($pdo, $update)) {
        return;
    }
    require_once 'keyboard.php';
    require_once 'vendor/autoload.php';
    require_once 'panels.php';
    \Faoxima\Admin\Activity\ActivityActor::identify($pdo, 'telegram', 'user', (string) ($from_id ?: ''), $connect);
    if (\Faoxima\Telegram\Runtime\Webhook::run() !== true) {
        return;
    }

    if (in_array($from_id, $admin_ids)) {
        $GLOBALS['rx_admin_scope'] = true;
        \Faoxima\Admin\Activity\ActivityActor::identify($pdo, 'telegram', 'admin', (string) $from_id, $connect);
        require_once 'admin.php';
    }

    $pdo = null;
    if ($connect instanceof mysqli) {
        $connect->close();
    }

} catch (Throwable $__rx_throwable) {
    $webhookFailed = true;
    \Faoxima\Core\Logging\RuntimeLog::throwable('index', $__rx_throwable);
    throw $__rx_throwable;
} finally {
    unset($telegramRoot, $telegramStage, $telegramRoute, $telegramHandler);
}
