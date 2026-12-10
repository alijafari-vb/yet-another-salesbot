<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelProviders;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Pages\ProviderDirectoryView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$admin = PanelAccess::current();
$id = (int) (ServiceSearch::numericId($_GET['id'] ?? null) ?? '0');
$creating = ($_GET['add'] ?? '') === 'rebecca';
$_SESSION['panel_settings_key'] ??= bin2hex(random_bytes(32));
$key = $_SESSION['panel_settings_key'];
$flash = $_SESSION['panel_provider_flash'] ?? null;
unset($_SESSION['panel_provider_flash']);
$error = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($creating) {
            $id = PanelProviders::registerRebecca($pdo, $_POST, $admin);
            $_SESSION['panel_provider_flash'] = 'موقعیت ثبت شد. پس از بررسی تنظیمات، فروش را فعال کنید.';
        } else {
            PanelProviders::update($pdo, $id, $_POST, $key, $admin);
            $_SESSION['panel_provider_flash'] = 'تنظیمات موقعیت ذخیره شد.';
        }
        header('Location: providers.php?id=' . $id, true, 303);
        exit;
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
    http_response_code(422);
} catch (Throwable $exception) {
    error_log('[panel providers] ' . $exception::class . ' ' . $exception->getCode());
    $error = 'ذخیرهٔ موقعیت ممکن نشد.';
    http_response_code(503);
}
$panels = PanelProviders::list($pdo);
$panel = $id > 0 ? PanelProviders::find($pdo, $id) : null;
if ($id > 0 && $panel === null && $error === '') {
    http_response_code(404);
    $error = 'موقعیت انتخاب‌شده یافت نشد.';
}
$features = $panel !== null ? PanelProviders::features($panel) : [];
$capacity = $panel !== null ? PanelLimits::panel_limit_stats($panel) : null;
$directory = !$creating && $panel === null ? ProviderDirectoryView::present($panels) : null;
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>موقعیت‌ها و پنل‌ها | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
    <?php if ($directory !== null): ?>
        <style>
            .aw-provider-directory { display: grid; gap: 14px; }
            .aw-provider-directory .aw-card__head { margin-block-end: 0; }
            .aw-provider-directory .aw-filter { align-items: end; }
            .aw-provider-directory .aw-filter label:first-child { flex-basis: 220px; }
            .aw-provider-directory .aw-filter .aw-field > :is(input, select), .aw-provider-directory .aw-filter button,
            .aw-provider-directory td a { min-height: 44px; }
            .aw-provider-directory td a { display: inline-flex; align-items: center; }
            .aw-provider-directory__counts { display: grid; gap: 8px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 1fr)); }
            .aw-provider-directory__counts > div { background: var(--surface-2); border: 1px solid var(--border-mid); border-radius: 9px; padding: 8px 11px; }
            .aw-provider-directory__counts dt { color: var(--text-muted); font-size: .82rem; }
            .aw-provider-directory__counts dd { font-weight: 700; }
            .aw-provider-directory tr[data-sale="active"] .aw-status { color: var(--sem-success-fg); background: var(--sem-success-bg); }
            .aw-provider-directory .aw-table { table-layout: fixed; }
            .aw-provider-directory td { overflow-wrap: anywhere; }
            @media (max-width: 600px) {
                .aw-provider-directory td:nth-child(1)::before { content: 'موقعیت'; }
                .aw-provider-directory td:nth-child(2)::before { content: 'نوع ثبت‌شدهٔ پنل'; }
                .aw-provider-directory td:nth-child(3)::before { content: 'تنظیم فروش'; }
                .aw-provider-directory td:nth-child(4)::before { content: 'اقدام'; }
            }
        </style>
    <?php endif; ?>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw">
    <header class="aw-page-title">
        <h1>موقعیت‌ها و پنل‌ها</h1>
        <div class="aw-filter__actions">
            <?php if ($panel !== null || $creating): ?><a href="providers.php" class="btn btn-outline">فهرست موقعیت‌ها</a><?php endif; ?>
            <a href="service_health.php" class="btn btn-outline"><?= Icons::icon('chart-bar') ?> سلامت موقعیت‌ها</a>
            <?php if (!$creating): ?><a href="providers.php?add=rebecca" class="btn btn-primary"><?= Icons::icon('plus') ?> افزودن ربکا</a><?php endif; ?>
        </div>
    </header>
    <?php if ($flash !== null): ?><p role="status" class="aw-notice aw-notice--success"><?= $escape($flash) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p role="alert" class="aw-notice aw-notice--error"><?= $escape($error) ?></p><?php endif; ?>

    <?php if ($creating): ?>
        <form class="aw-card aw-form" method="post" autocomplete="off">
            <?= Csrf::fx_csrf_field() ?>
            <header class="aw-card__head"><div><h2>افزودن موقعیت ربکا</h2><p>اتصال پیش از ثبت بررسی می‌شود و فروش در ابتدا بسته است.</p></div></header>
            <div class="aw-field-grid">
                <label class="aw-field">نام موقعیت <input name="name" maxlength="80" required></label>
                <label class="aw-field">نشانی پایه <input type="url" name="url" dir="ltr" maxlength="500" required placeholder="https://panel.example.com"></label>
                <label class="aw-field">کلید API <input type="password" name="api_key" dir="ltr" maxlength="500" autocomplete="new-password" required></label>
            </div>
            <footer>
                <button type="submit" class="btn btn-primary"><?= Icons::icon('save') ?> بررسی اتصال و ثبت</button>
            </footer>
        </form>
    <?php elseif ($panel !== null): ?>
        <form class="aw-card aw-form" method="post" autocomplete="off">
            <?= Csrf::fx_csrf_field() ?>
            <input type="hidden" name="revision" value="<?= $escape(PanelProviders::revision($panel, $key)) ?>">
            <header class="aw-card__head"><div><h2><?= $escape($panel['name_panel']) ?></h2>
                <p><bdi><?= $escape($panel['type']) ?></bdi> · <?= (int) ($capacity['used'] ?? 0) ?> سفارش از ظرفیت فعلی</p></div>
                <a class="btn btn-outline" href="subscriptions.php?panel=<?= rawurlencode((string) $panel['name_panel']) ?>">اشتراک‌های این موقعیت</a></header>
            <div class="aw-field-grid">
                <?php foreach (array_intersect_key(PanelProviders::OPTIONS, $panel) as $field => [$label, $items]): ?>
                    <label class="aw-field"><?= $escape($label) ?><select name="<?= $escape($field) ?>" data-native-select>
                        <?php if (!isset($items[$panel[$field] ?? ''])): ?><option value="">بدون تغییر</option><?php endif; ?>
                        <?php foreach ($items as $option => $value): ?><option value="<?= $escape($option) ?>"<?= $panel[$field] === $option ? ' selected' : '' ?>><?= $escape($value) ?></option><?php endforeach; ?>
                    </select></label>
                <?php endforeach; ?>
                <label class="aw-field">سقف شمار سفارش‌ها <input name="limit_panel" dir="ltr" maxlength="12" value="<?= $escape($panel['limit_panel']) ?>">
                    <small>برای ظرفیت بدون سقف از <bdi>unlimited</bdi> استفاده کنید.</small></label>
                <?php if ($panel['type'] === 'rebecca' && array_key_exists('rebecca_service_id', $panel)): ?>
                    <label class="aw-field">شناسهٔ سرویس پیش‌فرض ربکا <input name="rebecca_service_id" dir="ltr" maxlength="20" value="<?= $escape($panel['rebecca_service_id']) ?>">
                        <small>برای انتخاب خودکار از <bdi>auto</bdi> استفاده کنید.</small></label>
                <?php endif; ?>
            </div>
            <?php if (ConnectionPolicy::supported($panel) && array_key_exists('shop_features', $panel)):
                $notice = ConnectionPolicy::notification($panel); ?>
                <details class="aw-card aw-detail" open>
                    <summary>محدودیت کاربر و اعلان اتصال</summary>
                    <div class="aw-field-grid">
                        <?php if (ConnectionPolicy::supportsCustomLimit($panel)): ?>
                            <label class="aw-field">سقف IP هم‌زمان در سرویس دلخواه
                                <input name="connection_policy[custom_limit]" dir="ltr" inputmode="numeric" maxlength="3"
                                    value="<?= ConnectionPolicy::customIpLimit($panel) ?>" required>
                                <small>۰ یعنی نامحدود. این سقف برای خریدهای جدیدی است که کاربر حجم و مدت را انتخاب می‌کند.</small>
                            </label>
                        <?php endif; ?>
                        <?php if (array_key_exists('ip_limit_guard', $panel)): ?>
                            <label class="aw-field">پایش محدودیت IP
                                <select name="connection_policy[guard]" data-native-select>
                                    <option value="onipguard"<?= $panel['ip_limit_guard'] === 'onipguard' ? ' selected' : '' ?>>فعال</option>
                                    <option value="offipguard"<?= $panel['ip_limit_guard'] !== 'onipguard' ? ' selected' : '' ?>>غیرفعال</option>
                                </select>
                                <small>برای ارسال اعلان، پایش و دسترسی خواندن آمار اتصال در پنل لازم است.</small>
                            </label>
                        <?php endif; ?>
                        <label class="aw-field">اعلان تلگرام هنگام تغییر اتصال
                            <select name="connection_policy[mode]" data-native-select>
                                <?php foreach (ConnectionPolicy::NOTICE_MODES as $mode => $label): ?>
                                    <option value="<?= $escape($mode) ?>"<?= $notice['mode'] === $mode ? ' selected' : '' ?>><?= $escape($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small>خاموش‌کردن اعلان فقط پیام تلگرام را متوقف می‌کند.</small>
                        </label>
                        <label class="aw-field">حداقل فاصلهٔ دو اعلان برای هر سرویس (دقیقه)
                            <input name="connection_policy[cooldown]" dir="ltr" inputmode="numeric" maxlength="4"
                                value="<?= $notice['cooldown'] ?>" required>
                            <small>از ۰ تا ۱۴۴۰ دقیقه. ۰ یعنی بدون محدودیت زمانی.</small>
                        </label>
                    </div>
                </details>
            <?php endif; ?>
            <details class="aw-card aw-detail"><summary>قابلیت‌های فروشگاه</summary><div class="aw-field-grid">
                <?php foreach (PanelProviders::FEATURES as $field => $title): ?>
                    <label class="aw-field"><?= $escape($title) ?><select name="features[<?= $escape($field) ?>]" data-native-select>
                        <?php foreach (['' => 'طبق تنظیمات عمومی', '1' => 'فعال', '0' => 'غیرفعال'] as $option => $value): ?>
                            <option value="<?= $escape($option) ?>"<?= (string) ($features[$field] ?? '') === (string) $option ? ' selected' : '' ?>><?= $escape($value) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <?php endforeach; ?>
            </div></details>
            <details class="aw-card aw-detail"><summary>نرخ و حدود هر گروه کاربری</summary><div class="aw-field-grid">
                <?php foreach (array_intersect_key(PanelProviders::ROLE_FIELDS, $panel) as $field => $title):
                    $values = PanelSettings::roleAmounts($panel[$field]); ?>
                    <fieldset class="aw-card aw-field"><legend><?= $escape($title) ?></legend><div class="aw-field-grid">
                    <?php foreach (PanelSettings::ROLES as $role => $roleTitle): ?>
                        <label class="aw-field"><?= $escape($roleTitle) ?><input name="pricing[<?= $escape($field) ?>][<?= $escape($role) ?>]" maxlength="9" value="<?= $escape($values[$role]) ?>" inputmode="numeric" dir="ltr" required></label>
                    <?php endforeach; ?>
                    </div></fieldset>
                <?php endforeach; ?>
            </div></details>
            <details class="aw-card aw-detail"><summary>اطلاعات اتصال</summary><p class="aw-note">فیلدهای خالی مقادیر فعلی را نگه می‌دارند. تغییر نشانی نیازمند ورود دوبارهٔ کلیدهای اتصال است. اتصال تازهٔ ربکا پیش از ذخیره بررسی می‌شود.</p><div class="aw-field-grid">
                <label class="aw-field">نشانی پایهٔ جدید <input name="url_panel" type="url" dir="ltr" maxlength="500" autocomplete="off"></label>
                <?php if ($panel['type'] !== 'rebecca' && array_key_exists('username_panel', $panel)): ?>
                    <label class="aw-field">نام کاربری جدید اتصال <input name="username_panel" dir="ltr" maxlength="200" autocomplete="off"></label>
                <?php endif; ?>
                <?php foreach (array_intersect_key(PanelProviders::CREDENTIALS, $panel) as $field => $label): ?>
                    <label class="aw-field"><?= $escape($label) ?><input type="password" name="<?= $escape($field) ?>" maxlength="<?= $field === 'password_panel' ? 200 : 500 ?>" dir="ltr" autocomplete="new-password">
                        <small><?= $panel[$field] ? 'مقدار ثبت شده است' : 'مقداری ثبت نشده است' ?></small></label>
                <?php endforeach; ?>
            </div></details>
            <footer>
                <button type="submit" class="btn btn-primary"><?= Icons::icon('save') ?> ذخیرهٔ موقعیت</button>
            </footer>
        </form>
    <?php else: ?>
        <section id="provider-directory" class="aw-card aw-provider-directory" aria-labelledby="provider-directory-title">
            <div class="aw-card__head"><div>
                <h2 id="provider-directory-title">موقعیت‌های ثبت‌شده</h2>
                <p>این فهرست تنظیم فروش را نشان می‌دهد. نتیجهٔ پایش اتصال در صفحهٔ سلامت موقعیت‌ها دیده می‌شود.</p>
            </div></div>
            <?php if ($directory['rows'] === []): ?>
                <p class="aw-notice">هنوز موقعیتی ثبت نشده است.</p>
            <?php else: ?>
                <dl class="aw-provider-directory__counts" aria-label="تنظیم فروش در کل فهرست">
                    <?php foreach ($directory['sales'] as $state => $label): ?>
                        <div data-provider-total="<?= $state ?>">
                            <dt>فروش <?= $label ?></dt><dd><?= Pagination::fx_persian_num($directory['counts'][$state]) ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
                <div class="aw-filter" role="search" aria-label="جستجو در فهرست موقعیت‌ها" hidden>
                    <label class="aw-field">جستجوی نام یا نوع پنل
                        <input type="search" id="provider-search" maxlength="100" autocomplete="off" dir="auto" aria-controls="provider-directory-table">
                    </label>
                    <label class="aw-field">نوع ثبت‌شدهٔ پنل
                        <select id="provider-type" data-native-select aria-controls="provider-directory-table">
                            <option value="">همهٔ نوع‌ها</option>
                            <?php foreach ($directory['types'] as $typeId => $type): ?><option value="<?= $typeId ?>"><?= $escape($type) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="aw-field">تنظیم فروش
                        <select id="provider-sale" data-native-select aria-controls="provider-directory-table">
                            <option value="">همهٔ وضعیت‌ها</option>
                            <?php foreach ($directory['sales'] as $state => $label): ?><option value="<?= $state ?>"><?= $label ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" class="btn btn-outline">پاک‌کردن فیلترها</button>
                </div>
                <p class="aw-note" role="status" id="provider-count"><?= Pagination::fx_persian_num(count($directory['rows'])) ?> از <?= Pagination::fx_persian_num(count($directory['rows'])) ?> موقعیت</p>
                <p class="aw-notice" id="provider-no-results" hidden>موقعیتی با این جستجو و فیلترها پیدا نشد.</p>
                <div class="aw-table-wrap"><table class="aw-table aw-records" id="provider-directory-table">
                    <thead><tr><th scope="col">موقعیت</th><th scope="col">نوع ثبت‌شدهٔ پنل</th><th scope="col">تنظیم فروش</th><th scope="col">اقدام</th></tr></thead>
                    <tbody><?php foreach ($directory['rows'] as $row): ?>
                        <tr data-type="<?= $row['type_id'] ?>" data-sale="<?= $row['sale'] ?>">
                            <td><?php if ($row['name'] !== ''): ?><bdi><?= $escape($row['name']) ?></bdi><?php else: ?>نام ثبت نشده<?php endif; ?></td>
                            <td><?php if ($row['type'] !== ''): ?><bdi><?= $escape($row['type']) ?></bdi><?php else: ?>نوع ثبت نشده<?php endif; ?></td>
                            <td><span class="aw-status"><?= $directory['sales'][$row['sale']] ?></span></td>
                            <td><a class="text-link" href="providers.php?id=<?= $row['id'] ?>">تنظیم موقعیت</a></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
                <script>
                    (() => {
                        const directory = document.getElementById('provider-directory');
                        const controls = directory.querySelector('.aw-filter');
                        const search = document.getElementById('provider-search');
                        const type = document.getElementById('provider-type');
                        const sale = document.getElementById('provider-sale');
                        const count = document.getElementById('provider-count');
                        const empty = document.getElementById('provider-no-results');
                        const table = document.getElementById('provider-directory-table');
                        const number = new Intl.NumberFormat('fa-IR');
                        const normalize = text => text.normalize('NFKC').toLowerCase()
                            .replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[\s\u200c]+/g, ' ').trim();
                        const rows = Array.from(table.tBodies[0].rows, row => ({
                            row,
                            type: row.dataset.type,
                            sale: row.dataset.sale,
                            text: normalize([row.cells[0], row.cells[1]]
                                .map(cell => cell.querySelector('bdi')?.textContent ?? '').join(' ')),
                        }));
                        const total = number.format(rows.length);
                        function update() {
                            const query = normalize(search.value.slice(0, search.maxLength)).split(' ').filter(Boolean);
                            const selectedType = type.value;
                            const selectedSale = sale.value;
                            let visible = 0;
                            for (const item of rows) {
                                const matches = (!selectedType || item.type === selectedType)
                                    && (!selectedSale || item.sale === selectedSale)
                                    && query.every(token => item.text.includes(token));
                                if (item.row.hidden === matches) item.row.hidden = !matches;
                                if (matches) visible++;
                            }
                            if (table.hidden === (visible > 0)) table.hidden = visible === 0;
                            if (empty.hidden !== (visible > 0)) empty.hidden = visible > 0;
                            const summary = number.format(visible) + ' از ' + total + ' موقعیت';
                            if (count.textContent !== summary) count.textContent = summary;
                        }
                        search.addEventListener('input', update);
                        type.addEventListener('change', update);
                        sale.addEventListener('change', update);
                        controls.querySelector('button').addEventListener('click', () => {
                            search.value = type.value = sale.value = '';
                            update();
                            search.focus();
                        });
                        update();
                        controls.hidden = false;
                    })();
                </script>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
