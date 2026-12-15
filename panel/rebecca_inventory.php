<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\RebeccaClaimReview;
use Faoxima\Admin\Reporting\RebeccaInventory;
use Faoxima\Admin\Reporting\RebeccaInventoryAdoption;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Services\Panels\Drivers\Rebecca;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$url = static fn (array $params): string => 'rebecca_inventory.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
$filter = $_GET['filter'] ?? 'all';
$panel = $_GET['panel'] ?? '';
$page = $_GET['p'] ?? '0';
$view = $_GET['view'] ?? 'inventory';
$source = $_GET['source'] ?? 'manual';
$accountId = $_GET['account'] ?? '';
$claimId = $_GET['claim_id'] ?? '';
$reference = $_GET['reference'] ?? '';
$reviewKey = $_GET['review'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$errors = [
    'panel_unavailable' => 'پیکربندی یکتای این موقعیت در دسترس نیست.',
    'provider_unavailable' => 'خواندن فهرست از ربکا ممکن نشد یا پاسخ قابل تأیید نبود.',
    'local_evidence_limit' => 'تعداد رکوردهای محلی مرتبط از حد این بررسی بیشتر است.',
    'stale_selection' => 'نام حساب از زمان نمایش فهرست تغییر کرده است. فهرست را دوباره بخوانید.',
    'invalid_id' => 'شناسهٔ حساب معتبر نیست.',
    'account_missing' => 'این شناسه در موقعیت انتخاب‌شدهٔ ربکا یافت نشد.',
];
$noWrite = 'ثبت بدون هزینه در این موقعیت در دسترس نیست. جدایی این حساب از مسیرهای ثبت قدیمی ربات قابل اثبات نیست.';
$statusText = ['active' => 'فعال', 'disabled' => 'غیرفعال', 'expired' => 'منقضی', 'limited' => 'محدود', 'on_hold' => 'آماده‌به‌کار', 'deleted' => 'حذف‌شده'];
$claimEvidence = [
    'verified' => 'تطبیق با ثبت محلی',
    'unresolved' => 'نتیجهٔ هویت نامشخص',
    'owner_absent' => 'مرجع محلی ثبت‌شده یافت نشد',
    'mismatch' => 'مغایرت هویت یا مرجع',
    'local_limit' => 'تعداد شواهد محلی از حد بررسی بیشتر است',
    'scope_mismatch' => 'مرجع با موقعیت انتخاب‌شده منطبق نیست',
    'retired' => 'سابقهٔ بازنشسته',
    'historical' => 'سابقهٔ قدیمی بدون ثبت هویت قابل تطبیق',
];
$effectState = [
    'observed' => 'ثبت‌شده در دادهٔ محلی', 'absent' => 'رکورد منطبق یافت نشد',
    'unverified' => 'شواهد ناکافی یا در دسترس نیست', 'conflict' => 'شواهد متعارض',
    'retired' => 'سابقهٔ بازنشسته', 'pending' => 'تعیین تکلیف نشده',
    'failed' => 'نتیجهٔ ناموفق ثبت شده', 'received' => 'دریافت ثبت‌شده', 'reversed' => 'دریافت ابطال‌شده',
];
$effectLabel = [
    'manual_payment' => 'ثبت دریافت و ابطال در دفتر دستی', 'manual_order' => 'سفارش‌های باز دفتر دستی',
    'order_renewal' => 'تمدید همین سفارش', 'renewal' => 'تمدیدهای باز اشتراک', 'rename' => 'تغییر نام اشتراک',
    'queue' => 'تمدیدهای باز در صف ربات', 'payment' => 'اعمال پرداخت‌های باز ربات', 'refund' => 'درخواست‌های باز بازپرداخت',
    'paid_renewal' => 'اعمال ثبت‌شدهٔ پرداخت تمدید',
    'service' => 'عملیات باز خدمات ربات', 'archive' => 'بایگانی سرویس', 'cleanup' => 'پاک‌سازی خودکار',
];
$manualKind = ['sale' => 'فروش', 'renew' => 'تمدید', 'debt' => 'ثبت بدهی'];
$schemaLabel = ['ready' => 'در دسترس', 'absent' => 'نصب نشده', 'incompatible' => 'ساختار ناسازگار', 'partial' => 'ساختار ناقص'];
$orderPhase = [
    'delivered' => 'تحویل‌شده', 'deleted' => 'حذف‌شده', 'removebyadmin' => 'حذف‌شده به‌دست مدیر',
    'processing' => 'در حال پردازش', 'cancelled' => 'لغوشده',
] + $statusText;
$error = null;
$retry = false;
$result = $preview = $detail = $local = $claims = null;
$missing = false;
$panels = [];
$pageLimit = intdiv(Rebecca::INVENTORY_MAX_OFFSET, Rebecca::INVENTORY_PAGE_SIZE);
$statuses = match ($view) {
    'local' => RebeccaInventory::LOCAL_STATES,
    'claims' => RebeccaClaimReview::STATES,
    default => RebeccaInventory::CLASSIFICATIONS,
};
$valid = in_array($view, ['inventory', 'local', 'claims'], true) && in_array($source, ['manual', 'invoice'], true)
    && is_string($filter) && ($filter === 'all' || isset($statuses[$filter]))
    && is_string($panel) && ($panel === '' || Rebecca::validInventoryPanelCode($panel))
    && is_string($accountId) && ($accountId === '' || ($panel !== '' && Rebecca::canonicalUserId($accountId) === $accountId))
    && is_string($claimId) && is_string($reference)
    && ($claimId === '' || ($view === 'claims' && $panel !== '' && $accountId === '' && Rebecca::canonicalUserId($claimId) === $claimId))
    && ($reference === '' || ($view === 'claims' && $panel !== '' && $claimId === '' && $accountId === ''
        && RebeccaInventory::reviewReference($reference) && ($source !== 'manual' || preg_match('/\A[0-9a-f]{16}\z/', $reference) === 1)))
    && is_string($page) && preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/', $page) && (int) $page <= $pageLimit
    && is_string($reviewKey) && ($reviewKey === '' || preg_match('/\A[0-9a-f]{32}\z/', $reviewKey));
if ($isPost) Csrf::fx_csrf_guard();
if (!$valid) {
    $panel = '';
    $filter = 'all';
    $page = 0;
    $view = 'inventory';
    $source = 'manual';
    $claimId = $reference = '';
    $error = 'موقعیت، فیلتر یا شمارهٔ صفحه معتبر نیست.';
    http_response_code(422);
} else {
    $page = (int) $page;
    try {
        if ($isPost) {
            $action = $_POST['_action'] ?? null;
            $id = $_POST['id'] ?? null;
            $username = $_POST['username'] ?? null;
            if ($action === 'confirm') {
                http_response_code(409);
                $error = $noWrite;
            } elseif ($action !== 'preview' || $panel === '' || $view !== 'inventory' || $accountId !== ''
                || !is_string($id) || Rebecca::canonicalUserId($id) !== $id
                || !is_string($username) || !preg_match('/\A[A-Za-z0-9._@-]{3,32}\z/', $username)) {
                http_response_code(422);
                $error = 'انتخاب حساب معتبر نیست.';
            } else {
                $read = RebeccaInventoryAdoption::preview($pdo, $panel, $id, $username);
                $reviewKey = bin2hex(random_bytes(16));
                $_SESSION['fx_rebecca_inventory_preview'] = [
                    'key' => $reviewKey, 'actor' => (string) $admin['id_admin'], 'until' => time() + 180,
                    'panel' => $panel, 'p' => $page, 'filter' => $filter, 'data' => $read,
                ];
                header('Location: ' . $url(['panel' => $panel, 'p' => $page, 'filter' => $filter, 'review' => $reviewKey]), true, 303);
                exit;
            }
        } elseif ($reviewKey !== '') {
            $stored = $_SESSION['fx_rebecca_inventory_preview'] ?? null;
            if (!is_array($stored) || $stored['key'] !== $reviewKey || $stored['actor'] !== (string) $admin['id_admin']
                || $stored['panel'] !== $panel || $stored['p'] !== $page || $stored['filter'] !== $filter || $stored['until'] < time()) {
                http_response_code(409);
                $error = 'پیش‌نمایش منقضی شده است. حساب را دوباره از فهرست انتخاب کنید.';
            } elseif (!$stored['data']['ok']) {
                $code = $stored['data']['reason'];
                http_response_code(in_array($code, ['stale_selection', 'account_missing'], true) ? 409 : 503);
                $error = $errors[$code] ?? 'بازبینی حساب ممکن نشد.';
            } else {
                $preview = $stored['data'];
            }
        } elseif ($accountId !== '') {
            $read = RebeccaInventory::account($pdo, $panel, $accountId);
            if ($read['ok']) {
                $detail = ['account' => $read['accounts'][0], 'panel_name' => $read['panel_name']];
            } elseif ($read['reason'] === 'account_missing') {
                http_response_code(404);
                $missing = true;
            } else {
                http_response_code(503);
                $error = $errors[$read['reason']] ?? 'شواهد حساب قابل بررسی نیست.';
                $retry = true;
            }
        } else {
            $panels = RebeccaInventory::panels($pdo);
            if ($panel === '' && $panels !== []) $panel = $panels[0]['code_panel'];
            if ($panel !== '') {
                $offset = $page * Rebecca::INVENTORY_PAGE_SIZE;
                $read = match ($view) {
                    'local' => RebeccaInventory::localPage($pdo, $panel, $source, $offset),
                    'claims' => RebeccaClaimReview::page($pdo, $panel, $offset, $filter,
                        $claimId !== '' ? $claimId : null, $source, $reference !== '' ? $reference : null),
                    default => RebeccaInventory::page($pdo, $panel, $offset),
                };
                if (!$read['ok']) {
                    http_response_code(503);
                    $error = $errors[$read['reason']] ?? 'شواهد فهرست قابل بررسی نیست.';
                    $retry = true;
                } elseif ($view === 'local') {
                    $local = $read;
                } elseif ($view === 'claims') {
                    $claims = $read;
                } else {
                    $result = $read;
                }
            }
        }
    } catch (Throwable $exception) {
        error_log('[Rebecca inventory] ' . $exception::class);
        http_response_code(503);
        $error = 'خواندن فهرست یا شواهد محلی ممکن نشد.';
        $retry = true;
    }
}
$query = ['panel' => $panel, 'filter' => $filter, 'p' => $page];
if ($view !== 'inventory') $query += ['view' => $view, 'source' => $source];
$retryQuery = array_filter(['account' => $accountId, 'claim_id' => $claimId, 'reference' => $reference],
    static fn (mixed $value): bool => is_string($value) && $value !== '') + $query;
$rows = $result['accounts'] ?? [];
$visible = $filter === 'all' ? $rows : array_values(array_filter($rows, static fn (array $row): bool => $row['classification'] === $filter));
$records = $local['records'] ?? [];
$visibleRecords = $filter === 'all' ? $records : array_values(array_filter($records, static fn (array $row): bool => $row['state'] === $filter));
$more = $claims['more'] ?? $local['more'] ?? ($result !== null && $result['offset'] + $result['limit'] < $result['total']);
$localLinks = static function (array $account) use ($url, $panel): array {
    $links = [];
    if ($account['review_reason'] !== 'provider_duplicate') {
        $links['بازبینی هویت و عملیات محلی'] = $url(['view' => 'claims', 'panel' => $panel, 'claim_id' => $account['id']]);
    }
    if (RebeccaInventory::reviewReference($account['invoice_id'])) {
        $links['بازبینی سفارش ربات'] = RebeccaInventory::reviewUrl($panel, 'invoice', $account['invoice_id']);
    }
    return $links;
};
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>فهرست حساب‌های ربکا | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <style>
        .inventory { display:grid; gap:1rem; margin-block:clamp(1rem, 3vw, 2rem); }
        .inventory-header, .inventory-nav, .inventory-actions { display:flex; flex-wrap:wrap; align-items:center; gap:.625rem; }
        .inventory-header { justify-content:space-between; }
        .inventory-header h1 { margin:0; }
        .inventory-filter { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)) auto; gap:.75rem; align-items:end; }
        .inventory-filter--local { grid-template-columns:repeat(3,minmax(0,1fr)) auto; }
        .inventory-search { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:.75rem; align-items:end; }
        .inventory-field { display:grid; gap:.375rem; min-width:0; }
        .inventory-field label { color:var(--text-muted); font-size:.875rem; }
        .inventory-filter select { width:100%; min-width:0; }
        .inventory-results { display:grid; gap:.625rem; }
        .inventory-row { display:grid; grid-template-columns:minmax(0,1.1fr) minmax(0,1fr) auto; gap:.75rem; align-items:center; }
        .inventory-row header { min-width:0; display:grid; gap:.25rem; overflow-wrap:anywhere; }
        .inventory-row h3, .inventory-row p, .inventory-note { margin:0; }
        .inventory-row h3 { font-size:1rem; }
        .inventory-id { font-variant-numeric:tabular-nums; }
        .inventory-detail { display:grid; gap:.75rem; }
        .inventory-detail dl { display:grid; grid-template-columns:max-content minmax(0,1fr); gap:.4rem 1rem; }
        .inventory-detail dt { color:var(--text-muted); }
        .inventory-detail dd { overflow-wrap:anywhere; }
        .inventory .btn, .inventory select, .inventory input[type=text], .inventory .fx-select__trigger { min-block-size:44px; }
        .inventory :is(a,button,select,input):focus-visible { outline:2px solid var(--accent-ink); outline-offset:3px; }
        .inventory-meta { display:flex; flex-wrap:wrap; gap:.375rem; align-items:center; }
        @media (max-width:640px) {
            .inventory-filter, .inventory-filter--local, .inventory-search, .inventory-row { grid-template-columns:minmax(0,1fr); }
            .inventory-actions { padding-block-start:.25rem; }
        }
        @media (max-width:380px) {
            .inventory-claims .inventory-detail dl { grid-template-columns:minmax(0,1fr); gap:.25rem; }
            .inventory-claims .inventory-detail dd { margin:0 0 .45rem; }
        }
    </style>
