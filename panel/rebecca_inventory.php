<?php

declare(strict_types=1);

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
$reviewKey = $_GET['review'] ?? '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$errors = [
    'panel_unavailable' => 'پیکربندی یکتای این موقعیت در دسترس نیست.',
    'provider_unavailable' => 'خواندن فهرست از ربکا ممکن نشد یا پاسخ قابل تأیید نبود.',
    'local_evidence_limit' => 'تعداد رکوردهای محلی مرتبط از حد این بررسی بیشتر است.',
    'stale_selection' => 'نام حساب از زمان نمایش فهرست تغییر کرده است. فهرست را دوباره بخوانید.',
    'invalid_id' => 'شناسهٔ حساب معتبر نیست.',
];
$noWrite = 'ثبت بدون هزینه در این موقعیت در دسترس نیست. جدایی این حساب از مسیرهای ثبت قدیمی ربات قابل اثبات نیست.';
$statusText = ['active' => 'فعال', 'disabled' => 'غیرفعال', 'expired' => 'منقضی', 'limited' => 'محدود', 'on_hold' => 'آماده‌به‌کار', 'deleted' => 'حذف‌شده'];
$error = null;
$retry = false;
$result = $preview = null;
$panels = [];
$pageLimit = intdiv(Rebecca::INVENTORY_MAX_OFFSET, Rebecca::INVENTORY_PAGE_SIZE);
$valid = is_string($filter) && ($filter === 'all' || isset(RebeccaInventory::CLASSIFICATIONS[$filter]))
    && is_string($panel) && ($panel === '' || Rebecca::validInventoryPanelCode($panel))
    && is_string($page) && preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/', $page) && (int) $page <= $pageLimit
    && is_string($reviewKey) && ($reviewKey === '' || preg_match('/\A[0-9a-f]{32}\z/', $reviewKey));
