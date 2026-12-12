<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentBotInventory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);

$filters = ['handle' => '', 'owner' => ''];
$invalidFilters = false;
$requestedPage = $_GET['p'] ?? null;
try {
    $filters = AgentBotInventory::filters($_GET);
    $inventory = AgentBotInventory::page($pdo, $requestedPage, $filters);
} catch (InvalidArgumentException $error) {
    $inventory = null;
    $invalidFilters = true;
    http_response_code(422);
} catch (Throwable $error) {
    $inventory = null;
    http_response_code(503);
    error_log('[agency bot inventory] ' . $error::class);
}
$escape = static fn (?string $value): string => htmlspecialchars($value ?? 'نامشخص', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$filterParams = array_filter($filters, static fn (string $value): bool => $value !== '');
$retryParams = $filterParams;
if (is_string($requestedPage) && preg_match('/\A[0-9]{1,10}\z/', $requestedPage) === 1) {
    $retryParams['p'] = $requestedPage;
}
$filteredQuery = Pagination::fx_qs($filterParams);
$retryQuery = Pagination::fx_qs($retryParams);
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ثبت‌های بات نمایندگی | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <style>
        .agency-inventory { width:min(100%, 1140px); margin-inline:auto; padding:clamp(14px, 3vw, 36px); display:grid; gap:16px; }
        .agency-inventory .aw-page-title { margin:0; flex-wrap:wrap; gap:12px; }
        .agency-inventory .btn, .agency-inventory .mdt-page { min-block-size:44px; }
        .agency-inventory :is(a, button, input):focus-visible { outline:2px solid var(--accent-ink); outline-offset:3px; }
        .agency-inventory h2 { font-size:1.04rem; margin-block:0 6px; }
        .agency-inventory p { overflow-wrap:anywhere; }
        .agency-filter { display:grid; gap:10px; }
        .agency-filter h2, .agency-filter p { margin:0; }
        .agency-filter .aw-filter { align-items:end; }
        .agency-filter input[type="search"], .agency-filter input[inputmode="numeric"] { min-height:44px; }
        .agency-cards { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%, 260px),1fr));
            gap:12px; list-style:none; padding:0; margin:0; }
        .agency-card { display:grid; gap:10px; align-content:start; }
        .agency-card h3 { font-size:1rem; margin:0; }
        .agency-card dl { display:grid; grid-template-columns:minmax(0, 1fr) minmax(0, 1.4fr); gap:6px; margin:0; }
        .agency-card dt, .agency-card dd { min-width:0; overflow-wrap:anywhere; }
        .agency-card dt { color:var(--text-muted); font-size:.84rem; }
        .agency-card dd { margin:0; }
        .agency-warning { padding:5px 8px; border:1px solid var(--border-strong); border-radius:8px;
            color:var(--text-main); background:var(--surface-2); font-size:.83rem; margin:0; }
        .agency-inventory .mdt-pager { display:flex; flex-wrap:wrap; gap:4px; }
    </style>
