<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

use InvalidArgumentException;
use ManagePanel;

final class ServiceRenewPreviewHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');

        $username = \Faoxima\Api\Runtime\Input::string($this->data, 'username');
        if ($username === '') {
            \Faoxima\Api\Runtime\Response::badRequest('username is required');
        }

        $invoice = $this->subscriptionInvoice($username);

        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        if (empty($panel)) {
            \Faoxima\Api\Runtime\Response::notFound('Panel not found');
        }

        $panel['_custom_quote_user'] = [(string)$this->user['id'], (string)($this->user['agent'] ?? 'f'), (int)($this->user['pricediscount'] ?? 0)];
        $custom = \Faoxima\Api\Runtime\Input::array($this->data, 'custom');
        $monetary = null;
        $agent = (string) ($this->user['agent'] ?? 'f');
        $discountCode = \Faoxima\Api\Runtime\Input::string($this->data, 'discount_code');
        if (!empty($custom)) {
            $quantity = static function ($raw, string $label): int {
                if (is_bool($raw) || is_array($raw) || is_object($raw) || $raw === null) {
                    \Faoxima\Api\Runtime\Response::badRequest($label . ' نامعتبر است.');
                }
                $text = \Faoxima\Orders\Pricing\ExchangePricing::fxAsciiDigits(is_string($raw) ? trim($raw) : (string) $raw);
                if ($text === '' || !preg_match('/^\d{1,10}$/D', $text) || (int) $text > 1000000000) {
                    \Faoxima\Api\Runtime\Response::badRequest($label . ' نامعتبر است.');
                }
                return (int) $text;
            };
            $volume = $quantity($custom['volume_gb'] ?? null, 'حجم');
            $days = $quantity($custom['time_days'] ?? null, 'زمان');
            $pricingPanel = \Faoxima\Orders\Pricing\CustomDuration::fx_custom_renew_panel($panel, $agent);
            if ($volume < (\Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($pricingPanel, 'mainvolume', $agent) ?? 0)
                || $volume > (\Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($pricingPanel, 'maxvolume', $agent) ?? 0)
                || $days < (\Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($pricingPanel, 'maintime', $agent) ?? 0)
                || $days > (\Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($pricingPanel, 'maxtime', $agent) ?? 0)) {
                \Faoxima\Api\Runtime\Response::badRequest('حجم یا زمان نامعتبر است.');
            }
            try {
                $durationPricing = \Faoxima\Orders\Pricing\CustomDuration::fx_duration_config($panel, $agent)['enabled'];
                $monetary = \Faoxima\Orders\Pricing\CustomDuration::fx_custom_resolve($pricingPanel, $agent, $durationPricing ? ($custom['volume_gb'] ?? 0) : $volume, $durationPricing ? ($custom['time_days'] ?? 0) : $days);
            } catch (InvalidArgumentException $e) {
                \Faoxima\Api\Runtime\Response::badRequest($e->getMessage());
            }
            $kinds = ['custom_volume', 'custom_time', 'custom_ip'];
            try {
                $panel = \Faoxima\Orders\Pricing\CustomDuration::fx_custom_api_quote_panel($panel, $this->user, ['price_product' => $monetary['price'], 'code_product' => 'customvolume',
                    'Volume_constraint' => $volume, 'Service_time' => $days], 'extend', \Faoxima\Api\Runtime\Input::string($this->data, 'discount_code'));
            } catch (InvalidArgumentException $e) {
                \Faoxima\Api\Runtime\Response::badRequest($e->getMessage());
            }
            $priceBeforeReward = (int) $panel['_custom_quote_total'];
            $rewardBase = (float) $panel['_custom_reward_base'];
            $monetary['price'] = $priceBeforeReward;
            $monetary['fx_quote'] = \Faoxima\Orders\Pricing\ExchangePricing::fxQuoteToken($panel, $kinds);
            $monetary['ip_limit'] = $monetary['ip_limit'] ?? 0;
            $monetary['ip_price'] = $monetary['ip_price'] ?? 0;
            $monetary['breakdown'] = $panel['_custom_quote_breakdown'] ?? null;
            $monetary['explanation'] = is_array($panel['_custom_quote_breakdown'] ?? null)
                ? \Faoxima\Orders\Pricing\PriceBreakdown::explain($panel['_custom_quote_breakdown']) : '';
            $monetary['rate_version'] = $panel['_custom_quote_breakdown']['rate_version'] ?? ($monetary['rate_version'] ?? '');
        } else {
            $code = \Faoxima\Api\Runtime\Input::string($this->data, 'product_code');
            if ($code === '') {
                \Faoxima\Api\Runtime\Response::badRequest('product_code or custom is required');
            }
            $product = \Faoxima\Api\Runtime\Db::fetchOne(
                "SELECT * FROM product
                  WHERE (FIND_IN_SET(:loc, Location) > 0 OR Location = '/all') AND code_product = :code
                    AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers'))
                  LIMIT 1",
                [':loc' => $invoice['Service_location'], ':code' => $code, ':agent' => $agent]
            );
            if (!is_array($product) || !$this->productIsAllowedForAgent($product, $agent)) {
                \Faoxima\Api\Runtime\Response::notFound('Product not found');
            }
            $volume = $product['Volume_constraint'];
            $days = $product['Service_time'];
            $product = \Faoxima\Orders\Pricing\ExchangePricing::fxApplyToProduct($product, $panel, $agent);
            $rewardBase = (float) \Faoxima\Orders\Pricing\ExchangePricing::fxFinalizeAmount($product['price_product'], $panel, 'product');
            if ($discountCode !== '') {
                $discount = \Faoxima\Orders\Discounts\DiscountRules::validateSellForCategories(
                    \Faoxima\Api\Runtime\Db::pdo(), $discountCode, 'extend', (string) $product['code_product'],
                    (string) ($panel['code_panel'] ?? ''), \Faoxima\Orders\Catalog\NameCascades::nmProductCategoryList($product), $this->user, false
                );
                if (empty($discount['ok'])) {
                    \Faoxima\Api\Runtime\Response::fail(422, (string) ($discount['reason'] ?? 'کد تخفیف نامعتبر است.'));
                }
                $rewardBase = (float) \Faoxima\Orders\Pricing\ExchangePricing::fxFinalizeAmount(
                    \Faoxima\Orders\Discounts\DiscountRules::applyToPrice($discount['row'], $rewardBase), $panel, 'product'
                );
            }
            $discountedPrice = \Faoxima\Orders\Pricing\ExchangePricing::fxApplyUserDiscount(
                $rewardBase,
                (int) ($this->user['pricediscount'] ?? 0)
            );
            $priceBeforeReward = (int) \Faoxima\Orders\Pricing\ExchangePricing::fxFinalizeAmount(
                (int) round($discountedPrice), $panel, 'product'
            );
        }
        $reward = \Faoxima\Cashback\RenewalReward::amount(\Faoxima\Api\Runtime\Db::pdo(), $this->user, $rewardBase, $priceBeforeReward);

        $managePanel = new ManagePanel();
        $reservationUi = \Faoxima\Services\Renewal\Reservations::rxReservationUiEnabled($panel);
        $snapshot = \Faoxima\Services\Fulfillment\ProviderState::panelSnapshot($managePanel, (string)$panel['name_panel'], (string)$invoice['username'], (string)($panel['type'] ?? ''));
        $usableSnapshot = !empty($snapshot['ok']) && !empty($snapshot['exists']) ? $snapshot : null;
        $selection = null;
        if ($reservationUi) {
            $selection = \Faoxima\Services\Renewal\ReservationCriteria::reservationPanelSelection($panel);
        }

        $preview = \Faoxima\Services\Renewal\ProviderRenewal::renewalPreviewForService(\Faoxima\Api\Runtime\Db::pdo(), $managePanel, $panel, (string)$invoice['username'], $volume, $days, [
            'reservation' => $selection,
            'snapshot' => $snapshot,
            'id_invoice' => (string)$invoice['id_invoice'],
            'stage' => 'api_preview',
        ]);
        $plan = is_array($preview['plan'] ?? null) ? $preview['plan'] : null;

        $reservation = null;
        if ($reservationUi) {
            $check = \Faoxima\Services\Renewal\ReservationCriteria::reservationNormalizeSelection($selection, $usableSnapshot, time());
            if (empty($check['ok'])) {
                \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log('api_preview_selection', (string)$check['reason'], ['panel' => $panel, 'username' => (string)$invoice['username'], 'invoice_id' => (string)$invoice['id_invoice'], 'invoice_status' => $invoice['Status'] ?? null, 'method' => (string)($panel['Methodextend'] ?? ''), 'volume_gb' => $volume, 'days' => $days, 'snapshot' => $snapshot, 'detail' => $check['detail'] ?? null, 'mutation' => 'none']);
            }
            $reservation = [
                'valid' => !empty($check['ok']),
                'error' => empty($check['ok']) ? \Faoxima\Services\Renewal\RenewalText::rxRenewalReasonText((string)$check['reason'], $check) : '',
            ];
        }

        \Faoxima\Api\Runtime\Response::ok([
            'pricing'     => $monetary,
            'payable'     => $priceBeforeReward - $reward,
            'renewal_reward' => $reward,
            'available'   => !empty($preview['ok']) && ($plan !== null || ($preview['mode'] ?? '') !== 'immediate'),
            'blocked'     => !empty($preview['blocked']) || ($reservation !== null && empty($reservation['valid'])),
            'mode'        => (string)($preview['mode'] ?? 'immediate'),
            'reason'      => (string)($preview['reason'] ?? ''),
            'text'        => $reservationUi && empty($preview['blocked']) ? '' : (string)($preview['text'] ?? ''),
            'reservation' => $reservation,
            'plan'        => $plan === null || empty($plan['ok']) ? null : [
                'queued'             => !empty($plan['queued']),
                'policy'             => (string)($plan['policy'] ?? ''),
                'traffic_mode'       => (string)($plan['traffic_mode'] ?? ''),
                'time_mode'          => (string)($plan['time_mode'] ?? ''),
                'reset_usage'        => !empty($plan['reset_usage']),
                'method'             => (string)($plan['label'] ?? ''),
                'current_expire'     => (int)($plan['before_expire'] ?? 0),
                'new_expire'         => isset($plan['expire']) ? (int)$plan['expire'] : null,
                'pending'            => !empty($plan['target_pending']),
                'pending_duration'   => $plan['target_pending_duration'] ?? null,
                'current_data_limit' => (int)($plan['before_data_limit'] ?? 0),
                'used_traffic'       => (int)($plan['before_used_traffic'] ?? 0),
                'current_remaining'  => $plan['before_remaining'] ?? null,
                'purchased_days'     => $plan['purchased_days'] ?? 0,
                'purchased_volume'   => (int)($plan['purchased_volume_bytes'] ?? 0),
                'new_data_limit'     => isset($plan['data_limit']) ? (int)$plan['data_limit'] : null,
                'new_remaining'      => $plan['target_remaining'] ?? null,
                'reactivates'        => !empty($plan['enable']),
            ],
        ]);
    }
}
