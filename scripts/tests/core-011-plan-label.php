<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\PlanLabel;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

// These fixtures characterize existing output from synthetic catalog and invoice rows.
$cases = [
    'fixed: authored name and catalog traffic take precedence' => [
        ['name_product' => ' پلن اقتصادی ', 'Volume_constraint' => '12.50', 'Volume' => '99', 'Service_time' => '30'],
        ['12.5 گیگ', '30 روز'], '12.5 گیگ · 30 روز', 'پیش‌فرض 12.5 گیگ 30 روز', 'پیش‌فرض (پلن اقتصادی)', false,
    ],
    'fixed: null catalog traffic falls back to invoice traffic' => [
        ['Volume_constraint' => null, 'Volume' => '1.235', 'Service_time' => '30'],
        ['1.24 گیگ', '30 روز'], '1.24 گیگ · 30 روز', 'پیش‌فرض 1.24 گیگ 30 روز', 'پیش‌فرض (1.24 گیگ 30 روز)', false,
    ],
    'fixed: empty catalog traffic prevents invoice fallback' => [
        ['Volume_constraint' => '', 'Volume' => '9', 'Service_time' => '30'],
        ['—', '30 روز'], '— · 30 روز', null, null, false,
    ],
    'fixed: zero catalog traffic prevents invoice fallback' => [
        ['Volume_constraint' => '0.00', 'Volume' => '9', 'Service_time' => '30'],
        ['نامحدود', '30 روز'], 'حجم نامحدود · 30 روز', 'پیش‌فرض نامحدود 30 روز', 'پیش‌فرض (نامحدود 30 روز)', false,
    ],
    'fixed: both terms zero' => [
        ['Volume_constraint' => 0, 'Service_time' => '0'],
        ['نامحدود', 'نامحدود'], 'حجم نامحدود · زمان نامحدود', 'پیش‌فرض نامحدود', 'پیش‌فرض (نامحدود)', false,
    ],
    'fixed: explicit zero duration with missing traffic' => [
        ['Service_time' => 0],
        ['—', 'نامحدود'], '— · زمان نامحدود', null, null, false,
    ],
    'fixed: no historical terms or identity' => [
        [],
        ['—', '—'], '— · —', null, null, false,
    ],
    'fixed: negative and malformed terms with an authored name' => [
        ['name_product' => 'پلن قدیمی', 'Volume_constraint' => '-1.5', 'Service_time' => 'later'],
        ['—', '—'], '— · —', null, 'پیش‌فرض (پلن قدیمی)', false,
    ],
    'fixed: nonnumeric row values' => [
        ['Volume' => [], 'Service_time' => false],
        ['—', '—'], '— · —', null, null, false,
    ],
    'fixed: positive quantities can format as zero without being unlimited' => [
        ['Volume_constraint' => '0.004', 'Service_time' => '0.5'],
        ['0 گیگ', '0 روز'], '0 گیگ · 0 روز', 'پیش‌فرض 0 گیگ 0 روز', 'پیش‌فرض (0 گیگ 0 روز)', false,
    ],
    'fixed: explicit MB is trimmed and case-insensitive' => [
        ['Volume' => '250.50', 'Volume_unit' => ' mb ', 'Service_time' => '4'],
        ['250.5 مگ', '4 روز'], '250.5 مگ · 4 روز', 'پیش‌فرض 250.5 مگ 4 روز', 'پیش‌فرض (250.5 مگ 4 روز)', false,
    ],
    'fixed: unrecognized unit uses legacy GB fallback' => [
        ['Volume' => '500', 'Volume_unit' => 'bytes', 'Service_time' => '2'],
        ['500 گیگ', '2 روز'], '500 گیگ · 2 روز', 'پیش‌فرض 500 گیگ 2 روز', 'پیش‌فرض (500 گیگ 2 روز)', false,
    ],
    'custom: current code is trimmed and explicit MB is compacted' => [
        ['code_product' => ' custom_volume ', 'Volume' => '250.5', 'Volume_unit' => 'MB', 'Service_time' => '0'],
        ['250.5 مگ', 'نامحدود'], '250.5 مگ · زمان نامحدود', 'پیش‌فرض 250.5 مگ نامحدود', 'دلخواه (250.5م - زمان نامحدود)', true,
    ],
    'custom: snapshot product marker' => [
        ['pricing_snapshot' => '{"product":"customvolume"}', 'Volume' => '8'],
        ['8 گیگ', '—'], '8 گیگ · —', null, 'دلخواه (8گ - —)', true,
    ],
    'custom: explicit code wins over snapshot and name hints' => [
        ['code_product' => 'fixed-42', 'name_product' => 'سرویس سفارشی', 'pricing_snapshot' => '{"product":"customvolume"}'],
        ['—', '—'], '— · —', null, 'پیش‌فرض (سرویس سفارشی)', false,
    ],
    'custom: malformed JSON still allows the legacy Unicode name hint' => [
        ['name_product' => '⚙️ سرویس دلخواه', 'pricing_snapshot' => '{"product":', 'Volume' => '0', 'Service_time' => '2'],
        ['نامحدود', '2 روز'], 'حجم نامحدود · 2 روز', 'پیش‌فرض نامحدود 2 روز', 'دلخواه (حجم نامحدود - 2ر)', true,
    ],
    'custom: catalog identity suppresses the legacy name hint' => [
        ['name_product' => '🛍 حجم دلخواه', 'pricing_snapshot' => '{"catalog_product_id":42}'],
        ['—', '—'], '— · —', null, 'پیش‌فرض (🛍 حجم دلخواه)', false,
    ],
    'custom: unknown snapshot shape and no legacy name hint' => [
        ['pricing_snapshot' => '"customvolume"'],
        ['—', '—'], '— · —', null, null, false,
    ],
    'custom: explicitly identified with both terms missing' => [
        ['code_product' => 'customvolume'],
        ['—', '—'], '— · —', null, 'دلخواه', true,
    ],
    'trial: exact legacy name supplies hours and MB' => [
        ['name_product' => 'سرویس تست', 'Volume' => '250', 'Service_time' => '4'],
        ['250 مگ', '4 ساعت'], '250 مگ · 4 ساعت', 'پیش‌فرض 250 مگ 4 ساعت', 'تست 250 مگ 4 ساعت', false,
    ],
    'trial: explicit GB overrides the traffic fallback only' => [
        ['name_product' => 'سرویس تست', 'Volume' => '1.5', 'Volume_unit' => 'GB', 'Service_time' => '4'],
        ['1.5 گیگ', '4 ساعت'], '1.5 گیگ · 4 ساعت', 'پیش‌فرض 1.5 گیگ 4 ساعت', 'تست 1.5 گیگ 4 ساعت', false,
    ],
    'trial: display trims the name but term unit matching does not' => [
        ['name_product' => ' سرویس تست ', 'Volume' => '250', 'Service_time' => '4'],
        ['250 گیگ', '4 روز'], '250 گیگ · 4 روز', 'پیش‌فرض 250 گیگ 4 روز', 'تست 250 گیگ 4 روز', false,
    ],
    'trial: missing terms leave a bare label' => [
        ['name_product' => 'سرویس تست', 'Service_time' => '4'],
        ['—', '4 ساعت'], '— · 4 ساعت', null, 'تست', false,
    ],
    'escaped display: Persian, zero-width non-joiner, emoji and ASCII metacharacters' => [
        ['name_product' => "پلن‌ویژه 🌐 <دو> & \"الف\" 'ب'"],
        ['—', '—'], '— · —', null, "پیش‌فرض (پلن‌ویژه 🌐 <دو> & \"الف\" 'ب')", false,
        'پیش‌فرض (پلن‌ویژه 🌐 &lt;دو&gt; &amp; &quot;الف&quot; &#039;ب&#039;)',
    ],
    'escaped display: invalid UTF-8 byte is substituted' => [
        ['name_product' => "پلن\xFF"],
        ['—', '—'], '— · —', null, "پیش‌فرض (پلن\xFF)", false, 'پیش‌فرض (پلن�)',
    ],
];

function expectPlanLabel(mixed $expected, mixed $actual, string $case, string $method): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "%s / %s\nExpected: %s\nActual:   %s",
            $case,
            $method,
            var_export($expected, true),
            var_export($actual, true),
        ));
    }
}

foreach ($cases as $case => $fixture) {
    [$row, $terms, $offer, $generatedName, $display, $isCustom] = $fixture;
    $escaped = $fixture[6] ?? $display ?? '';
    expectPlanLabel($terms, PlanLabel::terms($row), $case, 'terms');
    expectPlanLabel($offer, PlanLabel::offer($row), $case, 'offer');
    expectPlanLabel($generatedName, PlanLabel::generatedProductName($row), $case, 'generatedProductName');
    expectPlanLabel($display, PlanLabel::display($row), $case, 'display');
    expectPlanLabel($escaped, PlanLabel::escapedDisplay($row), $case, 'escapedDisplay');
    expectPlanLabel($isCustom, PlanLabel::isCustom($row), $case, 'isCustom');
}

printf("CORE-011 plan labels passed on PHP %s (%d synthetic rows, 6 checks per row).\n", PHP_VERSION, count($cases));