</head>
<body>
<main class="aw agency-inventory">
    <header class="aw-page-title">
        <h1>ثبت‌های بات نمایندگی</h1>
        <a class="btn btn-outline" href="agent_requests.php"><?= Icons::icon('arrow-right') ?> درخواست‌های نمایندگی</a>
    </header>
    <section class="aw-card" aria-labelledby="agency-evidence">
        <h2 id="agency-evidence">شواهد ثبت در فهرست قدیمی</h2>
        <p class="aw-note">وضعیت فعالیت بات، وب‌هوک و مالکیت فروشگاه در این فهرست نامشخص‌اند. زمان از رکورد قدیمی می‌آید و منطقهٔ زمانی در آن ثبت نشده است.</p>
    </section>
    <section class="aw-card agency-filter" aria-labelledby="agency-search">
        <h2 id="agency-search">جست‌وجوی دقیق ثبت‌ها</h2>
        <form class="aw-filter" action="agent_registry.php" method="get" aria-describedby="agency-search-hint">
            <label>نام کاربری بات
                <input type="search" name="handle" dir="ltr" maxlength="33" autocomplete="off" spellcheck="false" value="<?= $escape($filters['handle']) ?>">
            </label>
            <label>شناسهٔ کاربر ثبت‌شده
                <input type="text" name="owner" dir="ltr" maxlength="20" inputmode="numeric" autocomplete="off" value="<?= $escape($filters['owner']) ?>">
            </label>
            <div class="aw-filter__actions">
                <button class="btn btn-primary" type="submit"><?= Icons::icon('search') ?> جست‌وجو</button>
                <?php if ($filterParams !== [] || $invalidFilters): ?><a href="agent_registry.php" class="btn btn-outline">پاک‌کردن فیلترها</a><?php endif; ?>
            </div>
        </form>
        <p id="agency-search-hint" class="aw-note">نام کامل با یا بدون @ و شناسه با رقم‌های ۰ تا ۹ انگلیسی. با پر کردن هر دو، ثبت باید با هر دو مقدار منطبق باشد.</p>
    </section>
    <?php if ($invalidFilters): ?>
        <p class="aw-notice aw-notice--error" role="alert">فیلتر معتبر نیست. نام بات باید ۵ تا ۳۲ حرف یا رقم انگلیسی یا زیرخط داشته باشد و شناسه باید حداکثر ۲۰ رقم انگلیسی و بدون صفر آغازین باشد.</p>
    <?php elseif ($inventory === null): ?>
        <section class="aw-card" aria-labelledby="agency-unavailable">
            <h2 id="agency-unavailable">فهرست موقتاً در دسترس نیست</h2>
            <p class="aw-note">خواندن ثبت‌ها کامل نشد. برای دریافت دوبارهٔ فهرست تلاش کنید.</p>
            <a href="<?= $escape('agent_registry.php' . ($retryQuery === '' ? '' : '?' . $retryQuery)) ?>" class="btn btn-outline">تلاش دوباره</a>
        </section>
    <?php elseif ($inventory['rows'] === []): ?>
        <p class="aw-card"><?php if ($inventory['total'] !== 0): ?>ردیف‌های این صفحه تغییر کرده‌اند.
            <a href="<?= $escape('agent_registry.php' . ($filteredQuery === '' ? '' : '?' . $filteredQuery)) ?>" class="btn btn-outline">بازگشت به صفحهٔ اول</a>
            <?php elseif ($filterParams !== []): ?>هیچ ثبتی با فیلترهای واردشده منطبق نیست.
            <?php else: ?>هنوز هیچ ثبت باتی در فهرست قدیمی وجود ندارد.<?php endif; ?>
        </p>
    <?php else: ?>
        <section aria-labelledby="agency-records">
            <h2 id="agency-records"><?= $filterParams === [] ? 'ثبت‌های موجود' : 'ثبت‌های منطبق' ?> · <?= Pagination::fx_persian_num($inventory['total']) ?></h2>
            <ul class="agency-cards" role="list">
            <?php foreach ($inventory['rows'] as $entry): ?>
                <li class="aw-card agency-card">
                    <h3>ثبت <bdi><?= $escape($entry['id'] === null ? null : '#' . $entry['id']) ?></bdi></h3>
                    <dl>
                        <dt>نام کاربری بات</dt><dd><bdi><?= $escape($entry['handle'] === null ? null : '@' . $entry['handle']) ?></bdi></dd>
                        <dt>شناسهٔ کاربر ثبت‌شده</dt><dd><bdi><?= $escape($entry['owner']) ?></bdi></dd>
                        <dt>زمان ثبت</dt><dd><bdi><?= $escape($entry['time']) ?></bdi></dd>
                    </dl>
                    <?php if ($entry['duplicateHandle']): ?><p class="agency-warning">نام بات در چند ثبت دیده می‌شود. انتساب نیاز به بررسی دارد.</p><?php endif; ?>
                    <?php if ($entry['duplicateOwner']): ?><p class="agency-warning">شناسهٔ کاربر در چند ثبت دیده می‌شود.</p><?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ul>
        </section>
        <nav aria-label="صفحه‌بندی ثبت بات‌ها">
            <?= Pagination::fx_pager_html(
                $inventory['page'], $inventory['pages'], $inventory['total'], count($inventory['rows']),
                'agent_registry.php', $filterParams, pageSize: AgentBotInventory::PAGE_SIZE,
            ) ?>
        </nav>
    <?php endif; ?>
</main>
</body>
</html>
