<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\PanelProviders;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Services\Panels\ConnectionPolicy;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Subscriptions\ServiceSearch;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';

$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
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
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>موقعیت‌ها و پنل‌ها | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1"><link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <script src="js/theme.js?v=contrast1" defer></script>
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
        <section class="aw-card">
            <div class="aw-card__head"><h2>موقعیت‌های ثبت‌شده</h2></div>
            <?php if ($panels === []): ?><p class="aw-note">هنوز موقعیتی ثبت نشده است.</p><?php else: ?>
            <div class="aw-table-wrap"><table class="aw-table"><thead><tr><th>موقعیت</th><th>نوع پنل</th><th>فروش</th><th>اقدام</th></tr></thead>
                <tbody><?php foreach ($panels as $row): ?><tr>
                    <td><?= $escape($row['name_panel']) ?></td><td><bdi><?= $escape($row['type']) ?></bdi></td>
                    <td><?= $row['status'] === 'active' ? 'فعال' : 'غیرفعال' ?></td>
                    <td><a href="providers.php?id=<?= (int) $row['id'] ?>">تنظیم موقعیت</a></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
