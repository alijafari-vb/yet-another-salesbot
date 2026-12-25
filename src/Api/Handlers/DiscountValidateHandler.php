<?php

declare(strict_types=1);

namespace Faoxima\Api\Handlers;

final class DiscountValidateHandler extends \Faoxima\Api\Handlers\BaseHandler
{
    public function handle(): void
    {
        $this->requireMethod('POST');

        $code = \Faoxima\Api\Runtime\Input::string($this->data, 'code');
        if ($code === '') {
            \Faoxima\Api\Runtime\Response::badRequest('code is required');
        }

        $ctxIn = \Faoxima\Api\Runtime\Input::string($this->data, 'context');
        $section = in_array($ctxIn, ['buy', 'extend', 'volume', 'time', 'charge'], true) ? $ctxIn : 'all';

        $username = \Faoxima\Api\Runtime\Input::nullableString($this->data, 'username');
        $codeProduct = \Faoxima\Api\Runtime\Input::string($this->data, 'product_code');
        $codePanel   = \Faoxima\Api\Runtime\Input::string($this->data, 'code_panel');
        $codeCategory = \Faoxima\Api\Runtime\Input::string($this->data, 'category');
        $namePanel = '';

        if ($codePanel !== '') {
            $panelByCode = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'code_panel', $codePanel, 'select');
            if (is_array($panelByCode)) {
                $namePanel = (string)($panelByCode['name_panel'] ?? '');
            }
        }

        if (($codePanel === '' || $codeCategory === '') && $username !== null && $username !== '') {
            $invoice = $this->subscriptionInvoice($username);
            if (is_array($invoice)) {
                if ($codePanel === '') {
                    $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
                    if (is_array($panel)) {
                        $codePanel = (string)($panel['code_panel'] ?? '');
                        $namePanel = (string)($invoice['Service_location'] ?? '');
                    }
                }
                if ($codeCategory === '') {
                    $sourceProduct = \Faoxima\Api\Runtime\Db::fetchOne(
                        "SELECT category FROM product WHERE name_product = :n AND (FIND_IN_SET(:loc, Location) > 0 OR Location = '/all') AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers')) LIMIT 1",
                        [':n' => (string)($invoice['name_product'] ?? ''), ':loc' => (string)($invoice['Service_location'] ?? ''), ':agent' => (string)($this->user['agent'] ?? 'f')]
                    );
                    if (is_array($sourceProduct)) {
                        $codeCategory = (string)($sourceProduct['category'] ?? '');
                    }
                }
            }
        }

        if ($codeCategory === '' && $codeProduct !== '') {
            $productRow = \Faoxima\Api\Runtime\Db::fetchOne(
                "SELECT category FROM product WHERE code_product = :cp AND (FIND_IN_SET(:loc, Location) > 0 OR Location = '/all') AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers')) LIMIT 1",
                [':cp' => $codeProduct, ':loc' => $namePanel, ':agent' => (string)($this->user['agent'] ?? 'f')]
            );
            if (is_array($productRow)) {
                $codeCategory = (string)($productRow['category'] ?? '');
            }
        }

        $codeCategories = array_values(array_filter(array_map('trim', explode(',', $codeCategory)), function ($v) {
            return $v !== '';
        }));
        $result = \Faoxima\Orders\Discounts\DiscountRules::validateSellForCategories(\Faoxima\Api\Runtime\Db::pdo(), $code, $section, $codeProduct, $codePanel, $codeCategories, $this->user, false);
        if (empty($result['ok'])) {
            \Faoxima\Api\Runtime\Response::fail(422, (string)($result['reason'] ?? '❌ کد تخفیف نامعتبر است.'));
        }

