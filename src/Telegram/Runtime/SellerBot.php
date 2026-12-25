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
            if (!$gatewayCards || !$gatewayUpdate) unset($channel['chatReceipts']);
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
                && preg_match('/\A(?:\/(start)(?: [A-Za-z0-9_-]{1,64})?|\/(menu|shop|orders|services|renew|account|support|help|storewallet))\z/', $text, $match)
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
            $planAction = $channel['allowPlans'] && $owner === $sender && ($callback === null || $validCallback)
                ? PlanConversation::action($update, $channel) : null;
            if ($planAction) $command = 'plans';
            if ($owner === $sender && AgentShop::enabled($channel) && isset($message['reply_to_message'])) {
                $pdo ??= $connect();
                $channel = \Faoxima\Orders\Checkout\SellerPlans::channel($pdo, $channel);
            }
            $ownerAction = isset($channel['registrationOwner']) && $sender === $channel['registrationOwner']
                && ($callback === null || $validCallback) ? OwnerConversation::action($update, $channel) : null;
            $activation = $callback === null && is_int($owner) && $sender === $owner && is_string($text)
                && preg_match('/\A\/setcard ([0-9]{16})(?: ([^\r\n]{1,160}))?\z/u', $text, $destination);
            if ($activation && CheckoutChannels::directSupport($channel) && !$channel['allowCardSetup']) {
                Response::forbidden();
            }
            if ($activation) $command = 'card';
            $setSupport = AgentShop::enabled($channel) && $sender === $owner && $callback === null
                && is_string($text) && preg_match('/\A\/setsupport (\S{1,33})\z/u', $text, $supportMatch);
            if ($setSupport) $command = 'setsupport';
            $ticket = AgentShop::enabled($channel) ? null : TicketConversation::action($update);
            if ($command === 'support' && isset($channel['supportKey'])) $ticket = ['list', '0', null];
            $action = match ($command) {
                'shop' => ['c', '0'],
                'orders' => ['s', '0'],
                'storewallet' => ['w', '0'],
                'services', 'renew' => ['v', '0'],
                default => $validCallback ? CheckoutConversation::action($callback['data'] ?? null) : null,
            };
            if (($chat['type'] ?? null) !== 'private' || !is_int($chatId) || $chatId <= 0 || $sender !== $chatId
                || ($ownerAction === null && $ticket === null && $challenge === null && !$help && !$bindCallback
                    && !$nativeCallback && $command === null && $action === null)) {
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
                if (!$active) {
                    if (($text !== '/start' && !$bindLink) || $sender !== $channel['registrationOwner']
                        || !AgentShop::enabled($channel)) {
                        Response::ok();
                    }
                    $offerManagedConfirmation = true;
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
                } elseif ($offerManagedConfirmation) {
                    $nonce = SellerBotRegistry::renewManaged($pdo, $name, $channel, $sender);
                    if ($nonce === null) Response::ok();
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => 'برای اتصال همین فروشگاه، ثبت را تأیید کنید.',
                        'reply_markup' => ['inline_keyboard' => [[['text' => 'تأیید ثبت', 'callback_data' => 'seller:bind:' . $nonce]]]]];
                } elseif ($planAction) {
                    [$text, $markup] = PlanConversation::reply($pdo, $name, $templates, $chatId, $planAction);
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text, 'reply_markup' => $markup];
                } elseif ($setSupport) {
                    try {
                        $contact = AgentShop::setSupport($pdo, $name, $channel, (string) $sender,
                            $supportMatch[1] === '-' ? '' : $supportMatch[1]);
                        $text = $contact === '' ? 'آیدی پشتیبانی حذف شد.' : "پشتیبانی فروشگاه ثبت شد @$contact";
                    } catch (\DomainException) {
                        $text = 'آیدی پشتیبانی معتبر نیست. فقط نام کاربری تلگرام را وارد کنید.';
                    }
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text];
                } elseif ($activation) {
                    try {
                        if (CheckoutChannels::directSupport($channel)) {
                            \Faoxima\Orders\Checkout\TransferDestination::register($pdo, $name, $channel, $sender,
                                $destination[1], $destination[2] ?? '');
                        } else {
                            \Faoxima\Orders\Checkout\SellerTransfer::register($pdo, $channel['sellerId'],
                                'tg/' . $sender, $destination[1]);
                        }
                        $text = 'کارت دریافت وجه با چهار رقم پایانی ' . substr($destination[1], -4) . ' ثبت شد.';
                    } catch (\DomainException) {
                        $text = 'شماره کارت و نام صاحب حساب را بررسی کنید. تغییر اطلاعات ثبت‌شده امکان‌پذیر نیست.';
                    }
                    $method = 'sendMessage';
                    $payload = ['chat_id' => $chatId, 'text' => $text];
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
                    ? "تنظیم پشتیبانی در مدیریت یا با دستور\n/setsupport @username\nحذف آیدی با /setsupport -"
                    : 'برای تمدید، سرویس‌های من و سپس جزئیات سرویس را انتخاب کنید. برای پیگیری پرداخت به سفارش‌های من بروید.']];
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
            $keyboardRows = SellerChatMenu::keyboardRows($pdo, $channel, $link);
            if ($keyboardRows === []) {
                $buttons = [
                    [['text' => 'خرید اشتراک', 'callback_data' => 'ys:c:0', '_rxsk' => 'home_buy'],
                        ['text' => 'پیگیری سفارش', 'callback_data' => 'ys:s:0']],
                    [['text' => 'سرویس‌های من', 'callback_data' => 'ys:v:0', '_rxsk' => 'home_myservices'],
                        ['text' => 'جزئیات مصرف', 'web_app' => ['url' => $link . '&section=services']]],
                    [['text' => 'حساب من', 'web_app' => ['url' => $link . '&section=account'], '_rxsk' => 'home_account'],
                        ['text' => 'تنظیم پیام‌ها', 'web_app' => ['url' => $link . '&section=campaigns']]],
                ];
                if (($channel['customerWallet'] ?? false) === true) {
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
                if (!isset($seen['buy'])) {
                    $buyRow[] = ['text' => 'خرید اشتراک', 'callback_data' => 'ys:c:0', '_rxsk' => 'home_buy'];
                }
                $buyRow[] = ['text' => 'پیگیری سفارش', 'callback_data' => 'ys:s:0'];
                $buttons[] = $buyRow;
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
                $accountRow[] = ['text' => 'تنظیم پیام‌ها', 'web_app' => ['url' => $link . '&section=campaigns']];
                $buttons[] = $accountRow;
                if (($channel['customerWallet'] ?? false) === true) {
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
