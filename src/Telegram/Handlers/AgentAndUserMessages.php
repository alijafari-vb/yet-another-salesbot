<?php

namespace Faoxima\Telegram\Handlers;

use Faoxima\Admin\Agents\AgentRequests;

/**
 * Handler stage. Inherited by value: $admin_ids, $backuser, $caption, $datain, $datatextbot, $first_name, $from_id, $keyboard, $keyboardagent, $message_id, $pdo, $photo, $photoid, $setting, $telegramRoute, $textbotlang, $update, $user, $username.
 * Inherited or exported by reference: $Response, $adminrulecheck, $status, $stmt, $text.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class AgentAndUserMessages
{
    public static function handle(
        &$Response,
        $admin_ids,
        &$adminrulecheck,
        $backuser,
        $caption,
        $datain,
        $datatextbot,
        $first_name,
        $from_id,
        $keyboard,
        $keyboardagent,
        $message_id,
        $pdo,
        $photo,
        $photoid,
        $setting,
        &$status,
        &$stmt,
        $telegramRoute,
        &$text,
        $textbotlang,
        $update,
        $user,
        $username
    ) {
        switch ($telegramRoute) {
        case 'service_search':
            sendmessage($from_id, '📌 نام اشتراک، شناسهٔ اشتراک یا لینک اشتراک را بفرستید.', $backuser, 'HTML');
            \Faoxima\Telegram\Navigation\Steps::step('getuseragnetservice', $from_id);
            break;
        case 'user_response':
            \Faoxima\Telegram\Navigation\Steps::step('getmessageAsuser', $from_id);
            sendmessage($from_id, $textbotlang['Admin']['ManageUser']['GetTextResponse'], $backuser, 'HTML');
            break;
        case 'user_message':
            if (!isset($update['message']) && empty($text)) { return; }
            sendmessage($from_id, $textbotlang['users']['support']['sendmessageadmin'], $keyboard, 'HTML');
            $Response = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => $textbotlang['users']['support']['answermessage'], 'callback_data' => 'Response_' . $from_id],
                    ],
                ]
            ]);
            foreach ($admin_ids as $id_admin) {
                $adminrulecheck = \Faoxima\Core\Database\Db::select("admin", "*", "id_admin", $id_admin, "select");
                if ($adminrulecheck['rule'] == "Seller")
                    continue;
                if ($text) {
                    $textsendadmin = sprintf($textbotlang['Admin']['MessageBulk']['usermessage'], $from_id, $username, $caption . $text);
                    sendmessage($id_admin, $textsendadmin, $Response, 'HTML');
                }
                if ($photo) {
                    $textsendadmin = sprintf($textbotlang['Admin']['MessageBulk']['userresponse'], $from_id, $username, $caption);
                    telegram('sendphoto', [
                        'chat_id' => $id_admin,
                        'photo' => $photoid,
                        'reply_markup' => $Response,
                        'caption' => $textsendadmin,
                        'parse_mode' => "HTML",
                    ]);
                }
            }
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 'agent_panel':
            if ($setting['inlinebtnmain'] == "oninline" || (method_exists(\Faoxima\Telegram\Presentation\Sections::class, 'rx_richSectionActive') && \Faoxima\Telegram\Presentation\Sections::rx_richSectionActive('agent'))) {
                Editmessagetext($from_id, $message_id, $textbotlang['Admin']['agent']['agenttext'], $keyboardagent, 'HTML');
            } else {
                sendmessage($from_id, $textbotlang['Admin']['agent']['agenttext'], $keyboardagent, 'HTML');
            }
            break;
        case 'agent_name_prompt':
            sendmessage($from_id, $textbotlang['users']['selectusername'], $backuser, 'html');
            \Faoxima\Telegram\Navigation\Steps::step('selectusernamecustom', $from_id);
            break;
        case 'agent_name':
            if (!isset($update['message']) && empty($text)) { return; }
            $text = str_replace('_', '-', $text);
            if (!preg_match('~(?![_-])^[a-z][a-z\d_-]{2,32}(?<![_-])$~i', $text)) {
                sendmessage($from_id, $textbotlang['users']['invalidusername'], $backuser, 'HTML');
                return;
            }
            sendmessage($from_id, $textbotlang['Admin']['agent']['submitusername'], $keyboardagent, 'html');
            \Faoxima\Core\Database\Db::update("user", "namecustom", $text, "id", $from_id);
            \Faoxima\Telegram\Navigation\Steps::step("home", $from_id);
            break;
        case 'agent_start':
            $existingAgentRequest = \Faoxima\Core\Database\Db::select("Requestagent", "*", "id", $from_id, "select", ['cache' => false]);
            if ($existingAgentRequest) {
                // فقط درخواستی که هنوز در حال بررسی (waiting) است مانع ثبت درخواست جدید می‌شود.
                if ($existingAgentRequest['status'] == "waiting") {
                    sendmessage($from_id, $textbotlang['users']['agenttext']['requestreport'], null, 'html');
                    return;
                }
            }
            if ($user['agent'] != "f") {
                $message = $textbotlang['users']['agenttext']['isagent'];
                $buttons = null;
                $chat = $update['callback_query']['message']['chat'] ?? $update['message']['chat'] ?? [];
                if (($chat['type'] ?? '') === 'private' && (string) ($chat['id'] ?? '') === (string) $from_id
                    && \Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo ?? null)) {
                    try {
                        $summary = \Faoxima\Payments\Fulfillment\Store::tx($pdo, static fn ($db) =>
                            \Faoxima\Orders\Checkout\AgentServices::run($db, (string) $from_id, ['operation' => 'list']));
                        $message .= "\n" . \Faoxima\Wallet\Balance\ResellerCredit::LEVELS[$summary['level']];
                        $message .= "\nاعتبار آزاد · " . ($summary['available'] === null ? 'نامحدود' : number_format($summary['available']) . ' تومان');
                        $message .= "\nرزرو تا تحویل · " . number_format($summary['reserved']) . ' تومان';
                        if (isset($summary['recharge'])) {
                            $buttons = json_encode(['inline_keyboard' => [
                                [['text' => 'خرید عمده و سرویس‌های من', 'url' => str_replace('agent_recharge', 'agent_services', $summary['recharge'])]],
                                [['text' => 'شارژ کیف اصلی', 'url' => $summary['recharge']]],
                            ]], JSON_THROW_ON_ERROR);
                        }
                    } catch (\Throwable $error) {
                        $message .= "\nاعتبار نمایندگی در دسترس نیست.";
                    }
                }
                sendmessage($from_id, $message, $buttons, 'html');
                return;
            }
            // Only a new application needs funds. The existing fee may have used the entire balance.
            if ($user['Balance'] < $setting['agentreqprice']) {
                $priceagent = number_format($setting['agentreqprice']);
                sendmessage($from_id, sprintf($textbotlang['users']['agenttext']['insufficientbalanceagent'], $priceagent), $backuser, 'HTML');
                return;
            }
            if ($datain == "requestagent") {
                Editmessagetext($from_id, $message_id, $datatextbot['text_request_agent_dec'], $backuser);
            } else {
                sendmessage($from_id, $datatextbot['text_request_agent_dec'], $backuser, 'html');
            }
            \Faoxima\Telegram\Navigation\Steps::step("getagentrequest", $from_id);
            break;
        case 'agent_request':
            if (!isset($update['message']) && empty($text)) { return; }
            try {
                $agentToken = AgentRequests::submit($pdo, (string)$from_id, (string)$username, trim((string)$text),
                    (string)($update['update_id'] ?? $update['message']['message_id'] ?? ''));
            } catch (\DomainException $error) {
                sendmessage($from_id, $error->getMessage(), $backuser, 'HTML');
                return;
            }
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            if ($agentToken === null) {
                sendmessage($from_id, $textbotlang['users']['agenttext']['requestreport'], $keyboard, 'HTML');
                return;
            }
            sendmessage($from_id, $textbotlang['users']['agenttext']['endrequest'], $keyboard, 'HTML');
            $escape = static fn ($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $textrequestagent = sprintf($textbotlang['users']['agenttext']['agent-request'], $from_id, $escape($username), $escape($first_name), $escape($text));
            $keyboardmanage = json_encode([
                'inline_keyboard' => [
                    [['text' => $textbotlang['users']['agenttext']['acceptrequest'], 'callback_data' => "addagentrequest_{$from_id}:{$agentToken}"], ['text' => $textbotlang['users']['agenttext']['rejectrequest'], 'callback_data' => "rejectrequesta_{$from_id}:{$agentToken}"]],
                    [
                        ['text' => $textbotlang['users']['SendMessage'], 'callback_data' => 'Response_' . $from_id],
                    ],
                ]
            ]);
            foreach ($admin_ids as $admin) {
                sendmessage($admin, $textrequestagent, $keyboardmanage, 'HTML');
            }
            break;
        }

        return true;
    }
}
