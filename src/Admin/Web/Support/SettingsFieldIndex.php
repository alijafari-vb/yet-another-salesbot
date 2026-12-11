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
        ]],
        'extras' => ['finance.php', [
            'chashbackzarinpal' => 'extras-zarinpal-cashback', 'chashbackiranpay2' => 'extras-tronado-cashback',
            'cashbacknowpayment' => 'extras-nowpayments-cashback', 'chashbackplisio' => 'extras-plisio-cashback',
            'chashbackstar' => 'extras-stars-cashback', 'chashbackperfect' => 'extras-perfect-cashback',
        ]],
    ];

    // Both amount bounds are discoverable for these existing, explicitly approved payment methods.
    private const LIMIT_METHODS = [
        'zarinpal' => ['zarinpal', 'ZarinPal'], 'plisio' => ['plisio', 'پلیسیو'],
        'nowpayment' => ['nowpayments', 'ناو پیمنتس'], 'iranpay2' => ['tronado', 'ترونادو'],
        'tonpay' => ['tonpay', 'تون پی'], 'rialit' => ['rialit', 'Rialit'],
        'tetraminator' => ['tetraminator', 'تترمیناتور'], 'cubepay' => ['cubepay', 'کیوب پی'],
        'blupal' => ['blupal', 'BluPal'], 'variza' => ['variza', 'Variza'],
        'abangateway' => ['abangateway', 'Aban Gateway'], 'atlaspay' => ['atlaspay', 'اطلس پی'],
        'star' => ['stars', 'Telegram Stars'], 'iranpay' => ['iranpay', 'IranPay'],
        'perfect' => ['perfectmoney', 'Perfect Money'],
    ];

    private const ALIASES = [
        'settings-section-bot' => ['Bot settings'], 'settings-section-app' => ['Mini App'],
        'settings-section-schedule' => ['Cron', 'زمان بندی'], 'settings-section-cards' => ['Card to card'],
        'settings-section-payments' => ['Gateways'], 'settings-section-crypto' => ['Crypto', 'ارز دیجیتال'],
        'settings-section-limits' => ['Payment limits'], 'settings-section-extras' => ['Cashback'],
        'settings-field-bot-auth-scope' => ['Authentication scope'],
        'settings-field-bot-antispam' => ['Anti spam', 'ضد اسپم'],
        'settings-field-app-ticket-entry' => ['Mini App tickets'],
        'settings-field-schedule-jobs' => ['Scheduled jobs', 'Cron jobs'],
        'settings-field-payment-stars' => ['Telegram Stars'], 'settings-field-payment-nowpayments' => ['ناو پیمنتس', 'Now Payments'],
        'settings-field-payment-plisio' => ['پلیسیو'], 'settings-field-payment-tronado' => ['ترونادو'],
        'settings-field-payment-zarinpal' => ['ZarinPal'], 'settings-field-payment-tonpay' => ['تون پی'],
        'settings-field-payment-cubepay' => ['کیوب پی'], 'settings-field-payment-atlaspay' => ['اطلس پی'],
    ];

    private static function fields(string $section): array
    {
        $fields = self::SECTIONS[$section][1] ?? [];
        if ($section === 'limits') {
            foreach (self::LIMIT_METHODS as $field => [$fragment]) {
                $fields['minbalance' . $field] = 'limits-' . $fragment;
                $fields['maxbalance' . $field] = 'limits-' . $fragment . '-maximum';
            }
        }
        return $fields;
    }

    public static function sectionAnchor(string $section): ?string
    {
        return isset(self::SECTIONS[$section]) ? 'settings-section-' . $section : null;
    }

    public static function fieldAnchor(string $section, string $field, string $type): ?string
    {
        $fragment = self::fields($section)[$field] ?? null;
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
        foreach (self::SECTIONS as $key => [$page]) {
            if (!isset($pages[$page], $sections[$key])) {
                continue;
            }
            [$title, , $store, $metadata] = $sections[$key];
            if (($page === 'finance.php') !== ($store === 'payment')) {
                continue;
            }
            $url = $page . '?section=' . $key . '#';
            $anchor = self::sectionAnchor($key);
            $entries[] = self::entry($url, $anchor, $title, $pages[$page], self::ALIASES[$anchor] ?? []);
            foreach (array_keys(self::fields($key)) as $field) {
                if (!isset($metadata[$field])) {
                    continue;
                }
                [$type, $label] = $metadata[$field];
                $anchor = self::fieldAnchor($key, $field, $type);
                if ($anchor !== null) {
                    $aliases = self::ALIASES[$anchor] ?? [];
                    if ($key === 'limits' && isset(self::LIMIT_METHODS[substr($field, 10)])) {
                        [, $method] = self::LIMIT_METHODS[substr($field, 10)];
                        $aliases = str_starts_with($field, 'min')
                            ? ['حداقل مبلغ ' . $method, 'Minimum ' . $method]
                            : ['حداکثر مبلغ ' . $method, 'Maximum ' . $method];
                    }
                    $entries[] = self::entry($url, $anchor, $label, $title, $aliases);
                }
            }
        }
        return $entries;
    }

    private static function entry(string $url, string $anchor, string $title, string $section, array $aliases): array
    {
        $entry = ['url' => $url . $anchor, 'title' => $title, 'section' => $section];
        return $aliases === [] ? $entry : $entry + ['aliases' => $aliases];
    }
}
