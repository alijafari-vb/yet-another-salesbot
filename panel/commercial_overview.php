<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\CommercialReconciliationReport;
use Faoxima\Admin\Reporting\CommercialStockReport;
use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\ReportViewContext;
use Faoxima\Admin\Reporting\WalletAccountingReport;
use Faoxima\Admin\Web\Pages\UserProfile;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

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

/** Prove the exact owner/reference pair before composing separate evidence sources. */
function commercialOrderReview(PDO $pdo, array $query): array
{
    $keys = ['owner' => 200, 'checkout' => 32, 'invoice' => 200];
    if (array_intersect_key($query, $keys) === []) {
        return ['state' => ($query['review'] ?? null) === 'order' ? 'select' : 'idle'];
    }
    $references = [];
    foreach ($keys as $key => $limit) {
        $value = $query[$key] ?? '';
        if (!is_string($value)) {
            return ['state' => 'invalid'];
        }
        if ($value !== '') {
            try {
                CommercialReconciliationReport::validateReference($value, $limit);
            } catch (InvalidArgumentException) {
                return ['state' => 'invalid'];
            }
            $references[$key] = $value;
        }
    }
    $owner = $references['owner'] ?? null;
    $checkoutId = $references['checkout'] ?? null;
    $invoice = $references['invoice'] ?? null;
    if ($owner === null || ($checkoutId === null && $invoice === null)) {
        return ['state' => 'invalid'];
    }

    // The order models may reread the same checkout and wallet. Keep all evidence in one read-only snapshot.
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION READ ONLY');
        try {
            if ($checkoutId === null) {
                $stock = CommercialStockReport::invoice($pdo, $owner, $invoice);
                return $stock['state'] === 'available'
                    ? ['state' => 'available', 'owner' => $owner, 'invoice' => $invoice, 'checkout' => null, 'wallet' => null, 'stock' => $stock]
                    : ['state' => $stock['state'] === 'unavailable' ? 'unavailable' : 'absent'];
            }
            // This read proves the owner and checkout and returns the bounded wallet page in the same context.
            $wallet = CommercialReconciliationReport::wallet($pdo, $owner, limit: 20, checkout: $checkoutId);
            $checkout = $wallet['checkout'];
            if ($checkout === null || ($invoice !== null && $checkout['invoice_id'] !== $invoice)) {
                return ['state' => $checkout === null && $wallet['state'] === 'unavailable' ? 'unavailable' : 'absent'];
            }
            $invoice = $checkout['invoice_id'];
            $stock = $invoice === null ? null : CommercialStockReport::invoice($pdo, $owner, $invoice, $checkoutId);
            return ['state' => 'available', 'owner' => $owner, 'invoice' => $invoice, 'checkout' => $checkout, 'wallet' => $wallet, 'stock' => $stock];
        } finally {
            $pdo->rollBack();
        }
    } catch (PDOException) {
        return ['state' => 'unavailable'];
    } catch (InvalidArgumentException) {
        return ['state' => 'absent'];
    }
}

