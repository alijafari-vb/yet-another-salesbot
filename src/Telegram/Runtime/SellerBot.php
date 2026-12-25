<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Api\Runtime\Response;
use Faoxima\Core\Http\CurlRequest;
use Faoxima\Orders\Checkout\CheckoutChannels;
use JsonException;
use PDO;
use Throwable;

final class SellerBot
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS seller_bot_updates (
            bot_id BIGINT UNSIGNED NOT NULL,
            update_id BIGINT UNSIGNED NOT NULL,
            received_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (bot_id, update_id),
            KEY idx_seller_bot_received (received_at)
        ) ENGINE=InnoDB';
    }

    public static function run(string $config, string $appUrl, callable $connect, string $apiOrigin, ?array $gatewayUpdate = null, bool $gatewayCards = false, bool $gatewayPlans = false): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)) {
            Response::forbidden();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            Response::methodNotAllowed('POST');
        }
        try {
            $pdo = null;
            try { $pdo = $connect(); } catch (Throwable) {}
            $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo, $config));
            $name = $_GET['channel'] ?? null;
            $channel = is_string($name) && count($_GET) === 1 ? ($channels[$name] ?? null) : null;
            if (!isset($channel['webhookSecret'])) {
                Response::notFound();
            }
            $transportToken = $channel['botToken'];
            $relayAlias = getenv('FAOXIMA_SELLER_BOT_RELAY_ALIAS', true);
            if ($relayAlias !== false && $relayAlias !== '') {
                // The staging broker owns the provider credential. Keep the actual token
                // for validating Mini App sessions and the seller's recorded credentials.
                $botPrefix = strstr($transportToken, ':', true);
                if (!preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $apiOrigin)
                    || !preg_match('/\A[1-9][0-9]*:[A-Za-z0-9_-]{20,128}\z/', $relayAlias)
                    || strstr($relayAlias, ':', true) !== $botPrefix || $relayAlias === $transportToken) {
                    Response::fail(503, 'Seller bot relay unavailable');
                }
                $transportToken = $relayAlias;
            }
            $channel['allowCardSetup'] = $gatewayUpdate === null || $gatewayCards;
            $chatReceipts = ($gatewayUpdate === null || $gatewayCards) && (
                ($channel['chatReceipts'] ?? false) === true
                || (isset($channel['registrationOwner']) && CheckoutChannels::directSupport($channel)
                    && !empty($channel['manualCardOnly']))
            );
            if ($chatReceipts) $channel['chatReceipts'] = true;
            else unset($channel['chatReceipts']);
            if (AgentShop::enabled($channel)) unset($channel['supportKey']);
            $provided = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
            if (!hash_equals($channel['webhookSecret'], $provided)) {
                Response::unauthorized('Invalid Telegram webhook credential');
            }
            $brand = CheckoutChannels::brand($channel);
            if ($brand === null) {
                Response::notFound();
            }
            $link = CheckoutConversation::miniAppLink($appUrl, $name);
            $update = $gatewayUpdate ?? self::readUpdate();
            $callback = $update['callback_query'] ?? null;
            $message = $callback === null ? ($update['message'] ?? []) : ($callback['message'] ?? []);
            $chat = $message['chat'] ?? [];
            $chatId = $chat['id'] ?? null;
            $sender = ($callback ?? $message)['from']['id'] ?? null;
            $text = $message['text'] ?? null;
            $callbackId = $callback['id'] ?? null;
            $validCallback = is_string($callbackId) && preg_match('/\A[0-9]{1,32}\z/', $callbackId);
            $nativeCallback = $validCallback && is_string($callback['data'] ?? null)
                && str_starts_with($callback['data'], 'v3:');
            $bindCallback = AgentShop::enabled($channel) && $validCallback && is_string($callback['data'] ?? null)
                && preg_match('/\Aseller:bind:([a-f0-9]{32})\z/', $callback['data'], $bind);
            $challenge = isset($channel['identityApp']) && ($callback === null || $validCallback)
                ? StorefrontLinkPrompt::challenge($callback === null ? $text : null, $callback['data'] ?? null) : null;
            $help = $validCallback && ($callback['data'] ?? null) === 'seller:help';
            $command = $callback === null && is_string($text)
                && preg_match('/\A(?:\/(start)(?: [A-Za-z0-9_-]{1,64})?|\/(menu|shop|orders|services|renew|account|support|help|storewallet|buy|wallet|tickets|ticket))\z/', $text, $match)
                ? ($match[2] ?? $match[1]) : null;
            // Only customer actions are routed here. Never forward unknown seller
            // commands or callbacks into the main bot's admin/enrollment handlers.
            if ($command === 'start' && preg_match('/\A\/start (?:request[-_]?agent|agent[-_]?panel|agent[-_]?services|reseller|agent|seller[-_]?apply)(?:[_-]|\z)/i', $text)) {
                Response::ok();
            }
            $owner = $channel['registrationOwner'] ?? $channel['cardOwner'] ?? null;
            if ($validCallback && AgentShop::enabled($channel) && $sender === $owner) {
                $command = match ($callback['data'] ?? null) {
                    'seller:view' => 'view',
                    'seller:owner' => 'menu',
                    default => $command,
                };
            }
            $templates = $channel;
            $channel['allowPlans'] = AgentShop::enabled($channel) && ($gatewayUpdate === null || $gatewayPlans);
            $webSetting = $owner === $sender && $callback === null && is_string($text)
                && preg_match('/\A\/(setcard|setsupport|plans)(?:\s|$)/u', trim($text), $webSettingMatch)
                ? $webSettingMatch[1] : null;
            if ($owner === $sender && $validCallback && is_string($callback['data'] ?? null)
                && str_starts_with($callback['data'], 'plans:')) {
                $webSetting = 'plans';
            }
            if ($webSetting === 'plans' && empty($channel['allowPlans'])) $webSetting = null;
            if ($webSetting !== null) {
                $command = match ($webSetting) {
                    'setcard' => 'cardSettings',
                    'setsupport' => 'supportSettings',
                    default => 'plansSettings',
                };
            }
            if ($owner === $sender && AgentShop::enabled($channel) && isset($message['reply_to_message'])) {
                $pdo ??= $connect();
                $channel = \Faoxima\Orders\Checkout\SellerPlans::channel($pdo, $channel);
            }
            $ownerAction = isset($channel['registrationOwner']) && $sender === $channel['registrationOwner']
                && ($callback === null || $validCallback) ? OwnerConversation::action($update, $channel) : null;
            $ticket = AgentShop::enabled($channel) ? null : TicketConversation::action($update);
            if ($command === 'support' && isset($channel['supportKey'])) $ticket = ['list', '0', null];
            if ($command === 'wallet' && ($channel['customerWallet'] ?? false) !== true) $command = 'account';
            if (in_array($command, ['tickets', 'ticket'], true) && ($channel['supportKey'] ?? null) === null) $command = 'support';
            $action = match ($command) {
                'shop', 'buy' => ['c', '0'],
                'orders' => ['s', '0'],
                'storewallet', 'wallet' => ['w', '0'],
                'services', 'renew' => ['v', '0'],
                default => $validCallback ? CheckoutConversation::action($callback['data'] ?? null) : null,
            };
            if (($chat['type'] ?? null) !== 'private' || !is_int($chatId) || $chatId <= 0 || $sender !== $chatId
                || ($ownerAction === null && $ticket === null && $challenge === null && !$help && !$bindCallback
                    && !$nativeCallback && $command === null && $action === null
                    && !($callback === null && is_array($message['photo'] ?? null) && $message['photo'] !== []))) {
                Response::ok();
            }
            if (($action !== null || $ticket !== null) && $name === getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)) {
                Response::notFound();
            }
            $botId = strstr($channel['botToken'], ':', true);
            $updateId = $update['update_id'];
            $pdo ??= $connect();
            $offerManagedConfirmation = false;
            if (isset($channel['registrationOwner'])) {
                if (SellerBotRegistry::status($pdo, $name, $channel) === 'suspended') Response::ok();
                $bindLink = $callback === null && is_string($text) && preg_match('/\A\/start bind_([a-f0-9]{32})\z/', $text, $bind);
                $bound = false;
                if ($bindCallback || $bindLink) {
                    if ($sender !== $channel['registrationOwner']) Response::ok();
                    if ($bindCallback && !self::claim($pdo, $botId, $updateId)) Response::ok();
                    try {
                        $bound = SellerBotRegistry::confirm($pdo, $name, $channel, $sender, $bind[1]);
                    } catch (Throwable $error) {
                        if ($bindCallback) self::release($pdo, $botId, $updateId);
                        throw $error;
                    }
                    if ($bound && !AgentShop::enabled($channel)) Response::ok();
                    if ($bound) $command = 'start';
                    if ($bindCallback && !$bound) {
                        self::send($apiOrigin, $transportToken, 'answerCallbackQuery', [
                            'callback_query_id' => $callbackId, 'text' => 'برای بررسی اتصال، /start را بفرستید.',
                        ]);
                        Response::ok();
                    }
                }
                $active = SellerBotRegistry::active($pdo, $name, $channel);
            if ($active && $bindLink && !$bound) Response::ok();
            $inactiveCustomer = false;
            if (!$active) {
                $customerCommand = in_array($command, ['start', 'menu', 'shop', 'buy', 'orders', 'services',
                    'renew', 'account', 'support', 'help'], true);
                if ($sender !== $channel['registrationOwner'] && AgentShop::enabled($channel) && $customerCommand) {
                    // An inactive shop still answers its customers instead of silently dropping /start.
                    $inactiveCustomer = true;
                } else {
                    if (($text !== '/start' && !$bindLink) || $sender !== $channel['registrationOwner']
                        || !AgentShop::enabled($channel)) {
                        Response::ok();
                    }
                    $offerManagedConfirmation = true;
                }
            }
            if ($active) {
                    $channel['offers'] = \Faoxima\Orders\Checkout\SellerPlans::channel($pdo, $templates)['offers'];
                    $brand = AgentShop::brand($pdo, $channel, $brand);
                    if (isset($brand['directSupport'])) {
                        $channel['brand'] = $brand;
                        $channel['directSupport'] = $brand['directSupport'];
                    } else unset($channel['directSupport']);
                }
            }
            if ($callback === null && is_array($message['photo'] ?? null) && $message['photo'] !== []) {
                self::photoReceipt($pdo, (string) $name, $channel, $update, $apiOrigin, $transportToken, (int) $botId);
                Response::ok();
                return;
            }
            if (!$bindCallback && !self::claim($pdo, $botId, $updateId)) {
                Response::ok();
            }
            $shopOwner = $channel['registrationOwner'] ?? $channel['cardOwner'] ?? null;
            $blockedCustomer = $ownerAction === null && $ticket === null && !$bindCallback
                && $sender !== $shopOwner
                && \Faoxima\Orders\Checkout\OwnerCustomers::blocked($pdo, (int) $channel['sellerId'], (string) $sender);
            try {
                if ($blockedCustomer) {
                    // Blocked customers get one neutral reply before any v3 destination, purchase or menu effect.
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => CheckoutConversation::UNAVAILABLE,
                        'link_preview_options' => ['is_disabled' => true]];
                } elseif ($nativeCallback) {
                    $native = NativeWorkspaceCallbacks::consume(
                        $pdo, $name, $channel, (int) $sender, (string) $callback['data']);
                    $method = 'sendMessage';
                    if ($native === null) {
                        $payload = ['chat_id' => $chatId, 'text' => 'این دکمه معتبر یا مجاز نیست.',
                            'link_preview_options' => ['is_disabled' => true]];
                    } else {
                        $payload = NativeWorkspaceCallbacks::response(
                            $pdo, $name, $channels, $channel, (int) $sender,
                            $native['route'], $native['action'], $native['payload']);
                        $payload['chat_id'] = $chatId;
                    }
                } elseif ($inactiveCustomer) {
                    [$text, $buttons] = SellerChatMenu::render($pdo, $channels, $name, $channel, $brand['name'], $link, $chatId, $command);
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId,
                        'text' => "این فروشگاه در حال آماده‌سازی است و به‌زودی خرید در آن فعال می‌شود.\n" . $text,
                        'reply_markup' => ['inline_keyboard' => $buttons],
                        'link_preview_options' => ['is_disabled' => true]];
                } elseif ($offerManagedConfirmation) {
                    $nonce = SellerBotRegistry::renewManaged($pdo, $name, $channel, $sender);
                    if ($nonce === null) Response::ok();
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => 'برای اتصال همین فروشگاه، ثبت را تأیید کنید.',
                        'reply_markup' => ['inline_keyboard' => [[['text' => 'تأیید ثبت', 'callback_data' => 'seller:bind:' . $nonce]]]]];
                } elseif ($ownerAction !== null) {
                    [$text, $markup] = OwnerConversation::reply($pdo, $name, $channel, $chatId, $ownerAction, $text);
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => $markup,
                        'link_preview_options' => ['is_disabled' => true]];
                } elseif ($ticket !== null) {
                    [$text, $markup] = TicketConversation::respond($pdo, $name, $channel, $update, $ticket);
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];
                    if ($markup) $payload['reply_markup'] = $markup;
                } elseif ($challenge !== null) {
                    [$text, $buttons] = StorefrontLinkPrompt::respond($pdo, $name, $channel, $chatId, $challenge, $validCallback);
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text];
                    if ($buttons) {
                        $payload['reply_markup'] = ['inline_keyboard' => $buttons];
                    }
                } elseif ($action === null && !$help && AgentShop::enabled($channel)) {
                    [$text, $buttons] = SellerChatMenu::render($pdo, $channels, $name, $channel, $brand['name'], $link, $chatId, $command);
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => ['inline_keyboard' => $buttons]];
                } else {
                    [$method, $payload] = self::reply($pdo, $channel, $brand['name'], $link, $chatId, $updateId, $action,
                        $help ? $callbackId : null, $command, $gatewayUpdate !== null ? $name : null);
                    if (($channel['registrationOwner'] ?? null) === $chatId && ($action[0] ?? null) === 's') {
                        $refs = \Faoxima\Orders\Checkout\OwnerOrder::recent($pdo, $name, $chatId);
                        if ($refs) $payload['text'] = 'سفارش‌های اخیر شما';
                        foreach ($refs as $ref) {
                            $payload['reply_markup']['inline_keyboard'][] = [['text' => 'دریافت ادمین · ' . substr($ref, 0, 8),
                                'callback_data' => "ys:as:$ref:0"]];
                        }
                    }
                }
            } catch (Throwable $error) {
                // No call to Telegram has started. Checkout retries reuse the same draft or invoice.
                self::release($pdo, $botId, $updateId);
                throw $error;
            }
            [$reply, $status] = self::send($apiOrigin, $transportToken, $method, $payload);
            if (($reply['ok'] ?? null) !== true) {
                if (($reply['ok'] ?? null) === false && $status === 429) {
                    self::release($pdo, $botId, $updateId);
                    Response::fail(503, 'Telegram rate limited the send');
                }
                // A missing response cannot establish delivery. Keep the claim to avoid a second message.
                error_log('[seller-bot] outbound message was not confirmed');
            } elseif ($validCallback && !$help) {
                self::send($apiOrigin, $transportToken, 'answerCallbackQuery', ['callback_query_id' => $callbackId]);
            }
            Response::ok();
        } catch (Throwable $error) {
            error_log('[seller-bot] ' . $error::class . ' ' . $error->getCode());
            Response::fail(503, 'Seller bot temporarily unavailable');
        }
    }

    private static function reply(
        PDO $pdo, array $channel, string $brand, string $link, int $chatId, int $updateId, ?array $action, ?string $helpId,
        ?string $command, ?string $notificationChannel
    ): array {
        if ($helpId !== null) {
            return ['answerCallbackQuery', ['callback_query_id' => $helpId,
                'text' => isset($channel['directSupport']) && $channel['registrationOwner'] === $chatId
                    ? 'تنظیم کارت، پشتیبانی و پلن‌ها از وب‌اپ مدیریت انجام می‌شود.'
                    : 'برای تمدید، سرویس‌های من و سپس جزئیات سرویس را انتخاب کنید. برای پیگیری پرداخت به سفارش‌های من بروید.']];
        }
        $ownerId = $channel['registrationOwner'] ?? $channel['cardOwner'] ?? null;
        if ($ownerId === $chatId && in_array($command, ['plansSettings', 'cardSettings', 'supportSettings'], true)) {
            $route = $command === 'plansSettings' ? 'owner/products' : 'owner/settings';
            return ['sendMessage', ['chat_id' => $chatId,
                'text' => match ($command) {
                    'plansSettings' => 'مدیریت پلن‌ها از وب‌اپ انجام می‌شود.',
                    'cardSettings' => 'ثبت کارت دریافت وجه از وب‌اپ مدیریت انجام می‌شود.',
                    default => 'تنظیم آیدی پشتیبانی از وب‌اپ مدیریت انجام می‌شود.',
                },
                'reply_markup' => ['inline_keyboard' => [[
                    ['text' => 'ورود به وب‌اپ مدیریت', 'web_app' => ['url' => $link . '&section=transfer&workspace=' . $route]],
                ]]]]];
        }
        if ($ownerId === $chatId && in_array($command, ['start', 'menu'], true)) {
            try { $pending = \Faoxima\Orders\Checkout\SellerTransfer::pending($pdo, (int) $channel['sellerId']); }
            catch (\Throwable) { $pending = 0; }
            return ['sendMessage', ['chat_id' => $chatId,
                'text' => "مدیریت $brand از وب‌اپ انجام می‌شود.",
                'reply_markup' => ['inline_keyboard' => [[
                    ['text' => 'ورود به مدیریت' . ($pending > 0 ? " · بررسی رسیدها ($pending)" : ''),
                        'web_app' => ['url' => $link . '&section=transfer&workspace=owner/manage']],
                ]]]]];
        }
        if ($action !== null) {
            [$text, $buttons] = CheckoutConversation::respond($pdo, $channel, (string) $chatId, $action, $updateId, $notificationChannel, $link);
        } else {
            $text = match ($command) {
                'account' => "$brand\nشناسهٔ مشتری: $chatId\nبرای مشاهدهٔ حساب، «حساب من» را باز کنید.",
                'support' => isset($channel['supportKey']) ? 'برای ثبت درخواست یا دیدن پاسخ‌ها «پشتیبانی» را باز کنید.'
                    : 'پشتیبانی تیکتی این فروشگاه فعال نیست. وضعیت پرداخت را در سفارش‌های من بررسی کنید.',
                'help' => "خرید اشتراک: /shop\nمصرف و تمدید: /services\nوضعیت پرداخت: /orders\nحساب من: /account\nپشتیبانی: /support",
                default => "به $brand خوش آمدید.\nبرای بررسی مصرف یا تمدید، «سرویس‌های من» را انتخاب کنید.",
            };
            $policy = SellerChatMenu::customerPolicy($pdo, $channel);
            $keyboardRows = SellerChatMenu::keyboardRows($pdo, $channel, $link);
            if ($keyboardRows === []) {
                $buttons = [];
                if ($policy['buy']) {
                    $buttons[] = [['text' => 'خرید اشتراک', 'callback_data' => 'ys:c:0', '_rxsk' => 'home_buy'],
                        ['text' => 'پیگیری سفارش', 'callback_data' => 'ys:s:0']];
                }
                $buttons[] = [['text' => 'سرویس‌های من', 'callback_data' => 'ys:v:0', '_rxsk' => 'home_myservices'],
                    ['text' => 'جزئیات مصرف', 'web_app' => ['url' => $link . '&section=services']]];
                $buttons[] = [['text' => 'حساب من', 'web_app' => ['url' => $link . '&section=account'], '_rxsk' => 'home_account']];
                if ($policy['wallet']) {
                    $buttons[] = [['text' => 'کیف پول این فروشگاه', 'callback_data' => 'ys:w:0']];
                }
                $helpRow = [['text' => 'راهنما', 'callback_data' => 'seller:help', '_rxsk' => 'helpbtns']];
                if (isset($channel['supportKey'])) {
                    $buttons[] = [['text' => 'تیکت‌های من', 'callback_data' => 'ys:t:list:0'],
                        ['text' => 'تیکت جدید', 'callback_data' => 'ys:t:new:0']];
                    $helpRow[] = ['text' => 'پشتیبانی و پیوست‌ها', 'web_app' => ['url' => $link . '&section=tickets']];
                }
                if (($channel['registrationOwner'] ?? $channel['cardOwner'] ?? null) === $chatId) {
                    $pending = \Faoxima\Orders\Checkout\SellerTransfer::pending($pdo, $channel['sellerId']);
                    $label = 'کارت و رسیدهای فروشگاه';
                    if ($pending) $label .= " · بررسی رسیدها ($pending)";
                    $buttons[] = [['text' => $label, 'web_app' => ['url' => $link . '&section=transfer']]];
                }
                $buttons[] = $helpRow;
            } else {
                $seen = [];
                foreach ($keyboardRows as $row) {
                    foreach ($row as $item) {
                        $action = SellerChatMenu::buttonAction($item);
                        if ($action !== null) $seen[$action] = true;
                    }
                }
                $buttons = $keyboardRows;
                $buyRow = [];
                if ($policy['buy'] && !isset($seen['buy'])) {
                    $buyRow[] = ['text' => 'خرید اشتراک', 'callback_data' => 'ys:c:0', '_rxsk' => 'home_buy'];
                }
                if ($buyRow !== [] || !$policy['buy']) $buyRow[] = ['text' => 'پیگیری سفارش', 'callback_data' => 'ys:s:0'];
                if ($buyRow !== []) $buttons[] = $buyRow;
                $serviceRow = [];
                if (!isset($seen['services'])) {
                    $serviceRow[] = ['text' => 'سرویس‌های من', 'callback_data' => 'ys:v:0', '_rxsk' => 'home_myservices'];
                }
                $serviceRow[] = ['text' => 'جزئیات مصرف', 'web_app' => ['url' => $link . '&section=services']];
                $buttons[] = $serviceRow;
                $accountRow = [];
                if (!isset($seen['account'])) {
                    $accountRow[] = ['text' => 'حساب من', 'web_app' => ['url' => $link . '&section=account'], '_rxsk' => 'home_account'];
                }
                if ($accountRow !== []) $buttons[] = $accountRow;
                if ($policy['wallet']) {
                    $buttons[] = [['text' => 'کیف پول این فروشگاه', 'callback_data' => 'ys:w:0']];
                }
                $helpRow = [['text' => 'راهنما', 'callback_data' => 'seller:help', '_rxsk' => 'helpbtns']];
                if (isset($channel['supportKey'])) {
                    $buttons[] = [['text' => 'تیکت‌های من', 'callback_data' => 'ys:t:list:0'],
                        ['text' => 'تیکت جدید', 'callback_data' => 'ys:t:new:0']];
                    $helpRow[] = ['text' => 'پشتیبانی و پیوست‌ها', 'web_app' => ['url' => $link . '&section=tickets']];
                }
                if (($channel['registrationOwner'] ?? $channel['cardOwner'] ?? null) === $chatId) {
                    $pending = \Faoxima\Orders\Checkout\SellerTransfer::pending($pdo, $channel['sellerId']);
                    $label = 'کارت و رسیدهای فروشگاه';
                    if ($pending) $label .= " · بررسی رسیدها ($pending)";
                    $buttons[] = [['text' => $label, 'web_app' => ['url' => $link . '&section=transfer']]];
                }
                $buttons[] = $helpRow;
            }
        }
        array_unshift($buttons, [
            ['text' => 'باز کردن فروشگاه', 'web_app' => ['url' => $link]],
            ['text' => 'سفارش‌های من', 'web_app' => ['url' => $link . '&section=orders']],
        ]);
        $buttons = SellerChatMenu::styleRows($pdo, $buttons);
        return ['sendMessage', ['chat_id' => $chatId, 'text' => $text,
            'reply_markup' => ['inline_keyboard' => $buttons]]];
    }

    private static function photoReceipt(PDO $pdo, string $name, array $channel, array $update, string $origin,
        string $token, int $botId): void
    {
        if (($channel['chatReceipts'] ?? false) !== true) return;
        $message = $update['message'] ?? null;
        if (!is_array($message) || count($update) !== 2 || !is_int($update['update_id'] ?? null)
            || $update['update_id'] <= 0 || count(array_diff(array_keys($message),
                ['message_id', 'date', 'from', 'chat', 'photo', 'reply_to_message', 'caption', 'caption_entities',
                    'has_protected_content'])) !== 0) return;
        $reply = $message['reply_to_message'] ?? null;
        $chat = $message['chat'] ?? [];
        $from = $message['from'] ?? [];
        $photo = $message['photo'] ?? null;
        if (!is_array($chat) || ($chat['type'] ?? null) !== 'private' || !is_int($chat['id'] ?? null)
            || $chat['id'] <= 0 || ($from['id'] ?? null) !== $chat['id'] || ($from['is_bot'] ?? null) !== false
            || !is_array($photo) || $photo === [] || count($photo) > 10 || !is_array($reply)
            || ($reply['chat']['id'] ?? null) !== $chat['id'] || ($reply['chat']['type'] ?? null) !== 'private'
            || ($reply['from']['is_bot'] ?? null) !== true || (string) ($reply['from']['id'] ?? '') !== (string) $botId
            || !is_string($reply['text'] ?? null) || !preg_match('/\Aفاکتور ([a-f0-9]{32})\n/', $reply['text'], $match)
            || isset($reply['forward_origin']) || isset($reply['via_bot'])) return;
        $invoice = $match[1];
        $data = ['botId' => (string) $botId, 'chatId' => (int) $chat['id'], 'updateId' => (int) $update['update_id'],
            'invoice' => $invoice];
        if (!ChatReceipt::accept($pdo, $channel, $data, false, $name)) return;
        $best = null;
        foreach ($photo as $item) {
            $width = is_array($item) ? ($item['width'] ?? null) : null;
            $height = is_array($item) ? ($item['height'] ?? null) : null;
            $fileId = is_array($item) ? ($item['file_id'] ?? null) : null;
            $size = is_array($item) ? ($item['file_size'] ?? 0) : 0;
            if (!is_int($width) || !is_int($height) || $width <= 0 || $height <= 0 || $width * $height > 12000000
                || !is_int($size) || $size < 0 || $size > 1048576 || !is_string($fileId)
                || !preg_match('/\A[A-Za-z0-9_-]{1,512}\z/', $fileId)) continue;
            if ($best === null || $width * $height > $best['pixels']) $best = ['id' => $fileId, 'pixels' => $width * $height];
        }
        $photoBase64 = $best !== null ? self::downloadReceiptPhoto($origin, $token, $best['id']) : null;
        $stored = false;
        if ($photoBase64 !== null) {
            $data['photo'] = $photoBase64;
            $stored = ChatReceipt::accept($pdo, $channel, $data, true, $name);
        }
        $text = $stored
            ? 'رسید ثبت شد و در انتظار بررسی نماینده است. دوباره واریز نکنید.'
            : 'ثبت عکس انجام نشد. وضعیت فاکتور را در مینی‌اپ بررسی کنید و دوباره واریز نکنید.';
        self::send($origin, $token, 'sendMessage', ['chat_id' => (int) $chat['id'], 'text' => $text,
            'link_preview_options' => ['is_disabled' => true]]);
    }

    private static function downloadReceiptPhoto(string $origin, string $token, string $fileId): ?string
    {
        try {
            $api = rtrim($origin, '/') . '/bot' . $token . '/getFile';
            $client = new CurlRequest($api);
            $client->redactUrl();
            $client->requireTlsVerification();
            $client->setTimeout(8);
            $client->setHeaders(['Content-Type: application/json']);
            $meta = $client->post(json_encode(['file_id' => $fileId], JSON_THROW_ON_ERROR));
            if (($meta['status'] ?? 0) === 400) return null;
            if (($meta['status'] ?? 0) !== 200) throw new RuntimeException('Telegram receipt metadata unavailable');
            $payload = json_decode((string) ($meta['body'] ?? ''), true);
            $path = $payload['result']['file_path'] ?? null;
            $size = $payload['result']['file_size'] ?? 0;
            if (($payload['ok'] ?? null) !== true || !is_string($path)
                || !preg_match('~\Aphotos/[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)\z~i', $path)
                || !is_int($size) || $size > 1048576) return null;
            $file = new CurlRequest(rtrim($origin, '/') . '/file/bot' . $token . '/' . $path);
            $file->redactUrl();
            $file->requireTlsVerification();
            $file->setTimeout(8);
            $binary = $file->get();
            if (($binary['status'] ?? 0) !== 200 || !is_string($binary['body'] ?? null)
                || strlen($binary['body']) === 0 || strlen($binary['body']) > 1048576) return null;
            return base64_encode($binary['body']);
        } catch (Throwable $error) {
            throw new RuntimeException('Telegram receipt download unavailable', 0, $error);
        }
    }

    private static function claim(PDO $pdo, string $botId, int $updateId): bool
    {
        $claim = $pdo->prepare('INSERT IGNORE INTO seller_bot_updates (bot_id, update_id, received_at) VALUES (?, ?, ?)');
        $claim->execute([$botId, $updateId, time()]);
        return $claim->rowCount() === 1;
    }

    private static function release(PDO $pdo, string $botId, int $updateId): void
    {
        $pdo->prepare('DELETE FROM seller_bot_updates WHERE bot_id = ? AND update_id = ?')->execute([$botId, $updateId]);
    }

    private static function send(string $origin, string $token, string $method, array $payload): array
    {
        $client = new CurlRequest($origin . '/bot' . $token . '/' . $method);
        $client->redactUrl();
        $client->requireTlsVerification();
        $client->setTimeout(6);
        $client->setHeaders(['Content-Type: application/json']);
        $result = $client->post(json_encode($payload, JSON_THROW_ON_ERROR));
        return [json_decode((string) ($result['body'] ?? ''), true), $result['status'] ?? 0];
    }

    private static function readUpdate(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 65537);
        if ($raw === false || strlen($raw) > 65536) {
            Response::fail(413, 'Telegram update too large');
        }
        try {
            $update = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Response::badRequest('Invalid Telegram update');
        }
        if (!is_int($update['update_id'] ?? null) || $update['update_id'] <= 0) {
            Response::badRequest('Invalid Telegram update ID');
        }
        return $update;
    }
}
