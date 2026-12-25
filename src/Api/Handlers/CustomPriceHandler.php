<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use InvalidArgumentException;

final class CustomPriceHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    private function strictQuantity(string $field): int
    {
        if (!array_key_exists($field, $this->data) || $this->data[$field] === null || $this->data[$field] === '') {
            return 0;
        }
        $raw = $this->data[$field];
        if (is_bool($raw) || is_array($raw) || is_object($raw)) {
            \Faoxima\Api\Runtime\Response::badRequest('حجم یا زمان نامعتبر است.');
        }
        $text = \Faoxima\Orders\Pricing\ExchangePricing::fxAsciiDigits(is_string($raw) ? trim($raw) : (string) $raw);
        if ($text === '' || !preg_match('/^\d{1,10}$/D', $text) || (int) $text > 1000000000) {
            \Faoxima\Api\Runtime\Response::badRequest('حجم یا زمان نامعتبر است.');
        }
        return (int) $text;
    }

    public function handle(): void
    {
        $this->requireMethod('GET');

        $codePanel = $this->resolveCountryId();
        if ($codePanel === '') {
            \Faoxima\Api\Runtime\Response::badRequest('country_id is required');
        }
        $panel = $this->loadPanelByCode($codePanel);
        if (\Faoxima\Services\Panels\Drivers\JovadPanel::jovadMiniAppReject($panel)) {
            return;
        }
        if (\Faoxima\Services\Panels\PanelLimits::panel_creation_limit_reached($panel)) {
            \Faoxima\Api\Runtime\Response::fail(409, \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_purchase_panel_limit_reached', 'ظرفیت ساخت کانفیگ در این پنل تکمیل شده است.'));
        }

        $panel['_custom_quote_user'] = [(string)$this->user['id'], (string)($this->user['agent'] ?? 'f'), (int)($this->user['pricediscount'] ?? 0)];
        $agent = $this->user['agent'] ?? 'f';

        $custom = $this->decodeJsonField($panel['customvolume'] ?? null);
        $main   = $this->decodeJsonField($panel['mainvolume'] ?? null);
        $max    = $this->decodeJsonField($panel['maxvolume'] ?? null);
        $minT   = $this->decodeJsonField($panel['maintime'] ?? null);
        $maxT   = $this->decodeJsonField($panel['maxtime'] ?? null);

        $isCustomActive = (int)($custom[$agent] ?? 0) === 1
            && ($panel['type'] ?? '') !== 'Manualsale';

        // Only server-side quantities are accepted. Any client-supplied price/total is ignored.
        $trafficGb = $this->strictQuantity('traffic_gb');
        $timeDays  = $this->strictQuantity('time_days');

        $fxKinds = ['custom_volume', 'custom_time', 'custom_ip'];
        $resolved = null;
        $config = \Faoxima\Orders\Pricing\CustomDuration::fx_duration_config($panel, $agent);
        if ($isCustomActive && ($trafficGb !== 0 || $timeDays !== 0)) {
            if ($trafficGb < (int)($main[$agent] ?? 0) || $trafficGb > (int)($max[$agent] ?? 0)
                || $timeDays < (int)($minT[$agent] ?? 0) || $timeDays > (int)($maxT[$agent] ?? 0)) {
                \Faoxima\Api\Runtime\Response::badRequest('حجم یا زمان نامعتبر است.');
            }
            try {
                $resolved = \Faoxima\Orders\Pricing\CustomDuration::fx_custom_resolve($panel, $agent, $trafficGb, $timeDays);
            } catch (InvalidArgumentException $e) {
                \Faoxima\Api\Runtime\Response::badRequest($e->getMessage());
            }
            try {
                $panel = \Faoxima\Orders\Pricing\CustomDuration::fx_custom_api_quote_panel($panel, $this->user, ['price_product' => $resolved['price'], 'code_product' => 'customvolume',
                    'Volume_constraint' => $trafficGb, 'Service_time' => $timeDays], 'buy', \Faoxima\Api\Runtime\Input::string($this->data, 'discount_code'));
            } catch (InvalidArgumentException $e) {
                \Faoxima\Api\Runtime\Response::badRequest($e->getMessage());
            }
            $price = $panel['_custom_quote_total'];
        } else {
            $price = $isCustomActive ? 0 : false;
        }
        $breakdown = $panel['_custom_quote_breakdown'] ?? null;
        $result = [
            'price'        => $price,
            'ip_limit'     => $isCustomActive ? \Faoxima\Services\Panels\ConnectionPolicy::customIpLimit($panel) : 0,
            'ip_price'     => $resolved['ip_price'] ?? 0,
            'duration_pricing' => $config['enabled'],
            'duration_tariffs' => \Faoxima\Orders\Pricing\CustomDuration::fx_duration_public_tariffs($panel, $agent),
            'price_per_gb' => $resolved['price_per_gb'] ?? null,
            'price_per_day' => $resolved['time_price'] ?? null,
            'breakdown'    => $breakdown,
            'explanation'  => is_array($breakdown) ? \Faoxima\Orders\Pricing\PriceBreakdown::explain($breakdown) : '',
            'rate_version' => $breakdown['rate_version'] ?? ($resolved['rate_version'] ?? ''),
            'traffic_min'  => (int)($main[$agent] ?? 0),
            'traffic_max'  => (int)($max[$agent] ?? 0),
            'time_min'     => (int)($minT[$agent] ?? 0),
            'time_max'     => (int)($maxT[$agent] ?? 0),
            'fx_enabled'   => \Faoxima\Orders\Pricing\ExchangePricing::fxContext($panel, $fxKinds) !== null,
            'fx_quote'     => \Faoxima\Orders\Pricing\ExchangePricing::fxQuoteToken($panel, $fxKinds),
        ];
        \Faoxima\Api\Runtime\Response::ok($result);
    }
}