</head>
<body><div id="container">
<main id="main-content"><div class="wrapper aw inventory">
    <header class="aw-page-title inventory-header">
        <h1>فهرست حساب‌های ربکا</h1>
        <nav class="aw-filter__actions" aria-label="مسیر فروش و تطبیق">
            <a class="btn btn-outline" href="manual_sales.php">فروش دستی</a>
            <a class="btn btn-outline" href="manual_sales_people.php">دفتر اشخاص</a>
            <?php if ($view === 'claims' && $reference !== ''): ?>
                <a class="btn btn-outline" href="<?= $esc($url(['view' => 'claims', 'panel' => $panel, 'source' => $source])) ?>">بازگشت به سوابق هویت</a>
            <?php endif; ?>
        </nav>
    </header>

    <?php if ($reviewKey === '' && $panels !== []): ?>
    <nav class="aw-tabs" aria-label="نماهای تطبیق ربکا">
        <a href="<?= $esc($url(['panel' => $panel])) ?>"<?= $view === 'inventory' ? ' aria-current="page"' : '' ?>>حساب‌های ربکا</a>
        <a href="<?= $esc($url(['panel' => $panel, 'view' => 'local'])) ?>"<?= $view === 'local' ? ' aria-current="page"' : '' ?>>شواهد محلی</a>
        <a href="<?= $esc($url(['panel' => $panel, 'view' => 'claims'])) ?>"<?= $view === 'claims' ? ' aria-current="page"' : '' ?>>سوابق هویت</a>
    </nav>
    <form class="aw-card inventory-filter<?= $view === 'local' ? ' inventory-filter--local' : '' ?>" method="get" action="rebecca_inventory.php">
        <div class="inventory-field">
            <label for="inventory-panel">موقعیت ربکا</label>
            <select id="inventory-panel" class="form-control" name="panel">
                <?php foreach ($panels as $choice): ?>
                    <option value="<?= $esc($choice['code_panel']) ?>"<?= $choice['code_panel'] === $panel ? ' selected' : '' ?>><?= $esc($choice['name_panel']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($view === 'claims'): ?><input type="hidden" name="view" value="claims"><?php endif; ?>
        <?php if ($view === 'local'): ?>
        <input type="hidden" name="view" value="local">
        <div class="inventory-field">
            <label for="inventory-source">منبع محلی</label>
            <select id="inventory-source" name="source">
                <option value="manual"<?= $source === 'manual' ? ' selected' : '' ?>>دفتر دستی</option>
                <option value="invoice"<?= $source === 'invoice' ? ' selected' : '' ?>>سفارش‌ها</option>
            </select>
        </div>
        <?php endif; ?>
        <div class="inventory-field">
            <label for="inventory-filter"><?= match ($view) {
                'claims' => 'وضعیت ثبت هویت',
                'local' => 'وضعیت شواهد در این صفحه',
                default => 'وضعیت اتصال در این صفحه',
            } ?></label>
            <select id="inventory-filter" class="form-control" name="filter">
                <option value="all">همهٔ وضعیت‌ها</option>
                <?php foreach ($statuses as $key => $label): ?>
                    <option value="<?= $esc($key) ?>"<?= $key === $filter ? ' selected' : '' ?>><?= $esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit"><?= match ($view) {
            'claims' => 'نمایش سوابق',
            'local' => 'نمایش شواهد',
            default => 'نمایش حساب‌ها',
        } ?></button>
    </form>
    <?php if ($panel !== '' && $view === 'claims'): ?>
        <form class="aw-card inventory-search" method="get" action="rebecca_inventory.php">
            <input type="hidden" name="view" value="claims"><input type="hidden" name="panel" value="<?= $esc($panel) ?>">
            <div class="inventory-field">
                <label for="claim-id">شناسهٔ دقیق حساب در سوابق هویت</label>
                <input id="claim-id" dir="ltr" name="claim_id" type="text" inputmode="numeric" pattern="[1-9][0-9]{0,18}"
                       maxlength="19" required autocomplete="off" value="<?= $esc($claimId) ?>">
            </div>
            <button type="submit" class="btn btn-outline">جست‌وجوی سابقهٔ هویت</button>
        </form>
        <form class="aw-card inventory-filter" method="get" action="rebecca_inventory.php">
            <input type="hidden" name="view" value="claims"><input type="hidden" name="panel" value="<?= $esc($panel) ?>">
            <div class="inventory-field">
                <label for="claim-order-source">منبع سفارش</label>
                <select id="claim-order-source" name="source">
                    <option value="manual"<?= $source === 'manual' ? ' selected' : '' ?>>دفتر دستی</option>
                    <option value="invoice"<?= $source === 'invoice' ? ' selected' : '' ?>>سفارش ربات</option>
                </select>
            </div>
            <div class="inventory-field">
                <label for="claim-order">مرجع دقیق سفارش</label>
                <input id="claim-order" dir="ltr" name="reference" type="text" maxlength="200" required autocomplete="off"
                       value="<?= $esc($reference) ?>">
            </div>
            <button type="submit" class="btn btn-outline">تطبیق سفارش</button>
        </form>
    <?php elseif ($panel !== ''): ?>
        <form class="aw-card inventory-search" method="get" action="rebecca_inventory.php">
            <?php foreach ($query as $key => $value): ?>
                <input type="hidden" name="<?= $esc($key) ?>" value="<?= $esc($value) ?>">
            <?php endforeach; ?>
            <div class="inventory-field">
                <label for="inventory-account">شناسهٔ دقیق حساب در موقعیت انتخاب‌شده</label>
                <input id="inventory-account" dir="ltr" name="account" type="text" inputmode="numeric"
                       pattern="[1-9][0-9]{0,18}" maxlength="19" required autocomplete="off">
            </div>
            <button type="submit" class="btn btn-outline">بررسی شناسه در ربکا</button>
        </form>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <section class="aw-card" role="alert">
            <h2>نمایش یا ثبت حساب ممکن نشد</h2>
            <p><?= $esc($error) ?></p>
            <a class="btn btn-outline" href="<?= $esc($url($retry ? $retryQuery : $query)) ?>"><?= $retry ? 'تلاش دوباره' : 'بازگشت به فهرست' ?></a>
        </section>
    <?php elseif ($missing): ?>
        <section class="aw-card">
            <h2>حساب در ربکا یافت نشد</h2>
            <p>نبود حساب در موقعیت انتخاب‌شده، وضعیت اتصال یا مالکیت محلی را تعیین نمی‌کند.</p>
            <a class="btn btn-outline" href="<?= $esc($url($query)) ?>">بازگشت به فهرست</a>
        </section>
    <?php elseif ($preview !== null || $detail !== null): $selected = $preview ?? $detail; $account = $selected['account']; ?>
        <section class="aw-card inventory-detail" aria-labelledby="inventory-preview" tabindex="-1" autofocus>
            <h2 id="inventory-preview"><?= $preview !== null ? 'بازبینی ثبت بدون هزینه' : 'جزئیات شناسهٔ حساب' ?></h2>
            <dl>
                <dt>موقعیت</dt><dd><?= $esc($selected['panel_name']) ?></dd>
                <dt>حساب</dt><dd><bdi><?= $esc($account['username']) ?></bdi></dd>
                <dt>شناسهٔ ربکا</dt><dd><bdi class="inventory-id"><?= $esc($account['id']) ?></bdi></dd>
                <dt>وضعیت در ربکا</dt><dd><?= $esc($statusText[$account['status']]) ?></dd>
                <dt>وضعیت اتصال</dt><dd><?= $esc(RebeccaInventory::CLASSIFICATIONS[$account['classification']]) ?></dd>
                <?php if ($account['manual_id'] !== null): ?><dt>مرجع اشتراک دستی</dt><dd><bdi><?= $esc($account['manual_id']) ?></bdi></dd><?php endif; ?>
                <?php if ($account['review_reason'] !== null): ?><dt>دلیل بازبینی</dt>
                    <dd><?= $esc(RebeccaInventory::REVIEW_REASONS[$account['review_reason']]) ?></dd><?php endif; ?>
            </dl>
            <?php if ($account['classification'] === 'unbound'): ?>
                <p>رکورد محلی قابل تطبیق یافت نشد. این مشاهده مالکیت بیرونی حساب را ثابت نمی‌کند.</p>
            <?php endif; ?>
            <p><?= $esc($noWrite) ?></p>
            <div class="inventory-actions">
                <?php if ($preview !== null): ?><button class="btn btn-primary" type="button" disabled>ثبت بدون هزینه</button><?php endif; ?>
                <?php foreach ($localLinks($account) as $label => $href): ?>
                    <a class="btn btn-outline" href="<?= $esc($href) ?>"><?= $esc($label) ?></a>
                <?php endforeach; ?>
                <a class="btn btn-outline" href="<?= $esc($url($query)) ?>">بازگشت به فهرست</a>
            </div>
        </section>
    <?php elseif ($claims !== null): $order = $claims['order']; ?>
        <section aria-labelledby="inventory-claims" class="inventory-results inventory-claims"<?= $claimId !== '' || $reference !== '' ? ' tabindex="-1" autofocus' : '' ?>>
            <header class="inventory-header"><h2 id="inventory-claims">سوابق هویت <?= $esc($claims['panel_name']) ?></h2></header>
            <p class="aw-note">منبع این نما جدول ثبت هویت و دفتر محلی است. بازخوانی ربکا فقط با پیوند «بازخوانی در ربکا» انجام می‌شود.</p>
            <?php if ($claims['schema'] !== 'ready'): ?>
                <p class="aw-notice">جدول ثبت هویت در دسترس نیست (<?= $esc($schemaLabel[$claims['schema']]) ?>).</p>
            <?php endif; ?>
            <?php if ($claims['marker_schema'] !== 'ready'): ?>
                <p class="aw-note">شواهد نشانگر ثبت در دسترس نیست (<?= $esc($schemaLabel[$claims['marker_schema']]) ?>).</p>
            <?php endif; ?>
            <?php if ($order !== null && $order['state'] === 'found'): ?>
                <section class="aw-card inventory-detail">
                    <h3>شواهد سفارش محلی</h3>
                    <dl>
                        <dt>مرجع سفارش</dt><dd><bdi><?= $esc($order['reference']) ?></bdi></dd>
                        <dt>وضعیت ثبت‌شده</dt><dd><bdi><?= $esc($orderPhase[strtolower($order['phase'] ?? '')] ?? $order['phase'] ?? 'نامشخص') ?></bdi></dd>
                        <dt>مبلغ ثبت‌شده</dt><dd><bdi><?= $esc($order['amount'] ?? 'نامشخص') ?></bdi></dd>
                        <?php if ($order['kind'] === 'manual'): ?>
                            <dt>زمان پرداخت در دفتر</dt><dd><bdi><?= $esc($order['paid_at'] ?? 'ثبت نشده') ?></bdi></dd>
                        <?php endif; ?>
                        <?php $ledger = ($claims['review']['state'] ?? '') === 'conflict'
                            ? null : ($claims['review']['order_ledger'] ?? null); ?>
                        <?php if (in_array($ledger['basis'] ?? '', ['active', 'archived'], true)): ?>
                            <dt>مبنای دفتر مالی</dt><dd><?= $ledger['basis'] === 'archived' ? 'بایگانی' : 'فعال' ?></dd>
                            <dt>ماندهٔ ثبت‌شده</dt><dd><bdi><?= $esc(ManualSales::formatAmount($ledger['outstanding'])) ?></bdi> تومان</dd>
                        <?php elseif ($ledger !== null): ?>
                            <dt>مبنای دفتر مالی</dt><dd>اثر مالی قابل تأیید نیست</dd>
                        <?php endif; ?>
                        <dt>نتیجهٔ تطبیق</dt><dd><?= $esc($claimEvidence[$order['evidence']]) ?></dd>
                    </dl>
                    <?php if ($claims['links'] !== []): ?><div class="inventory-actions">
                        <?php foreach ($claims['links'] as $label => $href): ?>
                            <a class="btn btn-outline" href="<?= $esc($href) ?>"><?= $esc($label) ?></a>
                        <?php endforeach; ?>
                    </div><?php endif; ?>
                </section>
            <?php elseif ($order !== null): ?>
                <p class="aw-notice"><?= $esc(match ($order['state']) {
                    'absent' => 'سفارش با این مرجع یافت نشد.',
                    'conflict' => $effectState['conflict'],
                    default => $claimEvidence['scope_mismatch'],
                }) ?></p>
            <?php elseif ($claims['schema'] === 'ready' && $claims['rows'] === [] && $claims['review'] === null): ?>
                <p class="aw-notice">سابقهٔ منطبق در موقعیت انتخاب‌شده یافت نشد.</p>
            <?php endif; ?>
            <?php if ($claims['review'] !== null): $reconcile = $claims['review']; ?>
                <section class="aw-card inventory-detail" aria-labelledby="inventory-reconcile">
                    <h3 id="inventory-reconcile">بازبینی هویت و عملیات محلی</h3>
                    <dl>
                        <dt>شواهد محلی هویت</dt><dd><?= $esc($effectState[$reconcile['state']]) ?></dd>
                        <dt>شناسهٔ دقیق حساب</dt><dd><bdi><?= $esc($reconcile['provider_id'] ?? 'نامشخص') ?></bdi></dd>
                        <?php if ($reconcile['subscription'] !== null): ?>
                            <dt>مرجع اشتراک دستی</dt><dd><bdi><?= $esc($reconcile['subscription']) ?></bdi></dd>
                        <?php endif; ?>
                        <?php if ($reconcile['invoice'] !== null): ?>
                            <dt>مرجع سفارش ربات</dt><dd><bdi><?= $esc($reconcile['invoice']) ?></bdi></dd>
                        <?php endif; ?>
                        <?php if ($reconcile['subscription'] !== null): ?>
                            <dt>نشانگر ثبت در دفتر</dt><dd><?= $esc($effectState[$reconcile['marker']['state']]) ?>
                                <?php if ($reconcile['marker']['at'] !== null): ?><bdi><?= $esc($reconcile['marker']['at']) ?></bdi><?php endif; ?></dd>
                        <?php endif; ?>
                    </dl>
                    <?php $extraLinks = array_diff($reconcile['local_links'], $claims['links']); ?>
                    <?php if ($extraLinks !== []): ?><div class="inventory-actions">
                        <?php foreach ($extraLinks as $label => $href): ?>
                            <a class="btn btn-outline" href="<?= $esc($href) ?>"><?= $esc($label) ?></a>
                        <?php endforeach; ?>
                    </div><?php endif; ?>
                    <?php if ($reconcile['effects'] !== []): ?>
                        <h4>سوابق عملیات</h4>
                        <dl>
                            <?php foreach ($reconcile['effects'] as $name => $effect): ?>
                                <dt><?= $esc($effectLabel[$name]) ?></dt><dd data-effect="<?= $esc($name) ?>">
                                    <?= $esc($effectState[$effect['state']]) ?>
                                    <?php foreach ($effect['counts'] as $status => $count): ?>
                                        <span class="aw-note">· <?php if ($status !== $effect['state']): ?><?= $esc($effectState[$status]) ?> <?php endif; ?><bdi><?= $count ?></bdi></span>
                                    <?php endforeach; ?>
                                    <?php if ($effect['more']): ?><span class="aw-note">· رکوردهای بیشتری موجود است</span><?php endif; ?>
                                </dd>
                            <?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                    <?php if ($reconcile['orders'] !== null && $reconcile['orders']['rows'] !== []): ?>
                        <h4>سفارش‌های اخیر دفتر دستی</h4>
                        <ul>
                            <?php foreach ($reconcile['orders']['rows'] as $linked): ?>
                                <li><a href="<?= $esc($linked['href']) ?>">بازبینی سفارش <bdi><?= $esc($linked['reference']) ?></bdi></a>
                                    <?php if (isset($manualKind[$linked['kind']])): ?>· <?= $esc($manualKind[$linked['kind']]) ?><?php endif; ?>
                                    · <bdi><?= $esc($orderPhase[strtolower($linked['phase'] ?? '')] ?? 'وضعیت نامشخص') ?></bdi>
                                    · <bdi><?= $esc($linked['amount'] ?? 'نامشخص') ?></bdi>
                                    · <?= $linked['paid_at'] === null ? 'دریافت ثبت نشده' : 'دارای دریافت ثبت‌شده' ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <?php if ($reconcile['orders']['more']): ?><p class="aw-note">برای سفارش‌های قدیمی‌تر، مرجع دقیق را در جست‌وجوی سفارش وارد کنید.</p><?php endif; ?>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php if ($claims['people'] !== null): $people = $claims['people']; ?>
                <section class="aw-card inventory-detail">
                    <h3>شواهد دفتر اشخاص</h3>
                    <?php if ($people['state'] !== 'ready'): ?>
                        <p>شواهد اشخاص در دسترس نیست (<?= $esc($schemaLabel[$people['state']]) ?>).</p>
                    <?php else: ?>
                        <dl>
                            <dt>شخص فعلی اشتراک</dt>
                            <dd><?php if ($people['current'] !== null): ?>
                                <a href="manual_sales_people.php?person=<?= rawurlencode($people['current']) ?>"><bdi><?= $esc($people['current']) ?></bdi></a>
                            <?php else: ?>ثبت نشده<?php endif; ?></dd>
                            <?php if ($order !== null): ?>
                                <dt>بدهکار تاریخی سفارش</dt>
                                <dd><?php if ($people['debtor'] !== null): ?>
                                    <a href="manual_sales_people.php?person=<?= rawurlencode($people['debtor']) ?>&amp;order=<?= rawurlencode($order['reference']) ?>"><bdi><?= $esc($people['debtor']) ?></bdi></a>
                                <?php else: ?><?= $people['debtor_conflict'] ? 'انتساب بدهکار متعارض است' : 'ثبت نشده' ?><?php endif; ?></dd>
                            <?php endif; ?>
                        </dl>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <?php foreach ($claims['rows'] as $record): ?>
                <article class="aw-card inventory-row">
                    <header>
                        <h3><?= $record['owner_kind'] === 'manual' ? 'اشتراک دستی' : 'سفارش ربات' ?> <bdi><?= $esc($record['reference'] ?? '—') ?></bdi></h3>
                        <span class="aw-note">شناسهٔ ثبت‌شده <bdi class="inventory-id"><?= $esc($record['provider_id'] ?? 'نامشخص') ?></bdi></span>
                    </header>
                    <div class="inventory-meta">
                        <?php if ($record['state'] !== null): ?><span class="badge"><?= $esc(RebeccaClaimReview::STATES[$record['state']] ?? 'وضعیت نامشخص') ?></span><?php endif; ?>
                        <span class="aw-note"><?= $esc($claimEvidence[$record['evidence']]) ?></span>
                        <?php if ($record['attempted_at'] !== null): ?><span class="aw-note">زمان تلاش (یونیکس) <bdi><?= $esc($record['attempted_at']) ?></bdi></span><?php endif; ?>
                        <?php if ($record['updated_at'] !== null): ?><span class="aw-note">آخرین تغییر ثبت (یونیکس) <bdi><?= $esc($record['updated_at']) ?></bdi></span><?php endif; ?>
                        <?php if ($record['marker'] !== null): ?><span class="aw-note"><?= $record['marker'] === 'recorded' ? 'نشانگر محلی منطبق' : 'نشانگر محلی متعارض' ?></span><?php endif; ?>
                    </div>
                    <div class="inventory-actions">
                        <?php foreach ($order === null && $claimId === '' ? $record['links'] : [] as $label => $href): ?>
                            <a class="btn btn-outline" href="<?= $esc($href) ?>"><?= $esc($label) ?></a>
                        <?php endforeach; ?>
                        <?php if ($record['can_probe']): ?>
                            <a class="btn btn-outline" href="<?= $esc($url(['account' => $record['provider_id']] + $query)) ?>">بازخوانی در ربکا</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php elseif ($local !== null): ?>
        <section aria-labelledby="inventory-local" class="inventory-results">
            <header class="inventory-header">
                <h2 id="inventory-local">شواهد محلی <?= $esc($local['panel_name']) ?></h2>
                <span><?= $source === 'manual' ? 'دفتر دستی' : 'سفارش‌ها' ?></span>
            </header>
            <p class="aw-note">این نما فقط رکوردهای محلی را می‌خواند. شناسهٔ ثبت‌شده در این نما در ربکا بازخوانی نشده است.</p>
            <?php if ($visibleRecords === []): ?>
                <p class="aw-notice">در این صفحه رکورد محلی با وضعیت انتخاب‌شده وجود ندارد.</p>
            <?php endif; ?>
            <?php foreach ($visibleRecords as $record): ?>
                <article class="aw-card inventory-row">
                    <header>
                        <h3>مرجع محلی <bdi><?= $esc($record['reference'] ?? 'نامشخص') ?></bdi></h3>
                        <span class="aw-note">شناسهٔ ثبت‌شده <bdi class="inventory-id"><?= $esc($record['provider_id'] ?? 'نامشخص') ?></bdi></span>
                    </header>
                    <div class="inventory-meta">
                        <span class="badge"><?= $esc(RebeccaInventory::LOCAL_STATES[$record['state']]) ?></span>
                        <?php if ($record['state'] === 'conflict' && $record['review_reason'] !== null): ?>
                            <span class="aw-note"><?= $esc(RebeccaInventory::REVIEW_REASONS[$record['review_reason']]) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($record['can_verify']): ?>
                        <a class="btn btn-outline" href="<?= $esc($url(['account' => $record['provider_id']] + $query)) ?>">جزئیات در ربکا</a>
                    <?php endif; ?>
                    <?php if ($source === 'invoice' && $record['reference'] !== null): ?>
                        <a class="btn btn-outline" href="<?= $esc(RebeccaInventory::reviewUrl($panel, 'invoice', $record['reference'])) ?>">بازبینی سفارش محلی</a>
                    <?php elseif ($record['can_verify']): ?>
                        <a class="btn btn-outline" href="<?= $esc($url(['view' => 'claims', 'panel' => $panel, 'claim_id' => $record['provider_id']])) ?>">بازبینی هویت و عملیات محلی</a>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </section>
    <?php elseif ($result !== null): ?>
        <section aria-labelledby="inventory-accounts" class="inventory-results">
            <header class="inventory-header">
                <h2 id="inventory-accounts">حساب‌های <?= $esc($result['panel_name']) ?></h2>
                <span>کل قابل مشاهده در ربکا <bdi><?= $esc($result['total']) ?></bdi></span>
            </header>
            <p class="aw-note inventory-note">نبود اتصال ثبت‌شده، مالکیت بیرونی حساب را ثابت نمی‌کند. ثبت بدون هزینه در دسترس نیست.</p>
            <?php if ($rows === []): ?>
                <p class="aw-notice">در این صفحه حسابی از ربکا دریافت نشد.</p>
            <?php elseif ($visible === []): ?>
                <p class="aw-notice">در این صفحه حسابی با وضعیت انتخاب‌شده وجود ندارد.</p>
            <?php endif; ?>
            <?php foreach ($visible as $account): ?>
                <article class="aw-card inventory-row">
                    <header>
                        <h3><bdi><?= $esc($account['username']) ?></bdi></h3>
                        <span class="aw-note">شناسهٔ ربکا <bdi class="inventory-id"><?= $esc($account['id']) ?></bdi></span>
                    </header>
                    <div class="inventory-meta">
                        <span class="badge"><?= $esc(RebeccaInventory::CLASSIFICATIONS[$account['classification']]) ?></span>
                        <span class="aw-note"><?= $esc($statusText[$account['status']]) ?></span>
                        <?php if ($account['manual_id'] !== null): ?>
                            <span class="aw-note">اشتراک دستی <bdi><?= $esc($account['manual_id']) ?></bdi></span>
                        <?php endif; ?>
                        <?php if ($account['review_reason'] !== null): ?>
                            <span class="aw-note"><?= $esc(RebeccaInventory::REVIEW_REASONS[$account['review_reason']]) ?></span>
                        <?php endif; ?>
                        <?php if ($account['retired_evidence'] && $account['classification'] !== 'retired'): ?>
                            <span class="aw-note">سابقهٔ بازنشستگی</span>
                        <?php endif; ?>
                    </div>
                    <div class="inventory-actions">
                        <?php foreach ($localLinks($account) as $label => $href): ?>
                            <a class="btn btn-outline" href="<?= $esc($href) ?>"><?= $esc($label) ?></a>
                        <?php endforeach; ?>
                        <?php if ($account['review_reason'] !== 'provider_duplicate'): ?>
                            <a class="btn btn-outline" href="<?= $esc($url(['account' => $account['id']] + $query)) ?>">جزئیات در ربکا</a>
                        <?php endif; ?>
                        <?php if ($account['classification'] === 'unbound'): ?>
                            <form method="post" action="<?= $esc($url($query)) ?>">
                                <?= Csrf::fx_csrf_field() ?>
                                <input type="hidden" name="_action" value="preview">
                                <input type="hidden" name="id" value="<?= $esc($account['id']) ?>">
                                <input type="hidden" name="username" value="<?= $esc($account['username']) ?>">
                                <button class="btn btn-outline" type="submit">بازبینی ثبت</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
    <?php else: ?>
        <p class="aw-notice">موقعیت فعال ربکا برای نمایش وجود ندارد.</p>
    <?php endif; ?>
    <?php if ($result !== null || $local !== null || ($claims !== null && $claimId === '' && $reference === '')): ?>
        <nav class="inventory-nav" aria-label="صفحه‌بندی حساب‌های ربکا">
            <?php if ($page > 0): ?><a class="btn btn-outline" href="<?= $esc($url(['p' => $page - 1] + $query)) ?>">قبلی</a><?php endif; ?>
            <span aria-current="page">صفحهٔ <?= $esc($page + 1) ?></span>
            <?php if ($more && $page < $pageLimit): ?><a class="btn btn-outline" href="<?= $esc($url(['p' => $page + 1] + $query)) ?>">بعدی</a><?php endif; ?>
            <?php if ($page === $pageLimit && $more): ?><span class="aw-note">به حد بررسی این فهرست رسیده‌اید.</span><?php endif; ?>
        </nav>
    <?php endif; ?>
</div></main></div></body></html>