        $row = $result['row'];
        $base = \Faoxima\Api\Runtime\Input::int($this->data, 'base_price', 0);
        $level = min(100, max(0, (int) ($this->user['pricediscount'] ?? 0)));
        $discounts = [[
            'source' => 'code',
            'label' => (string) ($result['label'] ?? 'کد تخفیف'),
            'type' => (string) ($result['value_type'] ?? 'percent'),
            'value' => (float) ($result['value'] ?? 0),
        ]];
        if (!in_array($section, ['time', 'volume', 'charge'], true) && $level > 0) {
            $discounts[] = ['source' => 'level', 'label' => 'تخفیف سطح ' . $level . '٪', 'type' => 'percent', 'value' => $level];
        }
        $applied = $base > 0 ? \Faoxima\Orders\Pricing\PriceBreakdown::applyDiscounts($base, $discounts) : null;
        $finalPrice = $applied !== null ? (int) round($applied['final']) : null;
        $stackedPrice = $finalPrice;
        if ($base > 0 && !in_array($section, ['time', 'volume', 'charge'], true)) {
            $withLevel = \Faoxima\Orders\Pricing\PriceBreakdown::applyDiscounts($base, [
                $discounts[0],
                ['source' => 'level', 'label' => 'تخفیف سطح ' . $level . '٪', 'type' => 'percent', 'value' => $level],
            ]);
            $stackedPrice = (int) round($withLevel['final']);
        }

        if ($finalPrice !== null && in_array($section, ['time', 'volume'], true) && isset($invoice)) {
            $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
            if (is_array($panel)) {
                $finalPrice = \Faoxima\Orders\Pricing\ExchangePricing::fxFinalizeAmount($finalPrice, $panel, 'extra_' . $section);
                $finalPrice = \Faoxima\Services\Subscriptions\ExtraPurchase::finalPrice(
                    (float) $finalPrice, $panel, $section, (int) ($this->user['pricediscount'] ?? 0)
                );
            }
        }

        if ($section === 'charge') {
            $message = $base > 0
                ? "🤩 کد معتبر است؛ به‌جای " . number_format($base) . " تومان مبلغ " . number_format((int)$finalPrice) . " تومان پرداخت می‌کنید و همان " . number_format($base) . " تومان به کیف پول شما اضافه می‌شود."
                : "🤩 کد تخفیف شارژ معتبر است ({$result['label']}).";
            \Faoxima\Api\Runtime\Response::ok([
                'code'           => (string)$result['code'],
                'value_type'     => (string)$result['value_type'],
                'label'          => (string)$result['label'],
                'credit_amount'  => $base > 0 ? $base : null,
                'gateway_amount' => $finalPrice,
                'message'        => $message,
            ]);
        }

        $breakdown = null;
        if ($base > 0 && $applied !== null) {
            $breakdown = [
                'base' => $base,
                'discounts' => $applied['discounts'],
                'total_discount' => $applied['total_discount'],
                'final_code' => $finalPrice,
                'final_stacked' => $stackedPrice,
                'discount_order' => array_column($applied['discounts'], 'source'),
                'level_discount_percent' => $level,
            ];
        }
        \Faoxima\Api\Runtime\Response::ok([
            'code'        => (string)$result['code'],
            'value_type'  => (string)$result['value_type'],
            'label'       => (string)$result['label'],
            'base_price'  => $base > 0 ? $base : null,
            'final_price' => $finalPrice,
            'stacked_final_price' => $stackedPrice,
            'level_discount_percent' => $level,
            'breakdown'   => $breakdown,
            'explanation' => $breakdown !== null ? \Faoxima\Orders\Pricing\PriceBreakdown::explain([
                'base' => $base, 'volume' => ['quantity' => 0, 'unit' => 0, 'amount' => 0],
                'time' => ['quantity' => 0, 'unit' => 0, 'amount' => 0],
                'ip' => ['quantity' => 0, 'unit' => 0, 'amount' => 0],
                'subtotal' => $base, 'subtotal_before_currency' => $base,
                'currency' => ['enabled' => false, 'version' => '', 'adjustment' => 0, 'multiplier' => 1],
                'discounts' => $applied['discounts'], 'total_discount' => $applied['total_discount'],
                'final' => $finalPrice,
            ]) : '',
            'message'     => "🤩 کد تخفیف معتبر است؛ تخفیف {$result['label']} اعمال می‌شود.",
        ]);
    }
}
