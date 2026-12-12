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

try {
    $inventory = AgentBotInventory::page($pdo, $_GET['p'] ?? null);
} catch (Throwable $error) {
    $inventory = null;
    http_response_code(503);
    error_log('[agency bot inventory] ' . $error::class);
}
$escape = static fn (?string $value): string => htmlspecialchars($value ?? 'نامشخص', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
        .agency-inventory a:focus-visible { outline:2px solid var(--accent-ink); outline-offset:3px; }
        .agency-inventory h2 { font-size:1.04rem; margin-block:0 6px; }
        .agency-inventory p { overflow-wrap:anywhere; }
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
    <?php if ($inventory === null): ?>
        <section class="aw-card" aria-labelledby="agency-unavailable">
            <h2 id="agency-unavailable">فهرست موقتاً در دسترس نیست</h2>
            <p class="aw-note">خواندن ثبت‌ها کامل نشد. برای دریافت دوبارهٔ فهرست تلاش کنید.</p>
            <a href="agent_registry.php" class="btn btn-outline">تلاش دوباره</a>
        </section>
    <?php elseif ($inventory['rows'] === []): ?>
        <p class="aw-card"><?= $inventory['total'] === 0 ? 'هنوز هیچ ثبت باتی در فهرست قدیمی وجود ندارد.' : 'ردیف‌های این صفحه تغییر کرده‌اند.' ?>
            <?php if ($inventory['total'] !== 0): ?><a href="agent_registry.php" class="btn btn-outline">بازگشت به صفحهٔ اول</a><?php endif; ?>
        </p>
    <?php else: ?>
        <section aria-labelledby="agency-records">
            <h2 id="agency-records">ثبت‌های موجود · <?= Pagination::fx_persian_num($inventory['total']) ?></h2>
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
                'agent_registry.php', pageSize: AgentBotInventory::PAGE_SIZE,
            ) ?>
        </nav>
    <?php endif; ?>
</main>
</body>
</html>
