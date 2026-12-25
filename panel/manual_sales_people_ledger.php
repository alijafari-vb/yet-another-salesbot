<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualSaleReceipts;
use Faoxima\Admin\Reporting\ManualSaleService;
use Faoxima\Admin\Reporting\ManualSalesWeb;
use Faoxima\Admin\Reporting\ManualSales;

if (!isset($pdo, $actorId, $input)) {
    header('Location: manual_sales_people.php', true, 303);
    exit;
}
$getValue = static fn (string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$postValue = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
$ledgerE = static fn ($value): string => ManualSalesWeb::escape($value);
$ledgerMoney = static fn ($value): string => ManualSalesWeb::money($value);
$ledgerDate = static fn ($timestamp): string => $timestamp ? jdate('Y/m/d H:i', (int) $timestamp) : '—';
$ledgerUrl = static fn (array $args = []): string => 'manual_sales_people.php' . ($args ? '?' . http_build_query($args) : '');
$ledgerGo = static function (array $args = []): never {
    header('Location: manual_sales_people.php' . ($args ? '?' . http_build_query($args) : ''), true, 303);
    exit;
};
$ledgerNotice = $_SESSION['fx_ledger_people_notice'] ?? null;
unset($_SESSION['fx_ledger_people_notice']);
$ledgerError = '';
$personTerm = mb_substr($getValue('q'), 0, 120, 'UTF-8');
$balanceFilter = $getValue('balance');
if (!in_array($balanceFilter, ['all', 'debtors', 'creditors', 'settled'], true)) {
    $balanceFilter = 'all';
}
$sort = $getValue('sort');
if (!in_array($sort, ['name', 'name_desc', 'debt', 'debt_asc', 'subscriptions', 'subscriptions_asc'], true)) {
    $sort = 'name';
}
$page = max(1, min(9999, (int) $getValue('page')));
$personId = $getValue('person');
$eventsPage = max(1, min(9999, (int) $getValue('events')));
$kindFilter = $getValue('kind');
if ($kindFilter !== '' && !isset(ManualLedger::KINDS[$kindFilter])) {
    $kindFilter = '';
}
$profile = null;
$subscriptions = [];
$orders = null;
$transactions = null;
$directory = null;
$similarPeople = [];
$pendingPersonName = '';
$pendingCreateToken = '';
$report = null;
try {
    \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $action = $postValue('_action');
        if ($action === 'record_payment' && $personId !== '') {
            $parsed = ManualSalesWeb::parsePaymentInput($_POST);
            $result = ManualSaleService::recordPayment($pdo, $actorId, $personId, $parsed['amount'], $parsed['command_key'],
                $parsed['order_id'], $parsed['reason'], $parsed['method']);
            $_SESSION['fx_ledger_people_notice'] = !$result['created']
                ? 'این درخواست قبلاً ثبت شده است؛ تغییر دوباره‌ای اعمال نشد.'
                : ('پرداخت ثبت شد.' . ((int) $result['credit'] > 0
                    ? ' مبلغ ' . $ledgerMoney($result['credit']) . ' تومان به اعتبار (بستانکار) شخص اضافه شد.' : ''));
            $ledgerGo(['person' => $personId] + array_filter(['q' => $personTerm, 'balance' => $balanceFilter !== 'all' ? $balanceFilter : '',
                'sort' => $sort !== 'name' ? $sort : '', 'page' => $page > 1 ? $page : '']));
        }
        if ($action === 'reverse_payment' && $personId !== '') {
            $paymentId = $postValue('payment_id');
            $reason = $postValue('reason');
            $result = ManualSaleService::reversePayment($pdo, $actorId, $paymentId, $postValue('command_key'), $reason);
            $_SESSION['fx_ledger_people_notice'] = $result['created']
                ? 'برگشت پرداخت ثبت شد و تخصیص‌ها برگشت خوردند.' : 'این درخواست قبلاً ثبت شده است.';
            $ledgerGo(['person' => $personId]);
        }
        if ($action === 'adjust' && $personId !== '') {
            $parsed = ManualSalesWeb::parseAdjustInput($_POST);
            $result = ManualSaleService::adjust($pdo, $actorId, $personId, $parsed['kind'], $parsed['amount'],
                $parsed['reason'], $parsed['command_key'], $parsed['allow_creditor']);
            $_SESSION['fx_ledger_people_notice'] = !$result['created']
                ? 'این درخواست قبلاً ثبت شده است؛ تغییر دوباره‌ای اعمال نشد.'
                : ('تعدیل دستی ثبت شد.' . (!empty($result['creditor']) ? ' حساب شخص اکنون بستانکار است.' : ''));
            $ledgerGo(['person' => $personId]);
        }
        if ($action === 'rename_person' && $personId !== '') {
            ManualPeople::rename($pdo, $personId, $postValue('name'), $actorId);
            $_SESSION['fx_ledger_people_notice'] = 'نام پرونده به‌روزرسانی شد.';
            $ledgerGo(['person' => $personId]);
        }
        if ($action === 'transfer_subscription' && $personId !== '') {
            ManualPeople::transferSubscription($pdo, $postValue('subscription_id'), $postValue('to_person_id'),
                $actorId, $postValue('reason'), $postValue('command_key'));
            $_SESSION['fx_ledger_people_notice'] = 'مالکیت اشتراک منتقل شد؛ بدهی سفارش‌های قبلی نزد شخص قبلی می‌ماند.';
            $ledgerGo(['person' => $personId]);
        }
        if ($action === 'create_person' && $personId === '') {
            $pendingPersonName = $postValue('name');
            $pendingCreateToken = $postValue('create_token');
            if ($pendingCreateToken === '') {
                throw new InvalidArgumentException('فرم منقضی شده است. دوباره تلاش کنید.');
            }
            $similarPeople = ManualPeople::similar($pdo, $pendingPersonName);
            if ($similarPeople === [] || $postValue('confirm_similar') === '1') {
                $person = ManualPeople::create($pdo, $pendingPersonName, $actorId, 'web:person:' . $pendingCreateToken);
                $_SESSION['fx_ledger_people_notice'] = 'پروندهٔ مشتری ایجاد شد.';
                $ledgerGo(['person' => $person['id']]);
            }
        }
        if (!in_array($action, ['create_person'], true)) {
            throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
        }
    }
    if ($personId !== '') {
        $profile = ManualPeople::person($pdo, $personId);
        if ($profile === null) {
            http_response_code(404);
            throw new InvalidArgumentException('پروندهٔ مشتری پیدا نشد.');
        }
        $subscriptions = ManualPeople::subscriptions($pdo, $personId);
        $orders = ManualPeople::orders($pdo, $personId, 1, 8);
        $transactions = ManualLedger::transactions($pdo, $personId, $kindFilter, $eventsPage, 8);
    } else {
        $directory = ManualPeople::directory($pdo, $personTerm, $balanceFilter, $sort, $page, 8);
        $report = ManualLedger::report($pdo);
    }
} catch (InvalidArgumentException $exception) {
    $ledgerError = $exception->getMessage();
    if ($personId !== '' && $profile === null) {
        $profile = null;
    }
} catch (Throwable $exception) {
    error_log('[manual ledger people web] ' . $exception::class . ' ' . $exception->getCode());
    $ledgerError = 'درخواست کامل نشد. دوباره تلاش کنید.';
}
$ledgerNotice = $_SESSION['fx_ledger_people_notice'] ?? $ledgerNotice;
unset($_SESSION['fx_ledger_people_notice']);
$directoryArgs = array_filter(['q' => $personTerm, 'balance' => $balanceFilter !== 'all' ? $balanceFilter : '',
    'sort' => $sort !== 'name' ? $sort : '', 'page' => $page > 1 ? $page : '']);
