<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\ReportViewContext;
use Faoxima\Admin\Reporting\WalletAccountingReport;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;

header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Referrer-Policy: no-referrer');

require_once dirname(__DIR__) . '/jdf.php';

// These independent read models have different scopes and units.
try {
    $manual = ManualSalesPeople::reconcile($pdo);
} catch (PDOException) {
    $manual = null;
}
$window = PanelReport::filters(['tab' => 'wallet_accounting', 'period' => '30']);
$wallet = WalletAccountingReport::load($pdo, $window['from'], $window['to']);
$walletSummary = $wallet['summary'];

$manualState = match (true) {
    $manual === null => 'unavailable',
    $manual['ledger']['orders'] === 0 => 'empty',
    default => 'available',
};
$walletState = $wallet['state'] === 'available' && $walletSummary['row_count'] === 0 ? 'empty' : $wallet['state'];

$reviewLinks = [
    'unassigned' => 'بدون بدهکار ثبت‌شده',
    'orphan' => 'مرجع ناموجود',
    'conflict' => 'انتساب متعارض',
    'retired' => 'سفارش بازنشسته',
    'uncertain' => 'تحویل نامشخص',
    'failed' => 'تحویل ناموفق',
    'missing' => 'انتساب بدون مرجع سفارش',
];
$reviewCounts = $manual === null ? [] : array_filter(
    $manual['evidence'] + ['missing' => $manual['missing_order_bindings']],
    static fn (int $count, string $kind): bool => $count > 0 && isset($reviewLinks[$kind]),
    ARRAY_FILTER_USE_BOTH,
);
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$format = static fn (int|string $value): string => $escape(ReportViewContext::walletAmount((string) $value));
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>نمای مالی مدیریت | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script defer src="js/theme.js?v=contrast1"></script>
    <style>
        .commercial { margin-inline: auto; max-inline-size: 1120px; padding: clamp(12px, 3vw, 36px); }
        .commercial .aw-card { display: grid; align-content: start; gap: .85rem; }
        .commercial .aw-card__head { margin: 0; align-items: start; flex-wrap: wrap; }
        .commercial .aw-report-grid { align-items: stretch; }
        .commercial .aw-cohorts__metrics { grid-template-columns: repeat(auto-fit, minmax(min(100%, 140px), 1fr)); }
        .commercial dd { overflow-wrap: anywhere; }
        .commercial dd small { font-size: .73em; font-weight: normal; }
    </style>