$orderReview = commercialOrderReview($pdo, $_GET);
$orderState = $orderReview['state'];
$orderErrors = ['invalid' => 400, 'absent' => 404, 'unavailable' => 503];
if (isset($orderErrors[$orderState])) {
    http_response_code($orderErrors[$orderState]);
}
$orderCheckout = $orderReview['checkout'] ?? null;
$orderWallet = $orderReview['wallet'] ?? null;
$orderStock = $orderReview['stock'] ?? null;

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
$toman = static function (?string $value) use ($format, $escape): string {
    if ($value === null) {
        return 'نامشخص';
    }
    $parts = explode('.', $value, 2);
    $amount = $format($parts[0]);
    if (isset($parts[1])) {
        $amount .= '٫' . $escape(Pagination::fx_persian_num($parts[1]));
    }
    return '<bdi dir="ltr">' . $amount . '</bdi> <small>تومان</small>';
};
$paymentLabels = [
    'verified' => 'پرداخت بیرونی با مبلغ ثبت‌شدهٔ سفارش تطبیق دارد.',
    'not_applicable' => 'سهم بیرونی این checkout صفر است و پرداخت بیرونی ندارد.',
    'unresolved' => 'مرجع پرداخت و گزارش ثبت‌شده به‌طور قطعی به هم متصل نیستند.',
    'conflict' => 'مبلغ یا پیوند پرداخت با checkout هم‌خوان نیست.',
    'unverified' => 'پرداخت بیرونی هنوز قابل تأیید نیست.',
];
$stockLabels = [
    'reserved' => 'رزرو ثبت‌شده', 'delivered' => 'تحویل ثبت‌شده', 'held' => 'در انتظار تعیین تکلیف',
    'known_empty' => 'نبود موجودی و بازپرداخت ثبت‌شده تأیید شد', 'unresolved' => 'شواهد انبار نیازمند بررسی است',
    'conflict' => 'شواهد انبار با سفارش هم‌خوان نیست', 'unverified' => 'وضعیت انبار قابل تأیید نیست',
];
$refundLabels = [
    'verified' => 'بازپرداخت ثبت‌شده با پرداخت همان سفارش تطبیق دارد.',
    'conflict' => 'شواهد بازپرداخت با ثبت پرداخت یا کیف پول هم‌خوان نیست.',
    'unavailable' => 'منبع شواهد بازپرداخت در دسترس نیست.',
];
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
        .commercial :is(input, .order-reference) { overflow-wrap: anywhere; }
        .commercial #order-result:focus { outline: 2px solid var(--accent-ink); outline-offset: 3px; }
        .commercial .order-movements { margin: 0; padding-inline-start: 1.4rem; overflow-wrap: anywhere; }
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

    <section class="aw-card" aria-labelledby="order-review-title" data-order-review="<?= $orderState ?>">
        <header class="aw-card__head">
            <div><h2 id="order-review-title">بازبینی مالی سفارش</h2>
                <p id="order-hint"><?php if ($orderState === 'idle'): ?>تعهد، پرداخت، کیف پول و انبار را برای یک سفارش بررسی کنید.
                    <?php else: ?>شناسهٔ دقیق مالک و دست‌کم یکی از شناسه‌های checkout یا فاکتور را وارد کنید. اگر هر دو را وارد می‌کنید، باید به یک سفارش تعلق داشته باشند.<?php endif; ?>
                </p>
            </div>
        </header>
        <?php if ($orderState === 'idle'): ?>
            <div><a class="btn btn-outline" href="commercial_overview.php?review=order">ورود شناسه‌های سفارش</a></div>
        <?php else: ?>
        <form class="aw-filter" action="commercial_overview.php#order-result" method="get" aria-describedby="order-hint">
            <label>شناسهٔ مالک<input required name="owner" maxlength="200" dir="ltr" autocomplete="off"<?= $orderState === 'select' ? ' autofocus' : '' ?> value="<?= $escape($orderReview['owner'] ?? '') ?>"></label>
            <label>شناسهٔ checkout<input name="checkout" maxlength="32" dir="ltr" autocomplete="off" value="<?= $escape($orderCheckout['checkout_id'] ?? '') ?>"></label>
            <label>شناسهٔ فاکتور<input name="invoice" maxlength="200" dir="ltr" autocomplete="off" value="<?= $escape($orderReview['invoice'] ?? '') ?>"></label>
            <button type="submit" class="btn btn-primary">نمایش شواهد سفارش</button>
        </form>
        <?php endif; ?>
        <?php if (!in_array($orderState, ['idle', 'select'], true)): ?>
            <div id="order-result" tabindex="-1" autofocus>
                <?php if ($orderState !== 'available'): ?>
                    <p class="aw-notice" role="status"><?= match ($orderState) {
                        'invalid' => 'شناسه‌ها کامل یا معتبر نیستند. شناسه‌های دقیق را دوباره وارد کنید.',
                        'unavailable' => 'خواندن شواهد سفارش ممکن نشد. دوباره تلاش کنید.',
                        default => 'سفارشی با این ترکیب شناسه‌ها تأیید نشد.',
                    } ?></p>
                <?php else: ?>
                    <p class="order-reference aw-note">مالک <bdi dir="ltr"><?= $escape($orderReview['owner']) ?></bdi>
                        <?php if ($orderReview['invoice'] !== null): ?> · فاکتور <bdi dir="ltr"><?= $escape($orderReview['invoice']) ?></bdi>
                        <?php elseif ($orderCheckout !== null): ?> · فاکتور مرتبط قابل تأیید نیست<?php endif; ?>
                    </p>
                    <div class="aw-report-grid">
                        <section class="aw-card" aria-labelledby="order-obligation-title">
                            <h3 id="order-obligation-title">تعهد ثبت‌شده و سهم‌های پیش‌بینی‌شده</h3>
                            <?php if ($orderCheckout === null): ?>
                                <p class="aw-note">برای مشاهدهٔ تعهد و سهم‌های پرداخت، شناسهٔ checkout همین فاکتور را وارد کنید.</p>
                            <?php else: ?>
                                <dl class="aw-cohorts__metrics">
                                    <div><dt>تعهد قابل انتساب</dt><dd data-order-commitment><?= $toman($orderCheckout['commitment']) ?></dd></div>
                                    <div><dt>سهم پیش‌بینی‌شدهٔ کیف پول</dt><dd><?= $toman($orderCheckout['planned_wallet']) ?></dd></div>
                                    <div><dt>سهم پیش‌بینی‌شدهٔ پرداخت بیرونی</dt><dd><?= $toman($orderCheckout['planned_external']) ?></dd></div>
                                </dl>
                                <?php if (!$orderCheckout['funding_matches']): ?><p class="aw-notice">سهم‌های ثبت‌شده با مبلغ checkout هم‌خوان نیستند.</p><?php endif; ?>
                            <?php endif; ?>
                        </section>
                        <section class="aw-card" aria-labelledby="order-payment-title">
                            <h3 id="order-payment-title">پرداخت بیرونی مشاهده‌شده</h3>
                            <?php if ($orderCheckout === null): ?>
                                <p class="aw-note">تطبیق پرداخت بیرونی به شناسهٔ checkout نیاز دارد.</p>
                            <?php else: $payment = $orderCheckout['payment']; ?>
                                <p class="aw-note" data-order-payment="<?= $payment['state'] ?>"><?= $paymentLabels[$payment['state']] ?></p>
                                <?php if ($payment['recorded_amount'] !== null): ?>
                                    <p data-order-external>مبلغ ثبت‌شده در گزارش پرداخت <?= $toman($payment['recorded_amount']) ?></p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </section>
                        <section class="aw-card" aria-labelledby="order-wallet-title">
                            <h3 id="order-wallet-title">گردش ثبت‌شدهٔ کیف پول همین checkout</h3>
                            <?php if ($orderWallet === null): ?>
                                <p class="aw-note">گردش منتسب پس از تعیین checkout نمایش داده می‌شود.</p>
                            <?php elseif ($orderWallet['state'] !== 'available'): ?>
                                <p class="aw-notice" data-order-wallet="unavailable">منبع گردش کیف پول در دسترس نیست.</p>
                            <?php elseif ($orderWallet['rows'] === []): ?>
                                <p class="aw-note" data-order-wallet="empty">ردیف قابل انتساب در گردش کیف پول پیدا نشد.</p>
                            <?php else: ?>
                                <dl class="aw-cohorts__metrics" data-order-wallet="available">
                                    <div><dt>برداشت از ردیف‌های نمایش‌داده‌شده</dt><dd data-order-debit><?= $toman($orderWallet['page_totals']['wallet_debit']) ?></dd></div>
                                    <div><dt>اعتبار از ردیف‌های نمایش‌داده‌شده</dt><dd data-order-credit><?= $toman($orderWallet['page_totals']['wallet_credit']) ?></dd></div>
                                </dl>
                                <?php if ($orderWallet['page_totals']['unresolved'] > 0): ?>
                                    <p class="aw-notice">ردیف‌های فاقد مبلغ یا جهت معتبر در جمع وارد نشده‌اند.</p>
                                <?php endif; ?>
                                <ul class="order-movements" aria-label="ردیف‌های کیف پول این سفارش">
                                    <?php foreach ($orderWallet['rows'] as $movement): ?>
                                        <li><?= match ($movement['direction']) {
                                            'debit' => 'برداشت', 'credit' => 'اعتبار', default => 'جهت نامشخص',
                                        } ?> · <?= WalletAccountingReport::categoryLabel($movement['category']) ?> · <?= $toman($movement['amount']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if ($orderWallet['more']): ?>
                                    <p class="aw-note">۲۰ ردیف اول نمایش داده شده‌اند. <a class="text-link" href="<?= $escape(UserProfile::url($orderReview['owner'], [], 'wallet', '#activity-history')) ?>">گردش کامل در پروندهٔ مالک</a></p>
                                <?php endif; ?>
                            <?php endif; ?>
                        </section>
                        <section class="aw-card" aria-labelledby="order-stock-title">
                            <h3 id="order-stock-title">انبار و شواهد بازپرداخت</h3>
                            <?php if ($orderStock === null): ?>
                                <p class="aw-note">بدون فاکتور تأییدشده، شواهد انبار و بازپرداخت قابل انتساب نیست.</p>
                            <?php elseif ($orderStock['state'] !== 'available'): ?>
                                <p class="aw-notice">شواهد انبار برای این فاکتور در دسترس نیست.</p>
                            <?php else: $refund = $orderStock['refund']; ?>
                                <p data-order-stock="<?= $orderStock['stock_state'] ?>"><?= $stockLabels[$orderStock['stock_state']] ?></p>
                                <p class="aw-note"><?= $orderStock['release_state'] === 'recorded' ? 'آزادسازی منتسب به این فاکتور ثبت شده است.' : 'آزادسازی منتسب به این فاکتور قابل تأیید نیست.' ?></p>
                                <p data-order-refund="<?= $refund['state'] ?>"><?= $refundLabels[$refund['state']] ?? 'شواهد بازپرداخت منطبق پیدا نشد.' ?>
                                    <?php if ($refund['state'] === 'verified'): ?>
                                        <span data-order-refund-amount><?= $toman($refund['amount']) ?></span>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                        </section>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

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
