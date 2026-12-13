<?php

use Faoxima\Admin\Users\UserDirectoryView;

require_once __DIR__ . '/../src/bootstrap.php';
$adminWebPage = 'users.php';

// legacy runtime bootstrap (global scope): session settings, config.php, ad_boot.php and library loads
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_httponly', '1');
\Faoxima\Admin\Web\Support\Csrf::fx_session_start();
require_once __DIR__ . '/../config.php';
if (!@include_once __DIR__ . '/lib/ad_boot.php') { http_response_code(503); header('Retry-After: 3600'); exit; }

require_once __DIR__ . '/lib/search_filter.php';
require_once __DIR__ . '/lib/csrf.php';

try {
    $usersLoaded = \Faoxima\Admin\Web\Pages\UsersRequest::handle(
        listusers: $listusers,
        pdo: $pdo ?? null,
        pg: $pg,
        query: $query,
        result: $result,
        u_active: $u_active,
        u_balance: $u_balance,
        u_debt: $u_debt,
        u_block: $u_block,
        u_total: $u_total,
        userCardLink: $userCardLink,
        userFilter: $userFilter,
        role: $role,
        userQ: $userQ
    );
} catch (PDOException $error) {
    error_log('[web users directory] ' . $error::class);
    http_response_code(500);
    unset($adminWebPage);
    ?>
    <!doctype html>
    <html lang="fa" dir="rtl">
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>خطا در دریافت فهرست کاربران</title>
    <main>
        <h1>دریافت فهرست کاربران ممکن نشد</h1>
        <p>برای بارگیری دوبارهٔ همین نما تلاش کنید.</p>
        <a href="">تلاش دوباره</a>
    </main>
    </html>
    <?php
    return;
}
if ($usersLoaded !== true) {
    unset($adminWebPage);
    return;
}