$unreversedPayments = [];
if ($profile !== null) {
    $statement = $pdo->prepare("SELECT p.id, p.amount, p.occurred_at, p.reason FROM admin_manual_ledger p
        WHERE p.person_id=? AND p.kind='payment' AND NOT EXISTS (SELECT 1 FROM admin_manual_ledger r
            WHERE r.reverses_id=p.id AND r.kind='payment_reversal')
        ORDER BY p.occurred_at DESC, p.id DESC");
    $statement->execute([$profile['id']]);
    $unreversedPayments = $statement->fetchAll(PDO::FETCH_ASSOC);
    $openOrders = ManualPeople::openOrders($pdo, $profile['id']);
} else {
    $openOrders = [];
}
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>پرونده مشتریان | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <link rel="stylesheet" href="css/manual-sales.css?v=9">
    <script src="js/theme.js?v=contrast1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw ms-workspace ms-dossier">
    <header class="aw-page-title">
        <div>
            <h1><?= $profile !== null ? $ledgerE($profile['display_name']) : 'پرونده مشتریان' ?></h1>
            <?php if ($profile !== null): ?><p>شناسه پرونده <bdi><?= $ledgerE($profile['id']) ?></bdi></p><?php endif; ?>
        </div>
        <div class="aw-filter__actions">
            <a class="btn btn-outline" href="manual_sales.php">فروش دستی</a>
            <a class="btn btn-outline" href="<?= $ledgerE($profile !== null ? $ledgerUrl($directoryArgs) : 'index.php') ?>"><?= $profile !== null ? 'فهرست مشتریان' : 'بازگشت' ?></a>
        </div>
    </header>
    <?php if ($ledgerError !== ''): ?><div class="aw-notice aw-notice--error" role="alert"><?= $ledgerE($ledgerError) ?></div><?php endif; ?>
    <?php if ($ledgerNotice !== null): ?><div class="aw-notice aw-notice--success" role="status"><?= $ledgerE($ledgerNotice) ?></div><?php endif; ?>

    <?php if ($profile === null): ?>
        <?php if ($report !== null): ?>
            <?= ManualSalesWeb::threeNumbers($report) ?>
        <?php endif; ?>
        <section class="aw-card">
            <div class="aw-card__head">
                <div><h2>جدول اشخاص</h2><p>نام / تعداد اشتراک‌های فعلی / بدهی</p></div>
                <nav class="aw-tabs ms-filters" aria-label="فیلتر بدهی">
                    <?php foreach (['all' => 'همه', 'debtors' => 'بدهکاران', 'creditors' => 'بستانکاران', 'settled' => 'تسویه‌شده'] as $key => $label): ?>
                        <a href="<?= $ledgerE($ledgerUrl(array_filter(['q' => $personTerm, 'balance' => $key !== 'all' ? $key : '',
                            'sort' => $sort !== 'name' ? $sort : '']))) ?>"<?= $balanceFilter === $key ? ' aria-current="page"' : '' ?>><?= $ledgerE($label) ?></a>
                    <?php endforeach; ?>
                </nav>
            </div>
            <form class="aw-filter" method="get" action="manual_sales_people.php">
                <?php if ($balanceFilter !== 'all'): ?><input type="hidden" name="balance" value="<?= $ledgerE($balanceFilter) ?>"><?php endif; ?>
                <?php if ($sort !== 'name'): ?><input type="hidden" name="sort" value="<?= $ledgerE($sort) ?>"><?php endif; ?>
                <label class="aw-field">نام، شناسه یا اعداد فارسی <input name="q" type="search" maxlength="120" value="<?= $ledgerE($personTerm) ?>"></label>
                <button class="btn btn-primary" type="submit">جست‌وجو</button>
                <?php if ($personTerm !== '' || $balanceFilter !== 'all' || $sort !== 'name'): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl()) ?>">پاک‌کردن</a><?php endif; ?>
            </form>
            <nav class="aw-tabs ms-filters" aria-label="مرتب‌سازی">
                <?php foreach (['name' => 'نام', 'debt' => 'بیشترین بدهی', 'debt_asc' => 'کمترین بدهی', 'subscriptions' => 'تعداد اشتراک'] as $key => $label): ?>
                    <a href="<?= $ledgerE($ledgerUrl(array_filter(['q' => $personTerm, 'balance' => $balanceFilter !== 'all' ? $balanceFilter : '',
                        'sort' => $key]))) ?>"<?= $sort === $key ? ' aria-current="page"' : '' ?>><?= $ledgerE($label) ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($directory !== null): ?>
                <?= ManualSalesWeb::peopleTable($directory, $directoryArgs) ?>
                <nav class="ms-pagination" aria-label="صفحه‌بندی">
                    <?php if ($directory['page'] > 1): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['page' => $directory['page'] - 1] + $directoryArgs)) ?>">قبلی</a><?php endif; ?>
                    <?php if ($directory['more']): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['page' => $directory['page'] + 1] + $directoryArgs)) ?>">بعدی</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
        <?php if ($similarPeople !== []): ?>
            <?= ManualSalesWeb::similarWarning($similarPeople) ?>
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl()) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="create_person">
                <input type="hidden" name="name" value="<?= $ledgerE($pendingPersonName) ?>">
                <input type="hidden" name="create_token" value="<?= $ledgerE($pendingCreateToken) ?>">
                <input type="hidden" name="confirm_similar" value="1">
                <p>نام «<?= $ledgerE($pendingPersonName) ?>» مشابه پرونده‌های بالا است. پرونده‌ها ادغام نمی‌شوند.</p>
                <button class="btn btn-primary" type="submit">ساخت پروندهٔ مستقل جدید</button>
            </form>
        <?php endif; ?>
        <details class="aw-card aw-detail"<?= $personTerm === '' ? '' : ' open' ?>>
            <summary>ساخت پروندهٔ مشتری</summary>
            <form class="aw-form" method="post" action="<?= $ledgerE($ledgerUrl()) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="create_person">
                <input type="hidden" name="create_token" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                <label class="aw-field">نام مشتری <input name="name" maxlength="120" required value="<?= $ledgerE($similarPeople === [] ? $pendingPersonName : '') ?>"></label>
                <button class="btn btn-primary" type="submit">ایجاد پروندهٔ مستقل</button>
            </form>
        </details>
    <?php else: ?>
        <dl class="ms-dossier-totals" aria-label="خلاصهٔ حساب شخص">
            <div class="aw-card<?= (int) $profile['debt'] < 0 ? ' ms-dossier-balance' : '' ?>">
                <dt><?= (int) $profile['debt'] < 0 ? 'بستانکار' : 'بدهی' ?></dt>
                <dd><bdi><?= $ledgerE($ledgerMoney($profile['debt'])) ?></bdi> <small>تومان</small></dd>
            </div>
            <div class="aw-card"><dt>تعداد اشتراک فعلی</dt><dd><?= (int) $profile['subscriptions_count'] ?></dd></div>
            <div class="aw-card"><dt>یادداشت</dt><dd><?= $ledgerE($profile['note'] !== '' ? $profile['note'] : '—') ?></dd></div>
        </dl>
        <?php if ((int) $profile['needs_naming'] === 1): ?>
            <div class="aw-notice"><p>این پرونده در مهاجرت بدون نام معتبر ساخته شده و نیازمند نام‌گذاری است.</p></div>
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="rename_person">
                <label class="aw-field">نام واقعی مشتری <input name="name" maxlength="120" required></label>
                <button class="btn btn-primary" type="submit">ثبت نام پرونده</button>
            </form>
        <?php endif; ?>
        <div class="aw-report-grid">
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="record_payment">
                <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                <h2>ثبت پرداخت</h2>
                <label class="aw-field">مبلغ (تومان)<input name="amount" inputmode="numeric" required></label>
                <label class="aw-field">ارجاع به سفارش
                    <select name="order_id">
                        <option value="">بدون ارجاع (تخصیص FIFO به قدیمی‌ترین سفارش باز)</option>
                        <?php foreach ($openOrders as $openOrder): ?>
                            <option value="<?= $ledgerE($openOrder['id']) ?>"><?= $ledgerE($openOrder['username']) ?> · مانده <?= $ledgerE($ledgerMoney($openOrder['remaining'])) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="aw-field">روش دریافت
                    <select name="method">
                        <?php foreach (ManualSaleReceipts::METHODS as $key => $label): ?><option value="<?= $ledgerE($key) ?>"><?= $ledgerE($label) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="aw-field">توضیح یا شمارهٔ پیگیری <input name="reason" maxlength="250"></label>
                <footer><button class="btn btn-primary" type="submit">ثبت پرداخت</button></footer>
            </form>
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="adjust">
                <input type="hidden" name="kind" value="manual_decrease">
                <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                <h2>کاهش دستی بدهی</h2>
                <label class="aw-field">مبلغ (تومان)<input name="amount" inputmode="numeric" required></label>
                <label class="aw-field">دلیل (اجباری)<input name="reason" maxlength="250" required></label>
                <label class="aw-field"><input type="checkbox" name="allow_creditor" value="1"> تأیید صریح بستانکار شدن حساب</label>
                <footer><button class="btn btn-primary" type="submit">ثبت کاهش دستی</button></footer>
            </form>
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="adjust">
                <input type="hidden" name="kind" value="manual_increase">
                <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                <h2>افزایش دستی بدهی</h2>
                <label class="aw-field">مبلغ (تومان)<input name="amount" inputmode="numeric" required></label>
                <label class="aw-field">دلیل (اجباری)<input name="reason" maxlength="250" required></label>
                <footer><button class="btn btn-primary" type="submit">ثبت افزایش دستی</button></footer>
            </form>
            <?php if ($unreversedPayments !== []): ?>
                <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>">
                    <?= ManualSalesWeb::csrfField() ?>
                    <input type="hidden" name="_action" value="reverse_payment">
                    <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                    <h2>برگشت پرداخت</h2>
                    <label class="aw-field">پرداخت
                        <select name="payment_id" required>
                            <?php foreach ($unreversedPayments as $payment): ?>
                                <option value="<?= $ledgerE($payment['id']) ?>"><?= $ledgerE($ledgerDate($payment['occurred_at'])) ?> · <?= $ledgerE($ledgerMoney(-(int) $payment['amount'])) ?> تومان</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="aw-field">دلیل برگشت <input name="reason" maxlength="250" required></label>
                    <footer><button class="btn ms-danger" type="submit">ثبت برگشت پرداخت</button></footer>
                </form>
            <?php endif; ?>
        </div>
        <div class="ms-dossier-grid">
            <section class="aw-card">
                <div class="aw-card__head"><h2>اشتراک‌های فعلی</h2></div>
                <?php if ($subscriptions === []): ?><p class="aw-note">اشتراک فعلی به این پرونده وصل نیست.</p><?php endif; ?>
                <ul class="ms-dossier-list">
                    <?php foreach ($subscriptions as $subscription): ?>
                        <li><a href="<?= $ledgerE('manual_sales.php?' . http_build_query(['tab' => 'renew', 'subscription' => $subscription['id']])) ?>">
                            <span><strong><bdi><?= $ledgerE($subscription['username']) ?></bdi></strong><small><?= $ledgerE($subscription['panel_name']) ?></small></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <section class="aw-card">
                <div class="aw-card__head"><h2>سفارش‌ها</h2></div>
                <?php if ($orders === null || $orders['items'] === []): ?><p class="aw-note">سفارشی برای این شخص ثبت نشده است.</p><?php endif; ?>
                <ul class="ms-dossier-list">
                    <?php foreach (($orders['items'] ?? []) as $item): ?>
                        <li><a href="<?= $ledgerE('manual_sales.php?' . http_build_query(['tab' => 'sale', 'order' => $item['id']])) ?>">
                            <span><strong><bdi><?= $ledgerE($item['username']) ?></bdi></strong><small><?= $ledgerE(ManualSales::kindLabel($item)) ?></small></span>
                            <span><?= $ledgerE($ledgerMoney($item['amount'])) ?> تومان · <?= $ledgerE($item['status_label']) ?></span>
                        </a></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>
        <?php if ($subscriptions !== []): ?>
            <form class="aw-card aw-form" method="post" action="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>">
                <?= ManualSalesWeb::csrfField() ?>
                <input type="hidden" name="_action" value="transfer_subscription">
                <input type="hidden" name="command_key" value="<?= $ledgerE(bin2hex(random_bytes(16))) ?>">
                <h2>انتقال مالکیت اشتراک</h2>
                <p class="aw-note">بدهی سفارش‌های قبلی نزد شخص فعلی می‌ماند و سفارش‌های بعدی به شخص جدید می‌خورد.</p>
                <label class="aw-field">اشتراک
                    <select name="subscription_id" required>
                        <?php foreach ($subscriptions as $subscription): ?><option value="<?= $ledgerE($subscription['id']) ?>"><?= $ledgerE($subscription['username']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="aw-field">شناسهٔ پروندهٔ مقصد <input name="to_person_id" dir="ltr" maxlength="16" required></label>
                <label class="aw-field">علت انتقال <input name="reason" maxlength="250" required></label>
                <footer><button class="btn btn-outline" type="submit">ثبت انتقال</button></footer>
            </form>
        <?php endif; ?>
        <section class="aw-card">
            <div class="aw-card__head"><h2>گردش حساب</h2></div>
            <nav class="aw-tabs ms-filters" aria-label="فیلتر نوع رخداد">
                <a href="<?= $ledgerE($ledgerUrl(['person' => $profile['id']])) ?>"<?= $kindFilter === '' ? ' aria-current="page"' : '' ?>>همه</a>
                <?php foreach (ManualLedger::KINDS as $key => $label): ?>
                    <a href="<?= $ledgerE($ledgerUrl(['person' => $profile['id'], 'kind' => $key])) ?>"<?= $kindFilter === $key ? ' aria-current="page"' : '' ?>><?= $ledgerE($label) ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($transactions !== null): ?>
                <?= ManualSalesWeb::ledgerTable($transactions, $ledgerDate) ?>
                <nav class="ms-pagination" aria-label="صفحه‌بندی گردش حساب">
                    <?php if ($transactions['page'] > 1): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['person' => $profile['id'], 'events' => $transactions['page'] - 1, 'kind' => $kindFilter])) ?>">قبلی</a><?php endif; ?>
                    <?php if ($transactions['more']): ?><a class="btn btn-outline" href="<?= $ledgerE($ledgerUrl(['person' => $profile['id'], 'events' => $transactions['page'] + 1, 'kind' => $kindFilter])) ?>">بعدی</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
