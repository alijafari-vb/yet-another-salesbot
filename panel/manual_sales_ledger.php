<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualSaleService;
use Faoxima\Admin\Reporting\ManualSalesWeb;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;

if (!isset($pdo, $adminId, $input, $isPost, $provider)) {
    header('Location: manual_sales.php', true, 303);
    exit;
}
$ledgerTabs = ['sale' => 'فروش دستی', 'renew' => 'تمدید دستی', 'report' => 'گزارش'];
$ledgerTab = $input($_GET, 'tab');
$ledgerTab = isset($ledgerTabs[$ledgerTab]) ? $ledgerTab : 'sale';
$ledgerNotice = $_SESSION['fx_ledger_notice'] ?? null;
unset($_SESSION['fx_ledger_notice']);
$ledgerError = '';
$postValue = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$getValue = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$ledgerUrl = static fn (array $args = []): string => 'manual_sales.php?' . http_build_query($args);
$ledgerGo = static function (array $args = []): never {
    header('Location: manual_sales.php?' . http_build_query($args), true, 303);
    exit;
};
$ledgerE = static fn ($value): string => ManualSalesWeb::escape($value);
$ledgerMoney = static fn ($value): string => ManualSalesWeb::money($value);
$ledgerDate = static fn ($timestamp): string => $timestamp ? jdate('Y/m/d H:i', (int) $timestamp) : '—';
$selectedPerson = null;
$selectedSubscription = null;
$order = null;
$orderPerson = null;
$directory = null;
$subscriptionSearch = null;
$similarPeople = [];
$pendingPersonName = '';
$pendingCreateToken = '';
$renewHint = null;
$report = null;
$ledgerPanels = [];
$personTerm = $getValue('q');
$subscriptionTerm = $getValue('q');
$personId = $getValue('person');
$subscriptionId = $getValue('subscription');
$orderId = $getValue('order');
$page = max(1, min(9999, (int) $getValue('page')));

