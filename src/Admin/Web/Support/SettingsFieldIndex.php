<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

use Faoxima\Admin\Web\Pages\PanelSettings;

final class SettingsFieldIndex
{
    // Public fragments are stable display destinations, independent of storage keys.
    private const SECTIONS = [
        'bot' => ['settings.php', [
            'Bot_Status' => 'bot-service', 'roll_Status' => 'bot-rules', 'get_number' => 'bot-phone',
            'iran_number' => 'bot-iran-phone', 'auth_scope' => 'bot-auth-scope', 'verifystart' => 'bot-start-check',
            'verifybucodeuser' => 'bot-purchase-check', 'statusnewuser' => 'bot-signup-alert',
            'limit_usertest_all' => 'bot-test-limit', 'statusagentrequest' => 'bot-agent-requests',
            'agentreqprice' => 'bot-agent-fee', 'affiliatesstatus' => 'bot-affiliates',
            'affiliatespercentage' => 'bot-affiliate-rate', 'statussupportpv' => 'bot-direct-support',
            'antispam_status' => 'bot-antispam', 'antispam_msg_count' => 'bot-message-limit',
            'antispam_seconds' => 'bot-message-window', 'antispam_mute_seconds' => 'bot-mute-duration',
        ]],
        'app' => ['settings.php', [
            'forced_miniapp_mode' => 'app-entry', 'miniapp_ticket_mode' => 'app-ticket-entry', 'categoryhelp' => 'app-guide-categories',
            'auto_remove_reply_keyboard' => 'app-start-keyboard', 'statusnamecustom' => 'app-display-name',
            'subscription_link_button' => 'app-subscription-link', 'premium_emoji_status' => 'app-premium-emoji',
            'languageen' => 'app-english', 'languageru' => 'app-russian', 'status_keyboard_config' => 'app-config-buttons',
        ]],
        'schedule' => ['settings.php', [
            'daywarn' => 'schedule-expiry-warning', 'volumewarn' => 'schedule-volume-warning',
            'removedayc' => 'schedule-expiry-grace', 'cronvolumere' => 'schedule-volume-grace',
            'on_hold_day' => 'schedule-first-connect', 'panel_curl_timeout' => 'schedule-response-time', 'cron_status' => 'schedule-jobs',
        ]],
        'reporting' => ['settings.php', ['receipt_topic_reporting' => 'reporting-card-receipts']],
        'cards' => ['finance.php', [
            'Cartstatus' => 'cards-enabled', 'card_display_mode' => 'cards-display', 'Cartstatuspv' => 'cards-private-receipt',
            'minbalancecart' => 'cards-minimum', 'maxbalancecart' => 'cards-maximum', 'checkpaycartfirst' => 'cards-first-payment',
            'sbv_status' => 'cards-automatic-match', 'autoconfirmcart' => 'cards-auto-confirm',
            'statuscardautoconfirm' => 'cards-legacy-confirm', 'chashbackcart' => 'cards-cashback',
        ]],
        'payments' => ['finance.php', [
            'statusstar' => 'payment-stars', 'statusnowpayment' => 'payment-nowpayments', 'nowpaymentstatus' => 'payment-plisio',
            'statustarnado' => 'payment-tronado', 'zarinpalstatus' => 'payment-zarinpal', 'statustonpay' => 'payment-tonpay',
            'statusrialit' => 'payment-rialit', 'statustetraminator' => 'payment-tetraminator', 'statuscubepay' => 'payment-cubepay',
            'statusvariza' => 'payment-variza', 'statusabangateway' => 'payment-abangateway',
            'statusblupal' => 'payment-blupal', 'statusatlaspay' => 'payment-atlaspay',
        ]],
        'crypto' => ['finance.php', [
            'digistatus' => 'crypto-visibility', 'minbalancedigitaltron' => 'crypto-minimum', 'maxbalancedigitaltron' => 'crypto-maximum',
        ]],
        'limits' => ['finance.php', [
            'minbalance' => 'limits-wallet-minimum', 'maxbalance' => 'limits-wallet-maximum',
            'minbalancezarinpal' => 'limits-zarinpal', 'minbalanceplisio' => 'limits-plisio', 'minbalancenowpayment' => 'limits-nowpayments',
        ]],
        'extras' => ['finance.php', [
            'chashbackzarinpal' => 'extras-zarinpal-cashback', 'chashbackiranpay2' => 'extras-tronado-cashback',
            'cashbacknowpayment' => 'extras-nowpayments-cashback', 'chashbackplisio' => 'extras-plisio-cashback',
            'chashbackstar' => 'extras-stars-cashback', 'chashbackperfect' => 'extras-perfect-cashback',
        ]],
    ];

    public static function sectionAnchor(string $section): ?string
    {
        return isset(self::SECTIONS[$section]) ? 'settings-section-' . $section : null;
    }

    public static function fieldAnchor(string $section, string $field, string $type): ?string
    {
        $fragment = self::SECTIONS[$section][1][$field] ?? null;
        return $fragment !== null && in_array($type, ['select', 'number', 'flags', 'role_money'], true)
            ? 'settings-field-' . $fragment : null;
    }

    /** Project only static display metadata from the already permission-filtered tool areas. */
    public static function entries(array $areas): array
    {
        $pages = [];
        foreach ($areas as [, , $groups]) {
            foreach ($groups as $items) {
                foreach ($items as [$url, $label]) {
                    $pages[$url] = $label;
                }
            }
        }
        if (!isset($pages['settings.php']) && !isset($pages['finance.php'])) {
            return [];
        }

        $sections = PanelSettings::sections();
        $entries = [];
        foreach (self::SECTIONS as $key => [$page, $fields]) {
            if (!isset($pages[$page], $sections[$key])) {
                continue;
            }
            [$title, , $store, $metadata] = $sections[$key];
            if (($page === 'finance.php') !== ($store === 'payment')) {
                continue;
            }
            $url = $page . '?section=' . $key . '#';
            $entries[] = ['url' => $url . self::sectionAnchor($key), 'title' => $title, 'section' => $pages[$page]];
            foreach (array_keys($fields) as $field) {
                if (!isset($metadata[$field])) {
                    continue;
                }
                [$type, $label] = $metadata[$field];
                $anchor = self::fieldAnchor($key, $field, $type);
                if ($anchor !== null) {
                    $entries[] = ['url' => $url . $anchor, 'title' => $label, 'section' => $title];
                }
            }
        }
        return $entries;
    }
}