if ($isPost) Csrf::fx_csrf_guard();
if (!$valid) {
    $panel = '';
    $filter = 'all';
    $page = 0;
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
            } elseif ($action !== 'preview' || $panel === '' || !is_string($id) || Rebecca::canonicalUserId($id) !== $id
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
                http_response_code($code === 'stale_selection' ? 409 : 503);
                $error = $errors[$code] ?? 'بازبینی حساب ممکن نشد.';
            } else {
                $preview = $stored['data'];
            }
        } else {
            $panels = RebeccaInventory::panels($pdo);
            if ($panel === '' && $panels !== []) $panel = $panels[0]['code_panel'];
            if ($panel !== '') {
                $result = RebeccaInventory::page($pdo, $panel, $page * Rebecca::INVENTORY_PAGE_SIZE);
                if (!$result['ok']) {
                    http_response_code(503);
                    $error = $errors[$result['reason']] ?? 'شواهد فهرست قابل بررسی نیست.';
                    $retry = true;
                    $result = null;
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
$rows = $result['accounts'] ?? [];
$visible = $filter === 'all' ? $rows : array_values(array_filter($rows, static fn (array $row): bool => $row['classification'] === $filter));
$next = $result !== null && $page < $pageLimit && $result['offset'] + $result['limit'] < $result['total'];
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
        .inventory-field { display:grid; gap:.375rem; min-width:0; }
        .inventory-field label { color:var(--text-muted); font-size:.875rem; }
        .inventory-filter select { width:100%; min-width:0; }
        .inventory-results { display:grid; gap:.625rem; }
        .inventory-row { display:grid; grid-template-columns:minmax(0,1.1fr) minmax(0,1fr) auto; gap:.75rem; align-items:center; }
        .inventory-row header { min-width:0; display:grid; gap:.25rem; overflow-wrap:anywhere; }
        .inventory-row h3, .inventory-row p, .inventory-note { margin:0; }
        .inventory-row h3 { font-size:1rem; }
        .inventory-id { font-variant-numeric:tabular-nums; }
        .inventory .btn, .inventory select, .inventory .fx-select__trigger { min-block-size:44px; }
        .inventory :is(a,button,select):focus-visible { outline:2px solid var(--accent-ink); outline-offset:3px; }
        .inventory-meta { display:flex; flex-wrap:wrap; gap:.375rem; align-items:center; }
        @media (max-width:640px) {
            .inventory-filter, .inventory-row { grid-template-columns:minmax(0,1fr); }
            .inventory-actions { padding-block-start:.25rem; }
        }
    </style>
</head>
<body><div id="container">
<main id="main-content"><div class="wrapper aw inventory">
    <header class="aw-page-title inventory-header">
        <h1>فهرست حساب‌های ربکا</h1>
        <a class="btn btn-outline" href="manual_sales.php">فروش دستی</a>
    </header>

    <?php if ($reviewKey === '' && $panels !== []): ?>
    <form class="aw-card inventory-filter" method="get" action="rebecca_inventory.php">
        <div class="inventory-field">
            <label for="inventory-panel">موقعیت ربکا</label>
            <select id="inventory-panel" class="form-control" name="panel">
                <?php foreach ($panels as $choice): ?>
                    <option value="<?= $esc($choice['code_panel']) ?>"<?= $choice['code_panel'] === $panel ? ' selected' : '' ?>><?= $esc($choice['name_panel']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="inventory-field">
            <label for="inventory-filter">وضعیت اتصال در این صفحه</label>
            <select id="inventory-filter" class="form-control" name="filter">
                <option value="all">همهٔ وضعیت‌ها</option>
                <?php foreach (RebeccaInventory::CLASSIFICATIONS as $key => $label): ?>
                    <option value="<?= $esc($key) ?>"<?= $key === $filter ? ' selected' : '' ?>><?= $esc($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-primary" type="submit">نمایش حساب‌ها</button>
    </form>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <section class="aw-card" role="alert">
            <h2>نمایش یا ثبت حساب ممکن نشد</h2>
            <p><?= $esc($error) ?></p>
            <a class="btn btn-outline" href="<?= $esc($url($query)) ?>"><?= $retry ? 'تلاش دوباره' : 'بازگشت به فهرست' ?></a>
        </section>
    <?php elseif ($preview !== null): $account = $preview['account']; ?>
        <section class="aw-card" aria-labelledby="inventory-preview" tabindex="-1" autofocus>
            <h2 id="inventory-preview">بازبینی ثبت بدون هزینه</h2>
            <dl>
                <dt>موقعیت</dt><dd><?= $esc($preview['panel_name']) ?></dd>
                <dt>حساب</dt><dd><bdi><?= $esc($account['username']) ?></bdi></dd>
                <dt>شناسهٔ ربکا</dt><dd><bdi class="inventory-id"><?= $esc($account['id']) ?></bdi></dd>
                <dt>وضعیت اتصال</dt><dd><?= $esc(RebeccaInventory::CLASSIFICATIONS[$account['classification']]) ?></dd>
            </dl>
            <p><?= $esc($preview['reason'] === 'exclusive_boundary_unverified' ? $noWrite : 'شواهد محلی اجازهٔ ثبت اولیهٔ این حساب را نمی‌دهند.') ?></p>
            <div class="inventory-actions">
                <button class="btn btn-primary" type="button" disabled>ثبت بدون هزینه</button>
                <a class="btn btn-outline" href="<?= $esc($url($query)) ?>">بازگشت به فهرست</a>
            </div>
        </section>
    <?php elseif ($result !== null): ?>
        <section aria-labelledby="inventory-accounts" class="inventory-results">
            <header class="inventory-header">
                <h2 id="inventory-accounts">حساب‌های <?= $esc($result['panel_name']) ?></h2>
                <span>کل قابل مشاهده در ربکا <bdi><?= $esc($result['total']) ?></bdi></span>
            </header>
            <p class="aw-note inventory-note">نبود اتصال ثبت‌شده، مالکیت بیرونی حساب را ثابت نمی‌کند.</p>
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
                        <?php if ($account['review_reason'] !== null): ?>
                            <span class="aw-note"><?= $esc(RebeccaInventory::REVIEW_REASONS[$account['review_reason']]) ?></span>
                        <?php endif; ?>
                        <?php if ($account['retired_evidence'] && $account['classification'] !== 'retired'): ?>
                            <span class="aw-note">سابقهٔ بازنشستگی</span>
                        <?php endif; ?>
                    </div>
                    <div class="inventory-actions">
                        <?php if ($account['manual_id'] !== null): ?>
                            <a class="btn btn-outline" href="manual_sales.php?subscription=<?= rawurlencode($account['manual_id']) ?>">پروندهٔ دستی</a>
                        <?php endif; ?>
                        <?php if ($account['invoice_id'] !== null): ?>
                            <a class="btn btn-outline" href="invoice.php?q=<?= rawurlencode('order:' . $account['invoice_id']) ?>">سفارش ربات</a>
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
            <nav class="inventory-nav" aria-label="صفحه‌بندی حساب‌های ربکا">
                <?php if ($page > 0): ?><a class="btn btn-outline" href="<?= $esc($url(['p' => $page - 1] + $query)) ?>">قبلی</a><?php endif; ?>
                <span aria-current="page">صفحهٔ <?= $esc($page + 1) ?></span>
                <?php if ($next): ?><a class="btn btn-outline" href="<?= $esc($url(['p' => $page + 1] + $query)) ?>">بعدی</a><?php endif; ?>
                <?php if ($page === $pageLimit && $result['offset'] + $result['limit'] < $result['total']): ?>
                    <span class="aw-note">به حد بررسی این فهرست رسیده‌اید.</span>
                <?php endif; ?>
            </nav>
        </section>
    <?php else: ?>
        <p class="aw-notice">موقعیت فعال ربکا برای نمایش وجود ندارد.</p>
    <?php endif; ?>
</div></main></div></body></html>