</head>
<body>
<main id="main-content" class="aw commercial">
    <nav aria-label="بازگشت به گزارش‌ها"><a class="btn btn-outline" href="reports.php">بازگشت به گزارش‌ها</a></nav>
    <header class="aw-hero">
        <div class="aw-hero__identity">
            <span class="aw-hero__mark" aria-hidden="true"><?= Icons::icon('wallet') ?></span>
            <div>
                <h1>نمای مالی مدیریت</h1>
                <p>ماندهٔ فروش دستی، گردش ثبت‌شدهٔ کیف پول و مسیر رسیدگی به اختلاف‌ها</p>
            </div>
        </div>
        <div class="aw-filter__actions" role="group" aria-label="پوستهٔ نمایش">
            <button type="button" class="btn btn-outline" data-app-theme="light" aria-pressed="false">روشن</button>
            <button type="button" class="btn btn-outline" data-app-theme="dark" aria-pressed="true">تاریک</button>
        </div>
    </header>

    <div class="aw-report-grid">
        <section class="aw-card" aria-labelledby="receivables-title" data-manual-state="<?= $manualState ?>">
            <header class="aw-card__head">
                <div><h2 id="receivables-title">مطالبات فروش دستی</h2><p>کل دفتر فروش دستی تا زمان مشاهده، به تومان</p></div>
            </header>
            <?php if ($manualState === 'unavailable'): ?>
                <p class="aw-notice" role="status">دفتر فروش دستی در دسترس نیست. مانده قابل تأیید نیست.</p>
            <?php elseif ($manualState === 'empty'): ?>
                <p class="aw-notice" role="status">در دفتر فروش دستی سفارش تحویل‌شده یا بایگانی‌شده‌ای ثبت نشده است.</p>
            <?php else: ?>
                <dl class="aw-cohorts__metrics">
                    <div><dt>ماندهٔ فعال</dt><dd><bdi dir="ltr" data-metric="active-outstanding"><?= $format($manual['active']['outstanding']) ?></bdi> <small>تومان</small></dd></div>
                    <div><dt>ماندهٔ دفتر کامل با بایگانی</dt><dd><bdi dir="ltr" data-metric="retained-outstanding"><?= $format($manual['ledger']['outstanding']) ?></bdi> <small>تومان</small></dd></div>
                    <div><dt>سهم بدون انتساب معتبر از ماندهٔ دفتر کامل</dt><dd><bdi dir="ltr" data-metric="unassigned-outstanding"><?= $format($manual['ledger_unassigned']['outstanding']) ?></bdi> <small>تومان</small></dd></div>
                </dl>
                <p class="aw-note">ماندهٔ فعال در ماندهٔ دفتر کامل هم منظور شده است.</p>
            <?php endif; ?>
            <nav class="aw-tabs" aria-label="جزئیات مطالبات">
                <a href="manual_sales_people.php?ledger=retained&amp;status=debtor">پروندهٔ بدهکاران و سابقه</a>
                <a href="manual_sales.php?tab=orders">سفارش‌های فروش دستی</a>
                <a href="reports.php?tab=manual_sales&amp;manual_view=collected">رسیدها و وصولی فروش دستی</a>
            </nav>
        </section>

        <section class="aw-card" aria-labelledby="wallet-title" data-wallet-state="<?= $walletState ?>">
            <header class="aw-card__head">
                <div><h2 id="wallet-title">گردش ثبت‌شدهٔ کیف پول</h2>
                    <p>۳۰ روز تقویمی به وقت تهران تا <time datetime="<?= $escape(gmdate('Y-m-d\TH:i:s\Z', $wallet['until'])) ?>"><bdi><?= $escape(jdate('Y/m/d H:i', $wallet['until'])) ?></bdi></time>، به واحد ثبت‌شدهٔ کیف پول</p>
                </div>
            </header>
            <?php if ($walletState === 'unavailable'): ?>
                <p class="aw-notice" role="status">خواندن شواهد کیف پول ممکن نشد. مبلغی قابل تأیید نیست.</p>
            <?php elseif ($walletState === 'empty'): ?>
                <p class="aw-notice" role="status">در این بازه گردش کیف پول ثبت نشده است.</p>
            <?php else: ?>
                <?php if ($walletState === 'partial'): ?>
                    <p class="aw-notice" role="status">شواهد ناقص است. جمع فقط از ردیف‌های دارای مبلغ و جهت معتبر محاسبه شده است.</p>
                <?php endif; ?>
                <dl class="aw-cohorts__metrics">
                    <div><dt>گردش افزایشی</dt><dd><bdi dir="ltr" data-metric="wallet-credit"><?= $format($walletSummary['credit']) ?></bdi></dd></div>
                    <div><dt>گردش کاهشی</dt><dd><bdi dir="ltr" data-metric="wallet-debit"><?= $format($walletSummary['debit']) ?></bdi></dd></div>
                    <div><dt>خالص گردش</dt><dd><bdi dir="ltr" data-metric="wallet-net"><?= $format($walletSummary['net']) ?></bdi></dd></div>
                </dl>
            <?php endif; ?>
            <p class="aw-note">برای تطبیق یک تراکنش، ابتدا سابقهٔ پرداخت را باز کنید و سپس گردش کیف پول همان کاربر را در پرونده‌اش بررسی کنید.</p>
            <nav class="aw-tabs" aria-label="جزئیات پرداخت و کیف پول">
                <a href="payment.php">آرشیو پرداخت‌ها</a>
                <a href="reports.php?tab=wallet_accounting&amp;period=30">گزارش شواهد کیف پول</a>
            </nav>
        </section>

        <section class="aw-card" aria-labelledby="review-title">
            <header class="aw-card__head"><h2 id="review-title">موارد نیازمند رسیدگی</h2></header>
            <?php if ($manual === null): ?>
                <p class="aw-notice" role="status">وضعیت موارد فروش دستی نامشخص است.</p>
            <?php elseif ($reviewCounts === [] && $manual['missing_subscription_bindings'] === 0): ?>
                <p class="aw-note" role="status">موردی از فروش دستی برای بازبینی در دفتر ثبت نشده است.</p>
            <?php else: ?>
                <?php if ($reviewCounts !== []): ?>
                    <nav class="aw-tabs" aria-label="موارد فروش دستی">
                        <?php foreach ($reviewCounts as $kind => $count): ?>
                            <a href="manual_sales_people.php?review=<?= $kind ?>"><?= $reviewLinks[$kind] ?> <bdi><?= $format($count) ?></bdi></a>
                        <?php endforeach; ?>
                    </nav>
                <?php endif; ?>
                <?php if ($manual['missing_subscription_bindings'] > 0): ?>
                    <p class="aw-note">اتصال بدون مرجع اشتراک در <a class="text-link" href="manual_sales_people.php#evidence-title">گزارش انتساب</a> <bdi><?= $format($manual['missing_subscription_bindings']) ?></bdi></p>
                <?php endif; ?>
            <?php endif; ?>
            <a class="text-link" href="payment.php?delivery=open">پرداخت‌های در انتظار بررسی تحویل</a>
        </section>

        <section class="aw-card" aria-labelledby="decisions-title">
            <header class="aw-card__head"><h2 id="decisions-title">استرداد و بررسی هزینه</h2></header>
            <p class="aw-note">پروندهٔ استرداد از صف درخواست‌ها باز می‌شود. در صفحهٔ محصولات می‌توانید سناریوی هزینه و قیمت را با ارقام ورودی خود بررسی کنید.</p>
            <nav class="aw-tabs" aria-label="استرداد و پیش‌نمایش هزینه">
                <a href="cancelService.php?type=refund">درخواست‌های استرداد اشتراک</a>
                <a href="cancelService.php?type=national">درخواست‌های استرداد شبکهٔ ملی</a>
                <a href="product.php">محاسبهٔ سناریوی هزینه و قیمت</a>
            </nav>
        </section>
    </div>
</main>
</body>
</html>