try {
    \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
    if ($isPost) {
        $action = $postValue('_action');
        if ($action === 'create_person') {
            $pendingPersonName = $postValue('name');
            $pendingCreateToken = $postValue('create_token');
            if ($pendingCreateToken === '') {
                throw new InvalidArgumentException('فرم منقضی شده است. دوباره تلاش کنید.');
            }
            $similarPeople = ManualPeople::similar($pdo, $pendingPersonName);
            if ($similarPeople !== [] && $postValue('confirm_similar') !== '1') {
                $similarPeople = $similarPeople;
            } else {
                $person = ManualPeople::create($pdo, $pendingPersonName, $adminId, 'web:person:' . $pendingCreateToken);
                $_SESSION['fx_ledger_notice'] = 'پروندهٔ مشتری ایجاد شد.';
                $ledgerGo(['tab' => $ledgerTab, 'person' => $person['id']]);
            }
        } elseif ($action === 'submit_sale') {
            $parsed = ManualSalesWeb::parseSaleInput($_POST);
            try {
                $placed = ManualSaleService::sale($pdo, $provider(), $adminId, $parsed);
            } catch (InvalidArgumentException $exception) {
                $existing = ManualSaleService::existingSubscription($pdo, $parsed['panel'], $parsed['username']);
                if ($existing !== null) {
                    $renewHint = $existing;
                }
                throw $exception;
            }
            $_SESSION['fx_ledger_notice'] = $placed['state'] === 'delivered'
                ? 'سفارش ثبت و تحویل شد و در دفتر کل ثبت گردید.'
                : 'سفارش ثبت شد ولی تحویل هنوز تأیید نشده است؛ تا تحویل موفق ثبت مالی انجام نمی‌شود.';
            $ledgerGo(['tab' => 'sale', 'order' => $placed['id']]);
        } elseif ($action === 'submit_renew') {
            $parsed = ManualSalesWeb::parseRenewInput($_POST);
            $placed = ManualSaleService::renew($pdo, $provider(), $adminId, $parsed);
            $_SESSION['fx_ledger_notice'] = $placed['state'] === 'delivered'
                ? 'تمدید ثبت و تحویل شد و در دفتر کل ثبت گردید.'
                : 'تمدید ثبت شد ولی تحویل هنوز تأیید نشده است.';
            $ledgerGo(['tab' => 'renew', 'order' => $placed['id']]);
        } elseif ($action === 'change_price') {
            $targetOrder = ManualSales::validId($postValue('order_id')) ? ManualSales::find($pdo, $postValue('order_id')) : null;
            if ($targetOrder === null) {
                throw new InvalidArgumentException('سفارش پیدا نشد.');
            }
            $parsed = ManualSalesWeb::parsePriceInput($_POST);
            ManualSaleService::changePrice($pdo, $adminId, $targetOrder['id'], $parsed['amount'], $parsed['reason'],
                $parsed['command_key'], $parsed['allow_creditor']);
            $_SESSION['fx_ledger_notice'] = 'اصلاح قیمت به‌صورت سطر تعدیل در دفتر کل ثبت شد.';
            $ledgerGo(['tab' => $ledgerTab, 'order' => $targetOrder['id']]);
        } elseif ($action === 'delete_order') {
            $targetOrder = ManualSales::validId($postValue('order_id')) ? ManualSales::find($pdo, $postValue('order_id')) : null;
            if ($targetOrder === null) {
                throw new InvalidArgumentException('سفارش پیدا نشد.');
            }
            $reason = $postValue('reason') !== '' ? $postValue('reason') : 'حذف سفارش';
            $deleted = ManualSaleService::deleteOrder($pdo, $targetOrder['id'], $adminId, $postValue('command_key'), $reason,
                $postValue('confirm_creditor') === '1');
            $_SESSION['fx_ledger_notice'] = 'سفارش حذف و اثر مالی آن با سطر جبرانی برگشت خورد.';
            $person = $deleted['order']['person_id'] ?? null;
            $ledgerGo($person ? ['tab' => 'sale', 'person' => $person] : ['tab' => 'sale']);
        } else {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    }
    if ($orderId !== '') {
        $order = ManualSales::validId($orderId) ? ManualSales::find($pdo, $orderId, includeDeleted: true) : null;
        if ($order === null) {
            throw new InvalidArgumentException('سفارش دستی پیدا نشد.');
        }
        $orderPerson = $order['person_id'] ? ManualPeople::person($pdo, (string) $order['person_id']) : null;
    } elseif ($ledgerTab === 'sale') {
        $ledgerPanels = ManualSaleProvisioning::panels($pdo);
        if ($personId !== '') {
            $selectedPerson = ManualPeople::person($pdo, $personId);
            if ($selectedPerson === null) {
                throw new InvalidArgumentException('پروندهٔ مشتری پیدا نشد.');
            }
        } else {
            $directory = ManualPeople::directory($pdo, $personTerm, 'all', 'debt', 1, 8);
        }
    } elseif ($ledgerTab === 'renew') {
        if ($subscriptionId !== '') {
            $selectedSubscription = ManualSales::validId($subscriptionId) ? ManualSales::subscription($pdo, $subscriptionId) : null;
            if ($selectedSubscription === null) {
                throw new InvalidArgumentException('اشتراک پیدا نشد.');
            }
            $selectedSubscription['person_id'] = $selectedSubscription['person_id'] ?? null;
            if (empty($selectedSubscription['person_id']) && $selectedSubscription['id'] !== '') {
                $selectedSubscription['owner'] = ManualPeople::person($pdo, ManualPeople::ownerForSubscription($pdo, $selectedSubscription['id'], $adminId));
            } else {
                $selectedSubscription['owner'] = ManualPeople::person($pdo, (string) $selectedSubscription['person_id']);
            }
            $selectedSubscription['person_id'] = $selectedSubscription['owner']['id'] ?? null;
        } else {
            $subscriptionSearch = ManualSaleService::searchSubscriptions($pdo, $subscriptionTerm, $page, 8);
        }
    } elseif ($ledgerTab === 'report') {
        $report = ManualLedger::report($pdo);
    }
} catch (InvalidArgumentException $exception) {
    $ledgerError = $exception->getMessage();
} catch (Throwable $exception) {
    error_log('[manual ledger web] ' . $exception::class . ' ' . $exception->getCode());
    $ledgerError = 'درخواست کامل نشد. دوباره تلاش کنید.';
}
$ledgerNotice = $_SESSION['fx_ledger_notice'] ?? $ledgerNotice;
unset($_SESSION['fx_ledger_notice']);
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>فروش دستی مدیریت | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <link rel="stylesheet" href="css/manual-sales.css?v=9">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw ms-workspace">
    <header class="aw-page-title">
        <h1>فروش دستی مدیریت</h1>
        <div class="aw-filter__actions">
            <a class="btn btn-outline" href="manual_sales_people.php">پرونده مشتریان</a>
            <a class="btn btn-outline" href="reports.php?tab=manual_sales">گزارش فروش دستی</a>
            <a class="btn btn-outline" href="index.php">بازگشت</a>
        </div>
    </header>
    <nav class="aw-tabs" aria-label="بخش‌های فروش دستی">
        <?php foreach ($ledgerTabs as $key => $label): ?>
            <a href="<?= $ledgerE($ledgerUrl(['tab' => $key])) ?>"<?= $key === $ledgerTab && $order === null ? ' aria-current="page"' : '' ?>><?= $ledgerE($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($ledgerError !== ''): ?><div class="aw-notice aw-notice--error" role="alert"><?= $ledgerE($ledgerError) ?></div><?php endif; ?>
    <?php if ($renewHint !== null): ?>
        <div class="aw-notice"><p>این نام اشتراک از قبل وجود دارد. می‌توانید همین اشتراک را تمدید کنید.</p>
            <a class="btn btn-primary" href="<?= $ledgerE($ledgerUrl(['tab' => 'renew', 'subscription' => $renewHint['id']])) ?>">تمدید همین اشتراک</a></div>
    <?php endif; ?>
    <?php if ($ledgerNotice !== null): ?><div class="aw-notice aw-notice--success" role="status"><?= $ledgerE($ledgerNotice) ?></div><?php endif; ?>

    <?php if ($order !== null): ?>
        <?php
        $ledgerStatus = $order['state'] === 'deleted' ? 'deleted' : ManualLedger::orderStatus($pdo, $order);
        $ledgerOrderBalance = $orderPerson !== null ? (int) $orderPerson['debt'] : 0;
        $ledgerOrderAllocated = $order['state'] === 'delivered' ? ManualLedger::orderAllocated($pdo, $order['id']) : 0;
        $ledgerOrderNet = $order['state'] === 'delivered' ? ManualLedger::orderNet($pdo, $order['id']) : 0;
        $ledgerOrderRemaining = $order['state'] === 'delivered' ? ManualLedger::orderRemaining($pdo, $order['id']) : 0;
        $ledgerDeleteNeedsCreditor = $order['state'] === 'delivered'
            && ($ledgerOrderAllocated > 0 || ($ledgerOrderBalance - $ledgerOrderNet) < 0);
        ?>
        <section class="aw-card ms-detail">
            <div class="aw-card__head"><h2>سفارش دستی</h2>
                <span class="ms-state"><?= $ledgerE($order['state'] === 'deleted' ? 'حذف‌شده' : ManualLedger::orderStatusLabel($ledgerStatus)) ?></span></div>
            <dl class="ms-facts">
                <div><dt>نام اشتراک</dt><dd><bdi><?= $ledgerE($order['username']) ?></bdi></dd></div>
                <div><dt>موقعیت</dt><dd><?= $ledgerE($order['panel_name']) ?></dd></div>
                <div><dt>مبلغ سفارش</dt><dd><?= $ledgerE($ledgerMoney($order['amount'])) ?> تومان</dd></div>
                <?php if ($order['state'] === 'delivered' && $order['order_kind'] !== 'debt'): ?>
                    <div><dt>پرداخت تخصیص‌یافته به سفارش</dt><dd><?= $ledgerE($ledgerMoney($ledgerOrderAllocated)) ?> تومان</dd></div>
                    <div><dt>اعتبار شخص</dt><dd><?= $ledgerE($ledgerMoney(ManualLedger::personCredit($ledgerOrderBalance))) ?> تومان</dd></div>
                <?php endif; ?>
                <div><dt>وضعیت تحویل</dt><dd><?= $ledgerE(ManualSales::ORDER_STATES[$order['state']] ?? ($order['state'] === 'deleted' ? 'حذف‌شده' : $order['state'])) ?></dd></div>
                <div><dt>زمان ثبت</dt><dd><?= $ledgerE($ledgerDate($order['created_at'])) ?></dd></div>
                <?php if ($orderPerson !== null): ?><div><dt>پروندهٔ مشتری</dt><dd><a href="<?= $ledgerE($ledgerUrl(['tab' => 'sale', 'person' => $orderPerson['id']])) ?>"><?= $ledgerE($orderPerson['display_name']) ?></a> <small><bdi><?= $ledgerE($orderPerson['id']) ?></bdi></small></dd></div><?php endif; ?>
            </dl>
            <?php if ($order['state'] === 'delivered' && $order['order_kind'] !== 'debt'): ?>
                <?= ManualSalesWeb::creditNotice($ledgerOrderBalance, $ledgerStatus) ?>
                <p class="aw-note">مانده از دفتر کل: <?= $ledgerE($ledgerMoney($ledgerOrderRemaining)) ?> تومان · تخصیص‌یافته: <?= $ledgerE($ledgerMoney($ledgerOrderAllocated)) ?> تومان</p>
                <div class="aw-report-grid">
                    <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['tab' => $ledgerTab, 'order' => $order['id']])) ?>">
                        <?= ManualSalesWeb::csrfField() ?>
                        <input type="hidden" name="_action" value="change_price">
                        <input type="hidden" name="order_id" value="<?= $ledgerE($order['id']) ?>">
                        <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                        <h2>اصلاح قیمت سفارش</h2>
                        <label class="aw-field">مبلغ جدید (تومان)<input name="amount" inputmode="numeric" value="<?= (int) $order['amount'] ?>" required></label>
                        <label class="aw-field">دلیل اصلاح<input name="reason" maxlength="250" required></label>
                        <label class="aw-field"><input type="checkbox" name="confirm_creditor" value="1"> در صورت کاهش قیمت به زیر پرداخت‌ها یا بستانکار شدن حساب، تأیید صریح می‌کنم</label>
                        <footer><button class="btn btn-outline" type="submit">ثبت اختلاف در دفتر کل</button></footer>
                    </form>
                    <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['tab' => $ledgerTab, 'order' => $order['id']])) ?>">
                        <?= ManualSalesWeb::csrfField() ?>
                        <input type="hidden" name="_action" value="delete_order">
                        <input type="hidden" name="order_id" value="<?= $ledgerE($order['id']) ?>">
                        <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                        <h2>حذف سفارش</h2>
                        <p class="aw-note">اثر مالی سفارش با سطر جبرانی برمی‌گردد و سرویس روی پنل باقی می‌ماند.</p>
                        <?php if ($ledgerDeleteNeedsCreditor): ?><p class="aw-note">⚠️ با حذف این سفارش حساب مشتری بستانکار می‌شود یا پرداخت تخصیص‌یافته دارد؛ برای ادامه تأیید صریح بستانکار لازم است.</p><?php endif; ?>
                        <label class="aw-field">دلیل حذف<input name="reason" maxlength="250" required></label>
                        <label class="aw-field"><input type="checkbox" name="confirm_creditor" value="1"> تأیید صریح بستانکار شدن حساب</label>
                        <footer><button class="btn ms-danger" type="submit">تأیید حذف سفارش</button></footer>
                    </form>
                </div>
            <?php elseif (in_array($order['state'], ['review', 'provisioning'], true)): ?>
                <p class="aw-note"><?= $ledgerE(ManualSaleProvisioning::reviewMessage($order) ?? 'تحویل هنوز تأیید نشده است.') ?></p>
            <?php endif; ?>
            <?php if ($orderPerson !== null): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['tab' => 'sale', 'person' => $orderPerson['id']])) ?>">مشاهدهٔ پرونده</a><?php endif; ?>
        </section>
    <?php elseif ($ledgerTab === 'sale' && $selectedPerson !== null): ?>
        <section class="aw-card">
            <h2>مشتری انتخاب‌شده</h2>
            <p><strong><?= $ledgerE($selectedPerson['display_name']) ?></strong> <small>شناسه <bdi><?= $ledgerE($selectedPerson['id']) ?></bdi></small></p>
            <p>بدهی فعلی: <?= $ledgerE($ledgerMoney($selectedPerson['debt'])) ?> تومان <?= (int) $selectedPerson['debt'] < 0 ? '(بستانکار)' : '' ?>
                · تعداد اشتراک: <?= (int) $selectedPerson['subscriptions_count'] ?></p>
            <?= ManualSalesWeb::creditNotice((int) $selectedPerson['debt']) ?>
            <a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['tab' => 'sale'])) ?>">انتخاب مشتری دیگر</a>
        </section>
        <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['tab' => 'sale', 'person' => $selectedPerson['id']])) ?>">
            <?= ManualSalesWeb::csrfField() ?>
            <input type="hidden" name="_action" value="submit_sale">
            <input type="hidden" name="person_id" value="<?= $ledgerE($selectedPerson['id']) ?>">
            <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
            <h2>فروش دستی اشتراک</h2>
            <div class="aw-field-grid">
                <label class="aw-field">نام اشتراک (انگلیسی)<input name="username" dir="ltr" minlength="3" maxlength="32" value="<?= $ledgerE($postValue('username')) ?>" required></label>
                <label class="aw-field">موقعیت<select name="panel" required>
                    <?php foreach ($ledgerPanels as $panel): ?><option value="<?= $ledgerE($panel['code_panel']) ?>"><?= $ledgerE($panel['name_panel']) ?></option><?php endforeach; ?>
                </select></label>
                <label class="aw-field">حجم (گیگابایت)<input name="volume" inputmode="numeric" value="<?= $ledgerE($postValue('volume')) ?>" required></label>
                <label class="aw-field">مدت (روز)<input name="days" inputmode="numeric" value="<?= $ledgerE($postValue('days')) ?>" required></label>
                <label class="aw-field">قیمت (تومان)<input name="price" inputmode="numeric" value="<?= $ledgerE($postValue('price')) ?>" required></label>
            </div>
            <?php if ($ledgerPanels === []): ?><p class="aw-note">موقعیت فعال سازگار برای صدور در دسترس نیست.</p><?php endif; ?>
            <footer><button class="btn btn-primary" type="submit"<?= $ledgerPanels === [] ? ' disabled' : '' ?>>تأیید و ایجاد اشتراک</button></footer>
        </form>
    <?php elseif ($ledgerTab === 'sale'): ?>
        <?php if ($ledgerNotice === null && $ledgerError === '' && $personId === '' && $personTerm === ''): ?>
            <p class="aw-note">برای فروش دستی، ابتدا مشتری را جست‌وجو یا شخص جدید بسازید.</p>
        <?php endif; ?>
        <form class="aw-card aw-filter" method="get" action="manual_sales.php">
            <input type="hidden" name="tab" value="sale">
            <label class="aw-field">جست‌وجوی شخص (نام، شناسه یا اعداد فارسی)
                <input name="q" type="search" maxlength="120" value="<?= $ledgerE($personTerm) ?>" placeholder="نام مشتری"></label>
            <button class="btn btn-primary" type="submit">جست‌وجو</button>
            <?php if ($personTerm !== ''): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['tab' => 'sale'])) ?>">پاک‌کردن</a><?php endif; ?>
        </form>
        <?php if ($similarPeople !== []): ?>
            <?= ManualSalesWeb::similarWarning($similarPeople) ?>
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['tab' => 'sale'])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="create_person">
                <input type="hidden" name="name" value="<?= $ledgerE($pendingPersonName) ?>">
                <input type="hidden" name="create_token" value="<?= $ledgerE($pendingCreateToken) ?>">
                <input type="hidden" name="confirm_similar" value="1">
                <p>نام «<?= $ledgerE($pendingPersonName) ?>» مشابه پرونده‌های بالا است. اگر شخص جدیدی است، پروندهٔ مستقل بسازید.</p>
                <footer><button class="btn btn-primary" type="submit">ساخت پروندهٔ مستقل جدید</button></footer>
            </form>
        <?php endif; ?>
        <?php if ($directory !== null): ?>
            <section class="aw-card">
                <div class="aw-card__head"><h2>نتیجهٔ جست‌وجوی مشتری</h2></div>
                <?php if ($directory['items'] === []): ?><p class="aw-note">مشتری‌ای با این عبارت پیدا نشد. می‌توانید شخص جدید بسازید.</p><?php endif; ?>
                <ul class="ms-dossier-list">
                    <?php foreach ($directory['items'] as $person): ?>
                        <li><a href="<?= $ledgerE($ledgerUrl(['tab' => 'sale', 'person' => $person['id']])) ?>">
                            <span><strong><?= $ledgerE($person['display_name']) ?></strong>
                                <small>شناسه <bdi><?= $ledgerE($person['id']) ?></bdi> · اشتراک: <?= (int) $person['subscriptions'] ?></small></span>
                            <span><?= $ledgerE($ledgerMoney($person['debt'])) ?> تومان <?= (int) $person['debt'] < 0 ? 'بستانکار' : '' ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>
        <details class="aw-card aw-detail"<?= $personTerm === '' ? ' open' : '' ?>>
            <summary>ساخت شخص جدید</summary>
            <form class="aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['tab' => 'sale'])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="create_person">
                <input type="hidden" name="create_token" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                <label class="aw-field">نام مشتری<input name="name" maxlength="120" required value="<?= $ledgerE($similarPeople === [] ? $pendingPersonName : '') ?>"></label>
                <p class="aw-note">نام‌های مشابه ادغام خودکار نمی‌شوند و فقط هشدار داده می‌شود.</p>
                <button class="btn btn-primary" type="submit">ساخت پرونده</button>
            </form>
        </details>
    <?php elseif ($ledgerTab === 'renew' && $selectedSubscription !== null): ?>
        <section class="aw-card">
            <h2>اشتراک انتخاب‌شده</h2>
            <p><strong><bdi><?= $ledgerE($selectedSubscription['username']) ?></bdi></strong> · <?= $ledgerE($selectedSubscription['panel_name']) ?></p>
            <?php if (!empty($selectedSubscription['owner'])): ?><p>مشتری: <?= $ledgerE($selectedSubscription['owner']['display_name']) ?> <small><bdi><?= $ledgerE($selectedSubscription['owner']['id']) ?></bdi></small></p>
                <?= ManualSalesWeb::creditNotice((int) ($selectedSubscription['owner']['debt'] ?? 0)) ?><?php endif; ?>
            <a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['tab' => 'renew'])) ?>">انتخاب اشتراک دیگر</a>
        </section>
        <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['tab' => 'renew', 'subscription' => $selectedSubscription['id']])) ?>">
            <?= ManualSalesWeb::csrfField() ?>
            <input type="hidden" name="_action" value="submit_renew">
            <input type="hidden" name="subscription_id" value="<?= $ledgerE($selectedSubscription['id']) ?>">
            <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
            <h2>تمدید دستی</h2>
            <div class="aw-field-grid">
                <label class="aw-field">حجم (گیگابایت)<input name="volume" inputmode="numeric" required></label>
                <label class="aw-field">مدت (روز)<input name="days" inputmode="numeric" required></label>
                <label class="aw-field">قیمت (تومان)<input name="price" inputmode="numeric" required></label>
            </div>
            <p class="aw-note">دوره و حجم تازه جایگزین ماندهٔ قبلی می‌شوند و لینک اشتراک حفظ می‌شود.</p>
            <footer><button class="btn btn-primary" type="submit">تأیید و تمدید</button></footer>
        </form>
    <?php elseif ($ledgerTab === 'renew'): ?>
        <form class="aw-card aw-filter" method="get" action="manual_sales.php">
            <input type="hidden" name="tab" value="renew">
            <label class="aw-field">جست‌وجوی اشتراک (نام اشتراک یا نام شخص)
                <input name="q" type="search" maxlength="120" value="<?= $ledgerE($subscriptionTerm) ?>" required></label>
            <button class="btn btn-primary" type="submit">جست‌وجو</button>
        </form>
        <section class="aw-card">
            <h2>انتخاب اشتراک برای تمدید</h2>
            <?php if ($subscriptionSearch === null || $subscriptionSearch['items'] === []): ?>
                <p class="aw-note">اشتراکی با این عبارت پیدا نشد.</p>
            <?php else: ?>
                <ul class="ms-dossier-list">
                    <?php foreach ($subscriptionSearch['items'] as $subscription): ?>
                        <li><a href="<?= $ledgerE($ledgerUrl(['tab' => 'renew', 'subscription' => $subscription['id']])) ?>">
                            <span><strong><bdi><?= $ledgerE($subscription['username']) ?></bdi></strong>
                                <small><?= $ledgerE($subscription['panel_name']) ?> · <?= $ledgerE($subscription['person_name'] ?? 'بدون پرونده') ?></small></span>
                            <?= $ledgerE($ledgerMoney($subscription['person_debt'] ?? 0)) ?> تومان
                        </a></li>
                    <?php endforeach; ?>
                </ul>
                <nav class="ms-pagination" aria-label="صفحه‌بندی">
                    <?php if ($subscriptionSearch['page'] > 1): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['tab' => 'renew', 'q' => $subscriptionTerm, 'page' => $subscriptionSearch['page'] - 1])) ?>">قبلی</a><?php endif; ?>
                    <?php if ($subscriptionSearch['more']): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['tab' => 'renew', 'q' => $subscriptionTerm, 'page' => $subscriptionSearch['page'] + 1])) ?>">بعدی</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php elseif ($ledgerTab === 'report' && $report !== null): ?>
        <?= ManualSalesWeb::threeNumbers($report) ?>
        <section class="aw-card">
            <h2>توضیح گزارش</h2>
            <p class="aw-note">فروش تحویل‌شده فقط charge و برگشت آن را می‌شمارد، وصول خالص پرداخت‌ها و برگشت آن‌هاست و بدهی جمع کل دفتر کل همهٔ اشخاص است. بدهی اولیه و تعدیل‌های دستی باعث تفاوت این سه عدد می‌شوند.</p>
            <a class="btn btn-outline" href="manual_sales_people.php">مشاهدهٔ جدول اشخاص</a>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