unset($adminWebPage);
$directoryNav = UserDirectoryView::navigation($role, $userFilter, $userQ);
$escapeDirectory = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>مدیریت کاربران | ربات فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <style>
        .users-global-title { margin: 0; font-size: 1.08rem; }
        .users-filter-context { display: grid; gap: 12px; min-width: 0; }
        .users-filter-context :is(h2,h3,p) { margin: 0; }
        .users-filter-context h2 { font-size: 1.08rem; }
        .users-filter-context h3 { margin-block-end: 6px; font-size: .94rem; }
        .users-filter-context .aw-tabs a { min-block-size: 44px; }
        .users-filter-context :is(a, button):focus-visible { outline: 2px solid var(--accent-ink); outline-offset: 3px; }
        .users-applied-filters { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding: 0; margin: 0; list-style: none; }
        .users-applied-filters li {
            display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; min-width: 0; max-width: 100%;
            padding: 0 8px; border: 1px solid var(--border-mid); border-radius: 9px; background: var(--surface-2);
        }
        .users-applied-filters li > span { min-width: 0; overflow-wrap: anywhere; }
        .users-applied-filters a { display: inline-flex; align-items: center; min-block-size: 44px; color: var(--accent-ink); }
        .users-filter-reset { justify-self: start; min-block-size: 44px; }
        .users-filter-choices { display: grid; gap: 12px 20px; min-width: 0; }
        @media (min-width: 1120px) { .users-filter-choices { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>
</head>
<body>

<section id="container">
    <?php include("header.php"); ?>

    <section id="main-content">
        <div class="wrapper fx-page-list fx-page-users">

            <div class="page-head">
                <div>
                    <div class="page-head__title">
                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon svg-lg'); ?>
                        کاربران
                    </div>
                    <div class="page-head__sub">مدیریت و مشاهده اطلاعات کاربران ربات</div>
                </div>
            </div>

            <h2 class="users-global-title" id="users-global-title">آمار کل کاربران</h2>
            <div class="stats-grid users-totals" role="group" aria-labelledby="users-global-title">
                <a class="stat-card" <?php echo $userCardLink(''); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">کل کاربران</span>

                        </div>
                        <span class="stat-card__icon icon-blue"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'); ?></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value" data-count="<?php echo (int)$u_total; ?>"><?php echo number_format($u_total); ?></span></div>
                </a>
                <a class="stat-card" <?php echo $userCardLink('active'); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">فعال</span>

                        </div>
                        <span class="stat-card__icon icon-green"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'); ?></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value" data-count="<?php echo (int)$u_active; ?>"><?php echo number_format($u_active); ?></span></div>
                </a>
                <a class="stat-card" <?php echo $userCardLink('block'); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">مسدود</span>

                        </div>
                        <span class="stat-card__icon icon-rose"><?php echo \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'); ?></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value" data-count="<?php echo (int)$u_block; ?>"><?php echo number_format($u_block); ?></span></div>
                </a>
                <a class="stat-card" <?php echo $userCardLink('balance'); ?>>
                    <div class="stat-card__top">
                        <div class="stat-card__info">
                            <span class="stat-card__label">اعتبار مثبت کیف پول‌ها</span>

                        </div>
                        <span class="stat-card__icon icon-amber"><svg class="svg-icon" viewBox="-1.5 0 33 33" aria-hidden="true"><g transform="translate(-259,-776)" fill="currentColor"><path fill="currentColor" stroke="none" d="M283,799 L289,799 L289,797 L283,797 L283,799 Z M287,787 L259,787 L259,807 C259,808.104 259.896,809 261,809 L287,809 C288.104,809 289,808.104 289,807 L289,801 L282,801 C281.448,801 281,800.553 281,800 L281,796 C281,795.448 281.448,795 282,795 L289,795 L289,789 C289,787.896 288.104,787 287,787 L287,787 Z M287,778 C287,777.447 286.764,777.141 286.25,776.938 C285.854,776.781 285.469,776.875 285,777 L259,785 L287,785 L287,778 L287,778 Z"/></g></svg></span>
                    </div>
                <div class="user-stat-metric"><span class="stat-card__value"><span data-count="<?php echo (int)$u_balance; ?>"><?php echo number_format($u_balance); ?></span> <small class="currency-unit">تومان</small></span></div>
                </a>
                <a class="stat-card" <?= $userCardLink('agent_debt') ?>>
                    <div class="stat-card__top">
                        <span class="stat-card__label">بدهی نمایندگان</span>
                        <span class="stat-card__icon icon-amber"><?= \Faoxima\Admin\Web\Support\Icons::icon('wallet') ?></span>
                    </div>
                    <div class="user-stat-metric"><span class="stat-card__value"><bdi><?= \Faoxima\Admin\Web\Support\Pagination::fx_persian_num(number_format($u_debt)) ?></bdi> <small class="currency-unit">تومان</small></span></div>
                </a>
            </div>

            <?php echo \Faoxima\Admin\Web\Support\SearchFilter::fx_search_ui('users.php', $userQ, ['role' => $role, 'ufilter' => $userFilter !== '' ? $userFilter : null], 'جستجو در شناسه، نام کاربری، شماره تلفن یا نام سفارشی…'); ?>

            <section class="aw-card users-filter-context" aria-labelledby="users-context-title">
                <h2 id="users-context-title">فیلترهای فهرست</h2>
                <?php if ($directoryNav['active'] !== []): ?>
                    <ul class="users-applied-filters" role="list" aria-label="فیلترهای فعال">
                        <?php foreach ($directoryNav['active'] as $item): ?>
                            <li>
                                <span><?= $escapeDirectory($item['name']) ?> <strong><bdi><?= $escapeDirectory($item['value']) ?></bdi></strong></span>
                                <a href="<?= $escapeDirectory($item['remove']) ?>" aria-label="حذف فیلتر <?= $escapeDirectory($item['name']) ?>">حذف</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <a class="btn btn-outline users-filter-reset" href="<?= $directoryNav['reset'] ?>">بازنشانی همهٔ فیلترها</a>
                <?php else: ?>
                    <p class="aw-note">فیلتر فعالی وجود ندارد.</p>
                <?php endif; ?>
                <div class="users-filter-choices">
                    <?php foreach (['roles' => 'سطح کاربری', 'views' => 'نمای حساب'] as $group => $name): ?>
                        <div>
                            <h3 id="users-filter-<?= $group ?>"><?= $name ?></h3>
                            <nav class="aw-tabs" aria-labelledby="users-filter-<?= $group ?>">
                                <?php foreach ($directoryNav[$group] as $choice): ?>
                                    <a href="<?= $escapeDirectory($choice['url']) ?>"<?= $choice['current'] ? ' aria-current="page"' : '' ?>><?= $escapeDirectory($choice['label']) ?></a>
                                <?php endforeach; ?>
                            </nav>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <div class="card users-results">
                <div class="users-results__head"><div><h2>فهرست کاربران</h2><p>اطلاعات حساب، موجودی و وضعیت دسترسی کاربران</p></div><span class="users-result-count"><?= \Faoxima\Admin\Web\Support\Pagination::fx_persian_num(number_format((int)$pg['total'])) ?> کاربر در نتایج</span></div>
                <?php if ($listusers === []): ?>
                    <p class="aw-notice">کاربری برای نمایش در این نما وجود ندارد.</p>
                <?php endif; ?>
                <div class="table-wrap">
                    <table id="usersTable" class="display app-table app-table--summary" style="width:100%">
                        <thead>
                            <tr>
                                <th>شناسه (ID)</th>
                                <th>نام کاربری</th>
                                <th>شماره تلفن</th>
                                <th>موجودی</th>
                                <th>زیرمجموعه</th>
                                <th>وضعیت</th>
                                <th data-no-sort="1">عملیات</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php $u_i = 0; foreach ($listusers as $list):
                            $statusClass = 'badge-active';
                            $statusText  = 'فعال';
                            if (strcasecmp((string) $list['User_Status'], 'block') === 0) {
                                $statusClass = 'badge-block';
                                $statusText  = 'مسدود';
                            }
                            $id = (string) $list['id'];
                            $hasId = trim($id) !== '';
                            $idText = $hasId ? $escapeDirectory($id) : '---';
                            $username = (string) $list['username'];
                            $uname = trim($username) !== '' ? $escapeDirectory($username) : '---';
                            $uinit = mb_strtoupper(mb_substr(trim($username), 0, 1, 'UTF-8'), 'UTF-8');
                            if ($uinit === '') { $uinit = '#'; }
                            $phone = (string) $list['number'];
                            $hasPhone = trim($phone) !== '' && strcasecmp(trim($phone), 'none') !== 0;
                            $balance = $list['Balance'];
                            $hasBalance = is_numeric($balance) && is_finite((float) $balance);
                            $affiliates = trim((string) $list['affiliatescount']);
                            $affiliatesText = preg_match('/\A\+?[0-9]+\z/', $affiliates)
                                ? (ltrim($affiliates, '+0') ?: '0')
                                : null;
                            $av = $u_i % 4; $u_i++;
                        ?>
                            <tr data-detail-row data-detail-title="<?php echo $uname; ?>">
                                <td data-label="شناسه (ID)" data-summary="1"><bdi class="users-id"><?= $idText ?></bdi></td>
                                <td data-label="نام کاربری" data-summary="1">
                                    <span class="cell-user">
                                        <span class="user-avatar av<?php echo $av; ?>"><?= $escapeDirectory($uinit) ?></span>
                                        <span class="cell-user__text">
                                            <span class="cell-user__name" style="direction:ltr;"><?php echo $uname; ?></span>
                                            <span class="cell-user__sub">شناسه: <bdi dir="ltr"><?= $idText ?></bdi></span>
                                        </span>
                                    </span>
                                </td>
                                <td data-label="شماره تلفن"><?php if ($hasPhone): ?><?= $escapeDirectory($phone) ?><?php else: ?><span class="text-muted">---</span><?php endif; ?></td>
                                <td data-label="موجودی"><?php if ($hasBalance): ?><span class="users-balance"><bdi><?= number_format($balance) ?></bdi><small class="currency-unit">تومان</small></span><?php else: ?><span class="text-muted">---</span><?php endif; ?></td>
                                <td data-label="زیرمجموعه"><?php if ($affiliatesText !== null): ?><?= $affiliatesText ?> <small class="text-muted">نفر</small><?php else: ?><span class="text-muted">---</span><?php endif; ?></td>
                                <td data-label="وضعیت" data-summary="1" data-filter-value="<?php echo $statusText; ?>"><span class="badge <?php echo $statusClass; ?>"><?php echo $statusText; ?></span></td>
                                <td data-label="عملیات" class="cell-actions">
                                    <?php if ($hasId): ?>
                                    <a href="user.php?<?= $escapeDirectory(http_build_query(array_filter(['id' => $id, 'role' => $role, 'q' => $userQ, 'ufilter' => $userFilter, 'p' => $pg['page'] > 1 ? $pg['page'] : null], static fn ($value) => $value !== null && $value !== ''))) ?>" class="btn-action" title="مدیریت" aria-label="مدیریت">
                                        <?php echo \Faoxima\Admin\Web\Support\Icons::icon('pen-to-square', 'svg-icon'); ?>
                                    </a>
                                    <?php else: ?>
                                    <span class="text-muted">---</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php echo \Faoxima\Admin\Web\Support\Pagination::fx_pager_html($pg['page'], $pg['pages'], $pg['total'], count($listusers), 'users.php', ['q' => $userQ !== '' ? $userQ : null, 'role' => $role, 'ufilter' => $userFilter !== '' ? $userFilter : null]); ?>
                </div>
            </div>

        </div>
    </section>
</section>
</body>
</html>


