<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Admin\Reporting\ManualSubscriptionRename as Rename;
use Faoxima\Admin\Reporting\RebeccaInventory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Telegram\Support\InfoCardRenderer;
use Faoxima\Telegram\Support\QrAndKeys;

require_once dirname(__DIR__) . '/src/bootstrap.php';
Csrf::fx_session_start();
require_once dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/lib/ad_boot.php';
$admin = Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
$adminId = (string) $admin['id_admin'];
header('Referrer-Policy: no-referrer');
require_once dirname(__DIR__) . '/jdf.php';

$tabs = ['subscriptions' => 'اشتراک‌های دستی', 'orders' => 'سفارش‌های دستی', 'sale' => 'فروش دستی', 'renew' => 'تمدید دستی', 'attach' => 'افزودن به فروش دستی'];
$tabIcons = ['subscriptions' => 'package', 'orders' => 'receipt', 'sale' => 'plus', 'renew' => 'refresh', 'attach' => 'link'];
$filterIcons = ['paid' => '✅', 'unpaid' => '❌', 'renew' => '🔄', 'sale' => '🆕', 'debt' => '🧾', 'review' => '🧰'];
$input = static fn (array $source, string $key): string => is_string($source[$key] ?? null) ? trim($source[$key]) : '';
$targetIdentity = static function (array $candidate): array {
    $key = $candidate['key'];
    // The local candidate's display ID falls back to its ledger ID.
    // An invoice candidate's display ID belongs to the invoice, never to the provider.
    if (ManualSales::validId($key)) {
        return ['id' => $key, 'provider_id' => $candidate['id'] !== $key ? $candidate['id'] : null];
    }
    return ['provider_id' => str_starts_with($key, 'rebecca:') ? $candidate['id'] : null];
};
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn ($value): string => Pagination::fx_persian_num(number_format((int) $value));
$ledgerAmount = static fn ($value): string => Pagination::fx_persian_num(ManualSales::formatAmount((string) $value));
$date = static fn ($ts): string => $ts ? jdate('Y/m/d H:i', (int) $ts) : '—';
$url = static fn (array $args = []): string => 'manual_sales.php' . ($args ? '?' . http_build_query($args) : '');
$go = static function (array $args = []) use ($url): never {
    header('Location: ' . $url($args), true, 303);
    exit;
};
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$provider = static function (): ManagePanel {
    require_once dirname(__DIR__) . '/panels.php';
    return new ManagePanel();
};
$tab = $input($_GET, 'tab');
$tab = isset($tabs[$tab]) ? $tab : 'subscriptions';
$sort = $input($_GET, 'sort');
$hasOrderTable = $tab === 'orders' || ($tab === 'subscriptions' && $input($_GET, 'subscription') !== '');
$sort = in_array($sort, $hasOrderTable ? ManualSales::ORDER_SORTS : ManualSales::SORTS, true) ? $sort : 'recent';
$filter = $input($_GET, 'status');
$filter = isset(ManualSales::FILTERS[$filter]) ? $filter : 'all';
$page = min(9999, max(0, (int) $input($_GET, 'page')));
$eventPage = min(9999, max(0, (int) $input($_GET, 'events')));
$orderId = $input($_GET, 'order');
$subId = $input($_GET, 'subscription');
$lookupKey = $input($_GET, 'lookup');
$previewKey = $input($_GET, 'preview');
$editKey = $input($_GET, 'edit');
$remove = $input($_GET, 'remove');
$fromPerson = $input($_GET, 'from_person');
$personContext = ManualSales::validId($fromPerson) ? ['from_person' => $fromPerson] : [];
$ready = false;
$notice = $_SESSION['fx_manual_notice'] ?? null;
unset($_SESSION['fx_manual_notice']);
$error = '';
$failedRead = null;
$readSection = 'workspace';
$uncertain = false;
$rows = $events = $panels = [];
$orderHref = [];
$order = $sub = $preview = $selected = $live = $qr = $editDraft = null;
$showDelivery = false;
$delivery = null;
$link = null;
$term = '';
$debtOnly = $input($_GET, 'debt') === '1';

try {
    if (!($ready = ManualSales::available($pdo))) {
        throw new InvalidArgumentException('جدول‌های فروش دستی در دسترس نیستند. اگر این بخش هنوز نصب نشده، دستور نصب جدول‌ها را اجرا کنید.');
    }
    $active = static function (array $entries) use ($adminId): array {
        return array_filter($entries, static fn (array $entry): bool => $entry['until'] > time() && $entry['admin'] === $adminId);
    };
    $lookups = $active($_SESSION['fx_manual_lookups'] ?? []);
    $previews = $active($_SESSION['fx_manual_previews'] ?? []);
    if ($lookupKey !== '') {
        $lookup = $lookups[$lookupKey] ?? null;
        if (!$lookup || $lookup['tab'] !== $tab) {
            throw new InvalidArgumentException('جست‌وجو منقضی شده است. دوباره جست‌وجو کنید.');
        }
        $term = $lookup['term'];
    }
    if ($previewKey !== '') {
        $preview = $previews[$previewKey]['draft'] ?? null;
        if (!$preview) {
            throw new InvalidArgumentException('پیش‌نمایش منقضی شده است. فرم را دوباره تکمیل کنید.');
        }
    }
    if ($editKey !== '') {
        $editDraft = $previews[$editKey]['draft'] ?? null;
    }
    if ($orderId !== '') {
        $order = ManualSales::validId($orderId) ? ManualSales::find($pdo, $orderId) : null;
        if (!$order) {
            throw new InvalidArgumentException('سفارش دستی پیدا نشد.');
        }
        $subId = $order['subscription_id'];
        $fromSubscription = $input($_GET, 'from') === 'sub';
        $orderHref = array_filter(['order' => $order['id'], 'tab' => $fromSubscription ? 'subscriptions' : 'orders',
            'subscription' => $fromSubscription ? $subId : '', 'from' => $fromSubscription ? 'sub' : '',
            'lookup' => $lookupKey, 'sort' => $sort, 'status' => $filter, 'page' => $page]) + $personContext;
        $tab = 'orders';
    }
    if ($subId !== '') {
        $sub = ManualSales::validId($subId) ? ManualSales::subscription($pdo, $subId) : null;
        if (!$sub) {
            throw new InvalidArgumentException('اشتراک دستی پیدا نشد.');
        }
    }
    if ($isPost) {
        $action = $input($_POST, '_action');
        if ($action === 'lookup') {
            $term = $input($_POST, 'q');
            if ($term === '' || strlen($term) > 4000) {
                throw new InvalidArgumentException('عبارت جست‌وجو معتبر نیست.');
            }
            $key = bin2hex(random_bytes(12));
            $lookups[$key] = ['term' => $term, 'tab' => $tab, 'admin' => $adminId, 'until' => time() + 1200];
            $_SESSION['fx_manual_lookups'] = array_slice($lookups, -8, null, true);
            $go(array_filter(['tab' => $tab, 'lookup' => $key, 'status' => $filter, 'sort' => $sort, 'debt' => $debtOnly ? '1' : '']));
        }
        if ($action === 'prepare') {
            $volume = ManualSales::number($input($_POST, 'volume'), 1, 100000);
            $days = ManualSales::number($input($_POST, 'days'), 1, 3650);
            $price = ManualSales::number($input($_POST, 'price'), 0, ManualSales::MAX_PRICE);
            $paid = $input($_POST, 'paid');
            if ($tab === 'attach' && ($price === null || $price === 0)) {
                throw new InvalidArgumentException('مبلغ بدهی را به تومان و بیشتر از صفر وارد کنید.');
            }
            if ($tab !== 'attach' && ($volume === null || $days === null || $price === null || !in_array($paid, ['yes', 'no'], true))) {
                throw new InvalidArgumentException('حجم، مدت، مبلغ و وضعیت پرداخت را کامل کنید.');
            }
            $draft = ['id' => bin2hex(random_bytes(8)), 'volume' => $volume, 'days' => $days, 'price' => $price, 'paid' => $price === 0 || $paid === 'yes'];
            if (in_array($tab, ['renew', 'attach'], true)) {
                $option = $sub === null ? ($lookups[$lookupKey]['options'][$input($_GET, 'target')] ?? null)
                    : ['key' => $sub['id'], 'username' => $sub['username'], 'panel' => $sub['panel_name']];
                if (!$option) {
                    throw new InvalidArgumentException('اشتراک را دوباره از نتایج جست‌وجو انتخاب کنید.');
                }
                $draft += ['target' => $option['key'], 'username' => $option['username'], 'panel_name' => $option['panel']];
                if ($tab === 'attach') {
                    $draft['debt'] = true;
                }
            } elseif ($tab === 'sale') {
                $panels = array_column(ManualSaleProvisioning::panels($pdo), null, 'code_panel');
                $panel = $panels[$input($_POST, 'panel')] ?? null;
                $name = ManualSales::username($input($_POST, 'username'));
                if (!$panel || $name === null) {
                    throw new InvalidArgumentException('موقعیت معتبر و نام انگلیسی ۳ تا ۳۲ نویسه‌ای لازم است.');
                }
                $draft += ['username' => $name, 'panel' => $panel['code_panel'], 'panel_name' => $panel['name_panel']];
            } else {
                throw new InvalidArgumentException('فرم ثبت سفارش معتبر نیست.');
            }
            $key = bin2hex(random_bytes(12));
            $previews[$key] = ['draft' => $draft, 'admin' => $adminId, 'until' => time() + 600,
                'display' => $sub !== null ? ['id' => $sub['id'], 'provider_id' => $sub['provider_id']]
                    : (isset($option) ? $targetIdentity($option) : []),
                'return' => array_filter(['tab' => $tab, 'subscription' => $sub['id'] ?? '',
                    'lookup' => $lookupKey, 'target' => $input($_GET, 'target')]) + $personContext];
            $_SESSION['fx_manual_previews'] = array_slice($previews, -6, null, true);
            $go(['tab' => $tab, 'preview' => $key] + $personContext);
        }
        if ($action === 'submit' && $preview !== null) {
            $debt = !empty($preview['debt']);
            $placed = $debt ? ManualSaleProvisioning::registerDebt($pdo, $provider(), $adminId, $preview['id'], $preview['target'], $preview['price'])
                : ManualSaleProvisioning::submit($pdo, $provider(), $adminId, $preview);
            unset($_SESSION['fx_manual_previews'][$previewKey]);
            if ($debt) {
                $_SESSION['fx_manual_notice'] = 'بدهی قبلی در دفتر دستی ثبت شد.';
                $go(['order' => $placed['id']] + $personContext);
            }
            if ($placed['state'] === 'delivered') {
                $_SESSION['fx_manual_notice'] = 'سفارش ثبت و تحویل شد.';
                $go(['subscription' => $placed['subscription_id'], 'delivery' => '1', 'from_order' => $placed['id']] + $personContext);
            }
            $go(['order' => $placed['id']] + $personContext);
        }
        if ($order !== null && $action === 'verify') {
            $verified = ManualSaleProvisioning::verify($pdo, $provider(), $order['id']);
            if ($verified['state'] === 'delivered') {
                $_SESSION['fx_manual_notice'] = 'تحویل سفارش تأیید شد.';
                $go(['subscription' => $verified['subscription_id'], 'delivery' => '1', 'from_order' => $verified['id']] + $personContext);
            }
            $go($orderHref);
        }
        if ($order !== null && $action === 'delete_order' && $remove === 'order') {
            $revision = ManualSales::number($input($_POST, 'revision'), 0, 4294967295);
            if ($revision === null) {
                throw new InvalidArgumentException('نسخهٔ سند معتبر نیست.');
            }
            ManualSales::deleteOrder($pdo, $order['id'], $revision);
            $_SESSION['fx_manual_notice'] = 'سفارش و اثر مالی آن از دفتر دستی حذف شد.';
            $go(array_diff_key($orderHref, array_flip(['order', 'from'])));
        }
        if ($order === null && $sub !== null && $action === 'delete_subscription' && in_array($remove, ['ledger', 'full'], true)) {
            ManualSaleProvisioning::deleteSubscription($pdo, $sub['id'], $remove === 'full' ? $provider() : null);
            $_SESSION['fx_manual_notice'] = $remove === 'full'
                ? 'حذف اشتراک از پنل و دفتر دستی تأیید شد.' : 'اشتراک و ماندهٔ آن از دفتر دستی حذف شد.';
            $go(['tab' => 'subscriptions']);
        }
        if ($order !== null && in_array($action, ['payment', 'amount'], true)) {
            $revision = ManualSales::number($input($_POST, 'revision'), 0, 4294967295);
            $reason = $input($_POST, 'reason');
            if ($revision === null) {
                throw new InvalidArgumentException('نسخهٔ سند معتبر نیست.');
            }
            if ($action === 'amount') {
                $amount = ManualSales::number($input($_POST, 'amount'), 0, ManualSales::MAX_PRICE);
                if ($amount === null) {
                    throw new InvalidArgumentException('مبلغ جدید معتبر نیست.');
                }
                ManualSales::changeAmount($pdo, $order['id'], $adminId, $revision, $amount, $reason);
            } else {
                $paid = $input($_POST, 'state');
                if (!in_array($paid, ['paid', 'unpaid'], true)) {
                    throw new InvalidArgumentException('وضعیت پرداخت معتبر نیست.');
                }
                ManualSales::changePayment($pdo, $order['id'], $adminId, $revision, $paid === 'paid', $reason);
            }
            $_SESSION['fx_manual_notice'] = 'سند مالی به‌روزرسانی شد.';
            $go($orderHref);
        }
        throw new InvalidArgumentException('عملیات درخواستی معتبر نیست.');
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    error_log('[manual management] Web ' . $exception::class . ' ' . $exception->getCode());
    $uncertain = $isPost;
    $failedRead = $isPost ? null : 'workspace';
    $error = $isPost ? 'نتیجهٔ درخواست مشخص نیست. پیش از ارسال دوباره، وضعیت سفارش را بررسی کنید.'
        : 'باز کردن اطلاعات فروش دستی ممکن نشد.';
}

$identityReview = null;
$identityReviewUnavailable = false;
try {
    if ($ready) {
        if ($order !== null) {
            $readSection = 'history';
            $events = ManualSales::history($pdo, $order['id'], $eventPage);
            try {
                $identityReview = RebeccaInventory::manualReviewUrl($pdo, $order['id']);
            } catch (Throwable $exception) {
                $identityReviewUnavailable = true;
                error_log('[manual management] Identity review ' . $exception::class . ' ' . $exception->getCode());
            }
        } elseif ($tab === 'subscriptions' && $sub !== null) {
            $readSection = 'subscription';
            $showDelivery = $remove === '' && $input($_GET, 'delivery') === '1';
            if ($showDelivery) {
                header('Cache-Control: no-store');
                try {
                    $delivery = ManualSaleProvisioning::deliverySnapshot($pdo, $provider(), $sub['id']);
                    $sub = array_replace($sub, $delivery['subscription']);
                    // A Rebecca snapshot without a current link is rejected by the delivery contract.
                    $candidateLink = $delivery['snapshot']['link'] ?? $delivery['subscription']['link'];
                    $link = is_string($candidateLink) && $candidateLink !== '' ? $candidateLink : null;
                } catch (InvalidArgumentException) {
                    // The explicit view remains readable while current delivery is unconfirmed.
                } catch (Throwable $exception) {
                    error_log('[manual management] Delivery ' . $exception::class . ' ' . $exception->getCode());
                }
            } else {
                $live = ManualSaleProvisioning::live($pdo, $provider(), $sub);
            }
            $rows = ManualSales::listing($pdo, 'all', $page, subscription: $sub['id'], sort: $sort);
        } elseif ($tab === 'subscriptions') {
            $readSection = 'list';
            $rows = ManualSaleProvisioning::overview($pdo, $term, $sort, $page, $debtOnly);
        } elseif ($tab === 'orders') {
            $readSection = 'list';
            $rows = ManualSales::listing($pdo, $filter, $page, $term, $sub['id'] ?? '', $sort);
        } elseif ($tab === 'sale') {
            $readSection = 'panels';
            $panels = ManualSaleProvisioning::panels($pdo);
        } elseif (in_array($tab, ['renew', 'attach'], true)) {
            $readSection = 'list';
            if ($sub !== null) {
                $selected = ['username' => $sub['username'], 'panel' => $sub['panel_name']];
            } elseif ($term !== '') {
                $selected = $lookups[$lookupKey]['options'][$input($_GET, 'target')] ?? null;
                if ($selected === null) {
                    $candidates = $tab === 'attach' ? ManualSaleProvisioning::debtCandidates($pdo, $term, $page)
                        : ManualSaleProvisioning::renewalCandidates($pdo, $term, $page);
                    $options = [];
                    foreach (array_slice($candidates, 0, 8) as $candidate) {
                        $options[substr(hash('sha256', $candidate['key']), 0, 20)] = $candidate;
                    }
                    $lookups[$lookupKey]['options'] = ($lookups[$lookupKey]['options'] ?? []) + $options;
                    $lookups[$lookupKey]['options'] = array_slice($lookups[$lookupKey]['options'], -80, null, true);
                    $_SESSION['fx_manual_lookups'] = $lookups;
                    $rows = $candidates;
                }
            }
        }
    }
    if ($showDelivery && $link !== null && !InfoCardRenderer::isQrDisabled()) {
        $readSection = 'qr';
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        $qr = QrAndKeys::createqrcode($link, margin: 100)?->getDataUri();
    }
} catch (Throwable $exception) {
    error_log('[manual management] Read ' . $exception::class . ' ' . $exception->getCode());
    $failedRead ??= $readSection;
}
$fullAllowed = false;
if ($ready && $order === null && $sub !== null && in_array($remove, ['choose', 'ledger', 'full'], true)) {
    try {
        $fullAllowed = ManualSaleProvisioning::mayRemoveService($pdo, $sub);
    } catch (Throwable $exception) {
        error_log('[manual management] Remove options ' . $exception::class . ' ' . $exception->getCode());
        $failedRead ??= 'remove';
    }
}
$args = array_filter(['tab' => $tab, 'lookup' => $lookupKey, 'sort' => $sort, 'status' => $filter, 'debt' => $debtOnly ? '1' : '',
    'subscription' => $sub['id'] ?? '', 'target' => $input($_GET, 'target')]) + $personContext;
$subscriptionHref = $sub === null ? [] : ['subscription' => $sub['id'], 'tab' => 'subscriptions',
    'from_order' => $input($_GET, 'from_order')] + $personContext;
$previous = match (true) {
    $preview !== null => $url(['edit' => $previewKey] + ($previews[$previewKey]['return'] ?? ['tab' => $tab])),
    $remove === 'order' && $order !== null => $url($orderHref),
    in_array($remove, ['ledger', 'full'], true) && $sub !== null => $url(['remove' => 'choose'] + $subscriptionHref),
    $remove === 'choose' && $sub !== null => $url($subscriptionHref),
    $order !== null && $input($_GET, 'from') === 'sub' => $url(array_diff_key($orderHref, array_flip(['order', 'from']))),
    $order !== null => $url(['tab' => 'orders', 'status' => $filter, 'lookup' => $lookupKey, 'sort' => $sort, 'page' => $page]),
    in_array($tab, ['renew', 'attach'], true) && $sub !== null => $url($subscriptionHref),
    in_array($tab, ['renew', 'attach'], true) && $selected !== null => $url(['tab' => $tab, 'lookup' => $lookupKey, 'page' => $page]),
    $sub !== null && ManualSales::validId($input($_GET, 'from_order')) => $url(['order' => $input($_GET, 'from_order')] + $personContext),
    $sub !== null => $url(['tab' => 'subscriptions', 'lookup' => $lookupKey, 'sort' => $sort, 'page' => $page]),
    $tab !== 'subscriptions' || $args['sort'] !== 'recent' || $lookupKey !== '' || $debtOnly || $page > 0 => $url(['tab' => $tab === 'orders' && ($filter !== 'all' || $sort !== 'recent' || $lookupKey !== '') ? 'orders' : 'subscriptions']),
    default => 'index.php',
};
$personEvidence = null;
if ($ready && !$isPost && $sub !== null && $preview === null && $remove === '' && ($order !== null || $tab === 'subscriptions')) {
    try {
        $originOrder = $order['id'] ?? $input($_GET, 'from_order');
        $personEvidence = People::workflowEvidence($pdo, $sub['id'], ManualSales::validId($originOrder) ? $originOrder : null);
    } catch (Throwable $exception) {
        // The optional person ledger cannot make existing order, delivery or payment detail unavailable.
        if ($exception->getCode() !== '42S02') {
            error_log('[manual management] Person evidence ' . $exception::class . ' ' . $exception->getCode());
        }
    }
}
$personBack = null;
if ($personContext !== [] && $personEvidence !== null) {
    $fromDebtor = $personEvidence['debtor_state'] === 'assigned' && $personEvidence['debtor_id'] === $fromPerson;
    if ($fromDebtor || $personEvidence['current_id'] === $fromPerson) {
        $personBack = 'manual_sales_people.php?' . http_build_query(['person' => $fromPerson]
            + ($fromDebtor && $order !== null ? ['order' => $order['id']] : []));
    }
}
$renameHref = null;
if ($ready && !$isPost && $order === null && $sub !== null && $tab === 'subscriptions'
    && $remove === '' && $sub['source_invoice'] === null && Rename::validName($sub['username'])
    && is_string($sub['provider_id']) && Rebecca::canonicalUserId($sub['provider_id']) === $sub['provider_id']
    && Rebecca::validInventoryPanelCode($sub['panel_code'])) {
    try {
        $scope = Rebecca::rebeccaInventoryScope($pdo, $sub['panel_code']);
        if ($scope !== null && $scope['panel_name'] === $sub['panel_name']) {
            $renameHref = 'manual_subscription_rename.php?' . http_build_query(['subscription' => $sub['id']]
                + ($personBack !== null ? $personContext : []));
        }
    } catch (Throwable $exception) {
        error_log('[manual management] Rename navigation ' . $exception::class . ' ' . $exception->getCode());
    }
}
$personLinks = static function (?array $evidence, bool $isOrder) use ($escape): void {
    $peopleUrl = static fn (array $params): string => 'manual_sales_people.php?' . http_build_query($params);
    ?>
    <section class="aw-card" aria-label="اتصال اشتراک و بدهکار تاریخی">
    <?php if ($evidence === null): ?>
        <p class="aw-note">شواهد دفتر اشخاص در دسترس نیست.</p>
    <?php else:
        $subscription = ['subscription' => $evidence['subscription_id']];
        $current = $evidence['current_id'];
        $historical = $evidence['debtor_state'];
        ?>
        <dl class="ms-facts">
            <div><dt>شخص فعلی اشتراک</dt><dd>
                <?php if (is_string($current) && ManualSales::validId($current)): ?>
                    <a href="<?= $escape($peopleUrl(['person' => $current])) ?>"><bdi><?= $escape($evidence['current_name']) ?></bdi></a>
                <?php elseif ($evidence['has_current']): ?>مغایرت اتصال
                <?php else: ?>بدون اتصال ثبت‌شده<?php endif; ?>
            </dd></div>
            <?php if ($historical !== null): ?>
                <div><dt>بدهکار تاریخی سفارش <bdi><?= $escape($evidence['order_id']) ?></bdi></dt><dd>
                    <?php if ($historical === 'assigned' && is_string($evidence['debtor_id']) && ManualSales::validId($evidence['debtor_id'])): ?>
                        <a href="<?= $escape($peopleUrl(['person' => $evidence['debtor_id'], 'order' => $evidence['order_id']])) ?>"><bdi><?= $escape($evidence['debtor_name']) ?></bdi></a>
                    <?php else: ?><?= match ($historical) {
                        'unassigned' => 'بدون بدهکار ثبت‌شده', 'retired' => 'خارج از دفتر فعال',
                        'unresolved' => 'در انتظار نتیجهٔ سفارش', default => 'مغایرت اتصال',
                    } ?><?php endif; ?>
                </dd></div>
            <?php endif; ?>
        </dl>
        <div class="aw-filter__actions">
            <?php if (!$isOrder && !$evidence['has_current'] && $evidence['has_delivered']): ?>
                <a class="btn btn-outline" href="<?= $escape($peopleUrl(['assign' => 'subscription'] + $subscription)) ?>">اتصال اولیهٔ شخص به اشتراک</a>
            <?php endif; ?>
            <?php if ($historical === 'unassigned'): ?>
                <a class="btn btn-outline" href="<?= $escape($peopleUrl(['assign' => 'debtor', 'order' => $evidence['order_id']] + $subscription)) ?>">انتخاب بدهکار تاریخی سفارش</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    </section>
    <?php
};
$sortHeading = static function (string $label, string $main, string $other) use ($sort, $url, $args, $escape): string {
    $selected = in_array($sort, [$main, $other], true);
    $descending = in_array($sort, ['name_desc', 'quota_desc', 'debt', 'amount', 'status_desc'], true);
    $direction = $selected ? ($descending ? 'descending' : 'ascending') : 'none';
    $arrow = $selected ? ($descending ? ' ↓' : ' ↑') : '';
    return '<th scope="col" aria-sort="' . $direction . '"><a href="'
        . $escape($url(['sort' => $sort === $main ? $other : $main] + $args)) . '">' . $label . $arrow . '</a></th>';
};
$formValue = static fn (string $key): string => $input($_POST, $key) !== '' ? $input($_POST, $key)
    : (string) ($editDraft[$key] ?? '');
$retryArgs = [];
foreach (['tab', 'sort', 'status', 'page', 'events', 'order', 'subscription', 'lookup', 'preview', 'edit', 'remove',
    'debt', 'delivery', 'from', 'from_order', 'from_person', 'target'] as $key) {
    if ($input($_GET, $key) !== '') {
        $retryArgs[$key] = $input($_GET, $key);
    }
}
$csrf = Csrf::fx_csrf_field();
$formatState = static fn (array $row): string => $row['state'] !== 'delivered' ? 'review' : ($row['paid_at'] === null ? 'due' : 'paid');
$formatKind = ManualSales::kindLabel(...);
$operation = static fn (array $row): string => $row['state'] !== 'delivered' ? ManualSales::status($row)
    : ($row['order_kind'] === 'debt' ? 'ثبت‌شده در دفتر دستی' : 'تحویل تأییدشده');
$payment = static fn (array $row): string => $row['state'] === 'delivered' ? ManualSales::status($row)
    : (ManualSales::recordedPayment($row) ?? 'هنوز قطعی نیست');
$settlementAmount = $order === null ? null : ManualSales::settlementAmount($order['amount']);
$settlementReview = $order !== null && $order['state'] === 'delivered' && $settlementAmount === null;
$providerId = static fn (?array $row): string => (string) ($row['provider_id'] ?? '') !== ''
    ? '<bdi>' . $escape($row['provider_id']) . '</bdi>' : 'نامشخص';
$previewContext = $previews[$previewKey]['display'] ?? [];
$selectedContext = $sub ?? ($selected !== null ? $targetIdentity($selected) : []);
$contextTitle = match (true) {
    $preview !== null => 'بازبینی سفارش',
    $order !== null && $remove === 'order' => 'تأیید حذف سفارش',
    $order !== null => 'جزئیات سفارش',
    $sub !== null && in_array($remove, ['choose', 'ledger', 'full'], true) => 'حذف اشتراک',
    $sub !== null && $tab === 'subscriptions' => 'جزئیات اشتراک',
    $selected !== null => 'اشتراک انتخاب‌شده',
    default => '',
};
$focusSection = $error === '' && $failedRead === null ? ' tabindex="-1" autofocus' : '';
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>فروش دستی مدیریت | فاکسیما</title>
    <link rel="stylesheet" href="css/theme.css?v=contrast1">
    <link rel="stylesheet" href="css/admin-workspace.css?v=contrast1">
    <link rel="stylesheet" href="css/manual-sales.css?v=3">
    <script src="js/theme.js?v=contrast1" defer></script>
    <script src="js/subscriptions.js?v=1" defer></script>
</head>
<body><div id="container">
<?php require __DIR__ . '/header.php'; ?>
<main id="main-content"><div class="wrapper aw ms-workspace">
    <header class="aw-page-title">
        <h1>فروش دستی مدیریت</h1>
        <div class="aw-filter__actions">
            <a class="btn btn-outline" href="<?= $escape($previous) ?>"><?= Icons::icon('arrow-right') ?> بازگشت</a>
            <a class="btn btn-outline" href="reports.php?tab=manual_sales"><?= Icons::icon('chart-bar') ?> گزارش فروش دستی</a>
            <a class="btn btn-outline" href="manual_sales_people.php">اشخاص فروش دستی</a>
        </div>
    </header>
    <nav class="aw-tabs" aria-label="بخش‌های فروش دستی مدیریت">
        <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= $escape($url(['tab' => $key])) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= Icons::icon($tabIcons[$key]) ?> <?= $label ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($contextTitle !== ''): ?>
        <nav class="aw-filter__actions" aria-label="مسیر فروش دستی">
            <a href="<?= $escape($previous) ?>"><?= match (true) {
                $preview !== null => 'فرم سفارش',
                $remove === 'order' && $order !== null => 'سفارش',
                in_array($remove, ['ledger', 'full'], true) && $sub !== null => 'روش حذف',
                $sub !== null && ($remove === 'choose' || in_array($tab, ['renew', 'attach'], true)) => 'اشتراک',
                $order !== null && $input($_GET, 'from') === 'sub' => 'سفارش‌های اشتراک',
                $order !== null => 'سفارش‌های دستی',
                $sub !== null && ManualSales::validId($input($_GET, 'from_order')) => 'سفارش مبدأ',
                $sub !== null => 'اشتراک‌های دستی',
                default => 'نتایج جست‌وجو',
            } ?></a>
            <?php if ($personBack !== null): ?><a href="<?= $escape($personBack) ?>">بازگشت به پروندهٔ شخص</a><?php endif; ?>
            <span aria-hidden="true">/</span><span aria-current="page"><?= $contextTitle ?></span>
        </nav>
    <?php endif; ?>
    <?php if ($error !== '' || $failedRead !== null): ?>
        <div class="aw-notice aw-notice--error" role="alert" tabindex="-1" autofocus>
            <?php if ($error !== ''): ?><p><?= $escape($error) ?></p><?php endif; ?>
            <?php if (!$uncertain && ($failedRead !== null || !$ready)): ?>
                <?php if ($failedRead !== null && $failedRead !== 'workspace'): ?><p><?= match ($failedRead) {
                    'history' => 'خواندن سوابق مالی سفارش ممکن نشد.',
                    'subscription' => 'خواندن اطلاعات جاری اشتراک یا سفارش‌های آن ممکن نشد.',
                    'panels' => 'خواندن فهرست موقعیت‌ها ممکن نشد.',
                    'qr' => 'نمایش QR لینک اشتراک ممکن نشد.',
                    'remove' => 'بررسی امکان حذف اشتراک ممکن نشد.',
                    default => 'خواندن فهرست ممکن نشد.',
                } ?></p><?php endif; ?>
                <a class="btn btn-outline" href="<?= $escape($url($retryArgs)) ?>">بازخوانی همین صفحه</a>
            <?php elseif ($uncertain): ?>
                <a class="btn btn-outline" href="<?= $escape($url($orderHref ?: (!empty($preview['id']) ? ['order' => $preview['id']] : ['tab' => 'orders']))) ?>">بررسی وضعیت سفارش</a>
            <?php elseif ($ready && !$isPost && $order === null && $sub === null && $preview === null): ?>
                <a class="btn btn-outline" href="<?= $escape($url(['tab' => $tab])) ?>">بازگشت به بخش جاری</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($notice !== null): ?><div class="aw-notice aw-notice--success" role="status"><?= $escape($notice) ?></div><?php endif; ?>
    <?php if ($ready && $preview !== null): ?>
        <form class="aw-card aw-form" aria-labelledby="preview-title" aria-describedby="preview-effect" method="post" action="<?= $escape($url(['tab' => $tab, 'preview' => $previewKey] + $personContext)) ?>">
            <?= $csrf ?><input type="hidden" name="_action" value="submit">
            <h2 id="preview-title"<?= $focusSection ?>><?= !empty($preview['debt']) ? 'تأیید ثبت بدهی قبلی' : (isset($preview['target']) ? 'تأیید تمدید اشتراک' : 'تأیید صدور اشتراک') ?></h2>
            <dl class="ms-facts">
                <div><dt>کد سفارش در انتظار تأیید</dt><dd><bdi><?= $escape($preview['id']) ?></bdi></dd></div>
                <div><dt>👤 نام اشتراک</dt><dd><bdi><?= $escape($preview['username']) ?></bdi></dd></div>
                <?php if (isset($previewContext['id'])): ?><div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $escape($previewContext['id']) ?></bdi></dd></div><?php endif; ?>
                <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><?= $providerId($previewContext) ?></dd></div>
                <div><dt>📍 موقعیت</dt><dd><?= $escape($preview['panel_name']) ?></dd></div>
                <?php if (empty($preview['debt'])): ?>
                    <div><dt>📊 حجم</dt><dd><?= $number($preview['volume']) ?> گیگابایت</dd></div>
                    <div><dt>⏳ مدت</dt><dd><?= $number($preview['days']) ?> روز</dd></div>
                <?php endif; ?>
                <div><dt>💰 مبلغ</dt><dd><?= $number($preview['price']) ?> تومان</dd></div>
                <div><dt>وضعیت پرداخت پس از ثبت</dt><dd><?= (int) $preview['price'] === 0 ? 'رایگان' : ($preview['paid'] ? 'ثبت دریافت وجه' : 'پرداخت‌نشده') ?></dd></div>
            </dl>
            <p class="aw-note" id="preview-effect"><?= match (true) {
                !empty($preview['debt']) => 'بدهی قبلی در دفتر دستی ثبت می‌شود. اعتبار و حجم اشتراک همان مقادیر فعلی خواهند بود.',
                isset($preview['target']) => 'دوره و حجم تازه جایگزین ماندهٔ قبلی می‌شوند. لینک اشتراک حفظ می‌شود.',
                default => 'با تأیید، درخواست صدور اشتراک به پنل سرویس فرستاده می‌شود.',
            } ?> وضعیت پرداخت در دفتر دستی ثبت می‌شود.</p>
            <footer><button class="btn btn-primary" type="submit">✅ تأیید و اجرا</button><a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ مرحلهٔ قبل</a></footer>
        </form>
    <?php elseif ($ready && $order !== null && $remove === 'order'): ?>
        <form class="aw-card aw-form ms-remove" aria-labelledby="remove-order-title" aria-describedby="remove-order-effect" method="post" action="<?= $escape($url(['remove' => 'order'] + $orderHref)) ?>">
            <?= $csrf ?><input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
            <h2 id="remove-order-title"<?= $focusSection ?>>حذف سفارش <bdi><?= $escape($order['id']) ?></bdi></h2>
            <p>اشتراک <bdi><?= $escape($order['username']) ?></bdi> · <?= $escape($order['panel_name']) ?></p>
            <p id="remove-order-effect">سفارش و سابقهٔ مالی آن دیگر در دفتر دستی نمایش داده نمی‌شوند و مبلغ، مانده و دریافت آن از جمع گزارش کنار می‌رود. سرویس روی پنل باقی می‌ماند.</p>
            <footer><button class="btn ms-danger" name="_action" value="delete_order">🗑 تأیید حذف سفارش</button>
                <a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ بازگشت</a></footer>
        </form>
    <?php elseif ($ready && $order !== null): $review = ManualSaleProvisioning::reviewMessage($order); ?>
        <section class="aw-card ms-detail" aria-labelledby="order-title">
            <div class="aw-card__head"><h2 id="order-title"<?= $focusSection ?>>سفارش · <?= $formatKind($order) ?></h2>
            </div>
            <dl class="ms-facts">
                <div><dt>👤 نام اشتراک</dt><dd><bdi><?= $escape($order['username']) ?></bdi></dd></div>
                <div><dt>کد اشتراک در دفتر دستی</dt><dd><?= $order['subscription_id'] !== null ? '<bdi>' . $escape($order['subscription_id']) . '</bdi>' : 'نامشخص' ?></dd></div>
                <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><?= $providerId($sub) ?></dd></div>
                <div><dt>📋 کد سفارش</dt><dd><bdi><?= $escape($order['id']) ?></bdi></dd></div>
                <div><dt>📍 موقعیت</dt><dd><?= $escape($order['panel_name']) ?></dd></div>
                <?php if ($order['order_kind'] !== 'debt'): ?>
                    <div><dt>📊 حجم سفارش</dt><dd><?= $number($order['gigabytes']) ?> گیگابایت</dd></div>
                    <div><dt>⏳ مدت سفارش</dt><dd><?= $number($order['days']) ?> روز<?= ManualSaleProvisioning::startsOnConnect($order) ? ' از اولین اتصال' : '' ?></dd></div>
                <?php endif; ?>
                <div><dt>💰 مبلغ سفارش</dt><dd><?= $ledgerAmount($order['amount']) ?> تومان</dd></div>
                <div><dt>وضعیت عملیات سفارش</dt><dd><?= $operation($order) ?></dd></div>
                <div><dt>وضعیت پرداخت</dt><dd><span class="ms-state" data-state="<?= $formatState($order) ?>"><?= $payment($order) ?></span></dd></div>
                <div><dt>👤 مدیر ثبت‌کننده</dt><dd><bdi><?= $escape($order['admin_id']) ?></bdi></dd></div>
                <div><dt>🗓 زمان ثبت</dt><dd><bdi><?= $escape($date($order['created_at'])) ?></bdi></dd></div>
                <?php if ($order['order_kind'] !== 'debt'): ?><div><dt>📦 تأیید تحویل</dt><dd><bdi><?= $escape($date($order['delivery_at'])) ?></bdi></dd></div><?php endif; ?>
                <?php if ($settlementAmount !== 0 && ($order['state'] === 'delivered' || $order['paid_at'] !== null)): ?>
                    <div><dt>زمان ثبت دریافت</dt><dd><bdi><?= $escape($date($order['paid_at'])) ?></bdi></dd></div>
                <?php endif; ?>
            </dl>
            <?php if ($review !== null): ?><p class="aw-note"><?= $escape($review) ?></p><?php endif; ?>
            <div class="aw-filter__actions">
                <?php if ($sub !== null): ?><a class="btn btn-outline" href="<?= $escape($url(['subscription' => $sub['id'], 'from_order' => $order['id']] + $personContext)) ?>">📦 جزئیات اشتراک</a><?php endif; ?>
                <a class="btn btn-outline" href="#financial-history">سوابق مالی سفارش</a>
                <?php if ($identityReview !== null): ?><a class="btn btn-outline" href="<?= $escape($identityReview) ?>">بازبینی هویت و عملیات ربکا</a>
                <?php elseif ($identityReviewUnavailable): ?><span class="aw-note">شواهد تطبیق هویت در دسترس نیست.</span><?php endif; ?>
                <?php if (in_array($order['state'], ['review', 'provisioning'], true)): ?>
                    <?php if (!ManualSaleProvisioning::needsRecoveryAmountReview($order)): ?>
                        <form method="post" action="<?= $escape($url($orderHref)) ?>"><?= $csrf ?><button class="btn btn-primary" name="_action" value="verify">🔍 بررسی نتیجه از پنل</button></form>
                    <?php endif; ?>
                <?php else: ?>
                    <a class="btn ms-danger" href="<?= $escape($url(['remove' => 'order'] + $orderHref)) ?>">🗑 حذف سفارش</a>
                <?php endif; ?>
            </div>
        </section>
        <?php $personLinks($personEvidence, true); ?>
        <?php if ($settlementReview): ?>
            <section class="aw-card" aria-labelledby="settlement-review">
                <h2 id="settlement-review">تسویه نیازمند بررسی</h2>
                <p><?= $escape(ManualSales::AMOUNT_REVIEW_REQUIRED) ?></p>
            </section>
        <?php elseif ($order['state'] === 'delivered'): ?>
            <div class="aw-report-grid">
                <form class="aw-card aw-form" method="post" action="<?= $escape($url($orderHref)) ?>">
                    <?= $csrf ?><input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
                    <h2>اصلاح مبلغ</h2>
                    <label class="aw-field">مبلغ جدید (تومان)<input name="amount" inputmode="numeric" value="<?= $escape($order['amount']) ?>" required></label>
                    <label class="aw-field">دلیل اصلاح<input name="reason" maxlength="250" required></label>
                    <?php if ($order['paid_at'] !== null && $settlementAmount > 0): ?><p class="aw-note">با تغییر مبلغ، ثبت دریافت قبلی با سند اصلاحی باطل می‌شود.</p><?php endif; ?>
                    <footer><button class="btn btn-outline" type="submit" name="_action" value="amount">✏️ ثبت اصلاح مبلغ</button></footer>
                </form>
                <?php if ($settlementAmount > 0): $paid = $order['paid_at'] !== null; ?>
                    <form class="aw-card aw-form" method="post" action="<?= $escape($url($orderHref)) ?>">
                        <?= $csrf ?><input type="hidden" name="revision" value="<?= (int) $order['payment_revision'] ?>">
                        <input type="hidden" name="state" value="<?= $paid ? 'unpaid' : 'paid' ?>">
                        <h2><?= $paid ? 'ابطال ثبت دریافت' : 'ثبت دریافت وجه' ?></h2>
                        <label class="aw-field"><?= $paid ? 'دلیل ابطال' : 'شمارهٔ پیگیری یا توضیح دریافت' ?><input name="reason" maxlength="250"<?= $paid ? ' required' : '' ?>></label>
                        <footer><button class="btn <?= $paid ? 'btn-outline' : 'btn-primary' ?>" type="submit" name="_action" value="payment"><?= $paid ? '↪️ ابطال دریافت' : '💵 ثبت دریافت' ?></button></footer>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <section class="aw-card" id="financial-history" tabindex="-1" aria-labelledby="history-title">
            <div class="aw-card__head"><h2 id="history-title">سوابق مالی سفارش</h2></div>
            <?php if ($failedRead === 'history'): ?><p class="aw-note">سوابق مالی در دسترس نیست.</p>
            <?php elseif ($events === []): ?><p class="aw-note">در این صفحه سابقه‌ای ثبت نشده است.</p>
            <?php else: ?>
                <div class="aw-table-wrap">
                    <table class="aw-table aw-records" role="table" aria-labelledby="history-title">
                        <thead role="rowgroup"><tr role="row"><th scope="col" role="columnheader">زمان</th><th scope="col" role="columnheader">مدیر</th><th scope="col" role="columnheader">سند</th><th scope="col" role="columnheader">توضیحات</th></tr></thead>
                        <tbody role="rowgroup">
                <?php foreach (array_slice($events, 0, 8) as $event): ?>
                    <tr role="row"><td role="cell" data-label="زمان"><bdi dir="ltr"><?= $escape($date($event['occurred_at'])) ?></bdi></td>
                        <td role="cell" data-label="مدیر"><bdi><?= $escape($event['actor_id']) ?></bdi></td>
                        <td role="cell" data-label="سند"><?= match ($event['action']) {
                            'received' => 'دریافت ' . $ledgerAmount($event['amount']), 'reversed' => 'ابطال دریافت ' . $ledgerAmount(ltrim((string) $event['amount'], '-')),
                            default => 'اصلاح ' . $ledgerAmount($event['old_amount']) . ' به ' . $ledgerAmount($event['new_amount']),
                        } ?> تومان</td><td role="cell" data-label="توضیحات"><?= $escape($event['reason']) ?></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <nav class="ms-pagination" aria-label="صفحه‌بندی سوابق مالی">
                <?php if ($eventPage > 0 && $failedRead !== 'history'): ?><a class="btn btn-outline" href="<?= $escape($url(['events' => $eventPage - 1] + $orderHref)) ?>">◀️ قبلی</a><?php endif; ?>
                <?php if (count($events) > 8): ?><a class="btn btn-outline" href="<?= $escape($url(['events' => $eventPage + 1] + $orderHref)) ?>">▶️ بعدی</a><?php endif; ?>
            </nav>
        </section>
    <?php elseif ($ready && $sub !== null && in_array($remove, ['choose', 'ledger', 'full'], true)): ?>
        <section class="aw-card aw-form ms-remove" aria-labelledby="remove-subscription-title">
            <h2 id="remove-subscription-title"<?= $focusSection ?>>حذف اشتراک <bdi><?= $escape($sub['username']) ?></bdi></h2>
            <dl class="ms-facts">
                <div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $escape($sub['id']) ?></bdi></dd></div>
                <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><?= $providerId($sub) ?></dd></div>
                <div><dt>موقعیت</dt><dd><?= $escape($sub['panel_name']) ?></dd></div>
            </dl>
            <?php if ($failedRead !== 'remove' && $remove === 'choose'): ?>
                <div class="aw-filter__actions">
                    <a class="btn btn-outline" href="<?= $escape($url(['remove' => 'ledger'] + $subscriptionHref)) ?>">📂 حذف از دفتر دستی</a>
                    <?php if ($fullAllowed): ?><a class="btn ms-danger" href="<?= $escape($url(['remove' => 'full'] + $subscriptionHref)) ?>">🗑 حذف کامل</a><?php endif; ?>
                </div>
                <?php if (!$fullAllowed): ?><p class="aw-note">در این بخش فقط می‌توانید پروندهٔ اشتراک را از دفتر دستی حذف کنید.</p><?php endif; ?>
            <?php elseif ($failedRead !== 'remove' && ($remove === 'ledger' || $fullAllowed)): ?>
                <p id="remove-subscription-effect"><?= $remove === 'full'
                    ? 'سرویس از پنل حذف و لینک قطع می‌شود. اشتراک، سفارش‌ها و سوابق مالی آن دیگر در دفتر دستی نمایش داده نمی‌شوند.'
                    : 'اشتراک، سفارش‌ها و سوابق مالی آن دیگر در دفتر دستی نمایش داده نمی‌شوند. سرویس و لینک در پنل باقی می‌مانند.' ?></p>
                <form aria-labelledby="remove-subscription-title" aria-describedby="remove-subscription-effect" method="post" action="<?= $escape($url(['remove' => $remove] + $subscriptionHref)) ?>">
                    <?= $csrf ?><button class="btn ms-danger" name="_action" value="delete_subscription"><?= $remove === 'full' ? 'تأیید حذف از پنل و دفتر دستی' : 'تأیید حذف از دفتر دستی' ?></button>
                </form>
            <?php elseif ($failedRead !== 'remove'): ?>
                <p class="aw-note">حذف سرویس از این بخش مجاز نیست. برای حذف پرونده، گزینهٔ حذف از دفتر دستی را انتخاب کنید.</p>
            <?php endif; ?>
            <a class="btn btn-outline" href="<?= $escape($previous) ?>">↩️ بازگشت</a>
        </section>
    <?php elseif ($ready && ($tab === 'sale' || (in_array($tab, ['renew', 'attach'], true) && $selected !== null))): ?>
        <form class="aw-card aw-form" method="post" action="<?= $escape($url($args)) ?>">
            <?= $csrf ?><input type="hidden" name="_action" value="prepare">
            <h2<?= $selected !== null ? $focusSection : '' ?>><?= match ($tab) {'sale' => 'صدور اشتراک دستی', 'attach' => 'ثبت بدهی قبلی اشتراک', default => 'تمدید اشتراک'} ?></h2>
            <?php if ($selected !== null): ?>
                <dl class="ms-facts">
                    <div><dt>نام اشتراک انتخاب‌شده</dt><dd><bdi><?= $escape($selected['username']) ?></bdi></dd></div>
                    <div><dt>موقعیت</dt><dd><?= $escape($selected['panel']) ?></dd></div>
                    <?php if (isset($selectedContext['id'])): ?><div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $escape($selectedContext['id']) ?></bdi></dd></div><?php endif; ?>
                    <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><?= $providerId($selectedContext) ?></dd></div>
                </dl>
            <?php endif; ?>
            <div class="aw-field-grid">
                <?php if ($tab === 'sale'): ?>
                    <label class="aw-field">نام اشتراک<input name="username" value="<?= $escape($formValue('username')) ?>" dir="ltr" minlength="3" maxlength="32" placeholder="mehdi" required></label>
                    <label class="aw-field">موقعیت<select name="panel" required>
                        <?php foreach ($panels as $panel): ?><option value="<?= $escape($panel['code_panel']) ?>"<?= $formValue('panel') === $panel['code_panel'] ? ' selected' : '' ?>><?= $escape($panel['name_panel']) ?></option><?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <?php if ($tab !== 'attach'): ?>
                    <label class="aw-field">حجم (گیگابایت)<input name="volume" inputmode="numeric" value="<?= $escape($formValue('volume')) ?>" required></label>
                    <label class="aw-field">اعتبار (روز)<input name="days" inputmode="numeric" value="<?= $escape($formValue('days')) ?>" required></label>
                <?php endif; ?>
                <label class="aw-field"><?= $tab === 'attach' ? 'مبلغ بدهی قبلی (تومان)' : 'مبلغ نهایی (تومان)' ?><input name="price" inputmode="numeric" value="<?= $escape($formValue('price')) ?>" required></label>
                <?php if ($tab !== 'attach'): ?>
                    <label class="aw-field">وضعیت پرداخت برای ثبت در دفتر<select name="paid" required><option value="no">پرداخت‌نشده</option><option value="yes"<?= in_array($formValue('paid'), ['yes', '1'], true) ? ' selected' : '' ?>>ثبت دریافت وجه</option></select></label>
                <?php endif; ?>
            </div>
            <?php if ($tab === 'sale' && $panels === [] && $failedRead !== 'panels'): ?><p class="aw-note">موقعیت فعال سازگار برای صدور در دسترس نیست.</p><?php endif; ?>
            <footer><button class="btn btn-primary" type="submit"<?= $tab === 'sale' && $panels === [] ? ' disabled' : '' ?>>🔍 بازبینی سفارش</button></footer>
        </form>
    <?php elseif ($ready): ?>
        <?php if ($sub !== null && $tab === 'subscriptions'):
            $snap = $delivery['snapshot'] ?? $live ?? (json_decode((string) $sub['snapshot'], true) ?: []);
            $remaining = isset($snap['data_limit']) && (int) $snap['data_limit'] > 0
                ? Pagination::fx_persian_num(number_format(max(0, $snap['data_limit'] - $snap['used_traffic']) / RX_PF_GIB, 2)) . ' گیگ'
                : ($snap === [] ? 'نامشخص' : 'نامحدود');
            $total = (int) ($snap['data_limit'] ?? 0) > 0
                ? Pagination::fx_persian_num(number_format($snap['data_limit'] / RX_PF_GIB, 2)) . ' گیگ'
                : ($snap === [] ? 'نامشخص' : 'نامحدود');
            $days = ($snap['expire'] ?? 0) > 0 ? $number(ceil(max(0, $snap['expire'] - time()) / 86400)) . ' روز'
                : (isset($snap['pending_duration']) ? $number(ceil($snap['pending_duration'] / 86400)) . ' روز از اولین اتصال' : ($snap === [] ? 'نامشخص' : 'نامحدود'));
            ?>
            <section class="aw-card ms-detail" aria-labelledby="subscription-title">
                <div class="aw-card__head"><h2 id="subscription-title"<?= $showDelivery ? '' : $focusSection ?>>جزئیات اشتراک</h2>
                    <div class="aw-filter__actions">
                        <a class="btn btn-primary" href="<?= $escape($url(['tab' => 'renew'] + $subscriptionHref)) ?>">🔄 تمدید اشتراک</a>
                        <?php if ($renameHref !== null): ?><a class="btn btn-outline" href="<?= $escape($renameHref) ?>">بازبینی تغییر نام</a><?php endif; ?>
                        <?php if (!$showDelivery): ?><a class="btn btn-outline" href="<?= $escape($url(['delivery' => '1'] + $subscriptionHref)) ?>#delivery">🔗 لینک و QR</a><?php endif; ?>
                        <a class="btn ms-danger" href="<?= $escape($url(['remove' => 'choose'] + $subscriptionHref)) ?>">🗑 حذف اشتراک</a>
                    </div>
                </div>
                <dl class="ms-facts">
                    <div><dt>👤 نام اشتراک</dt><dd><bdi><?= $escape($sub['username']) ?></bdi></dd></div>
                    <div><dt>کد اشتراک در دفتر دستی</dt><dd><bdi><?= $escape($sub['id']) ?></bdi></dd></div>
                    <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><?= $providerId($sub) ?></dd></div>
                    <div><dt>📍 موقعیت</dt><dd><?= $escape($sub['panel_name']) ?></dd></div>
                    <div><dt>📊 حجم کل</dt><dd><?= $total ?></dd></div>
                    <div><dt>📉 حجم باقی‌مانده</dt><dd><?= $remaining ?></dd></div>
                    <div><dt>⏳ اعتبار باقی‌مانده</dt><dd><?= $days ?></dd></div>
                    <div><dt>🧾 جمع سفارش‌های فعال دفتر دستی</dt><dd><?= $ledgerAmount($sub['booked']) ?> تومان</dd></div>
                    <div><dt>💵 مبلغ وصول‌شده</dt><dd><?= $ledgerAmount($sub['collected']) ?> تومان</dd></div>
                    <div class="ms-debt"><dt>💳 مانده بدهی فعال</dt><dd><strong><?= $ledgerAmount($sub['debt']) ?> تومان</strong></dd></div>
                </dl>
                <?php if ($delivery !== null): ?><p class="aw-note">مصرف و اعتبار بر اساس اطلاعات در دسترس پنل نمایش داده می‌شود.</p>
                <?php elseif ($live === null): ?><p class="aw-note"><?= $snap === [] ? 'اطلاعات مصرف و اعتبار پنل در دسترس نیست.' : 'مصرف و اعتبار از آخرین اطلاعات ذخیره‌شدهٔ پنل نمایش داده می‌شود.' ?></p><?php endif; ?>
            </section>
            <?php $personLinks($personEvidence, false); ?>
            <?php if ($showDelivery && $link !== null): ?>
                <section class="aw-card ms-delivery" id="delivery" aria-labelledby="delivery-title" tabindex="-1">
                    <div><h2 id="delivery-title"<?= $focusSection ?>>🔗 اطلاعات تحویل اشتراک</h2>
                        <dl class="ms-facts">
                            <div><dt>👤 نام اشتراک</dt><dd><bdi><?= $escape($sub['username']) ?></bdi></dd></div>
                            <div><dt>شناسهٔ حساب در پنل سرویس</dt><dd><?= $providerId($sub) ?></dd></div>
                            <div><dt>📊 حجم کل</dt><dd><?= $total ?></dd></div>
                            <div><dt>📉 حجم باقی‌مانده</dt><dd><?= $remaining ?></dd></div>
                            <div><dt>⏳ اعتبار باقی‌مانده</dt><dd><?= $days ?></dd></div>
                        </dl>
                        <label class="aw-field" for="subscription-url">🔗 لینک اشتراک</label>
                        <div class="ms-link"><input id="subscription-url" dir="ltr" readonly value="<?= $escape($link) ?>">
                            <button class="btn btn-outline" type="button" data-copy-subscription>📋 <span>کپی</span></button></div>
                        <p class="aw-note" role="status" data-copy-notice></p>
                    </div>
                    <?php if ($qr !== null): ?><img width="180" height="180" src="<?= $escape($qr) ?>" alt="QR لینک اتصال اشتراک"><?php endif; ?>
                </section>
            <?php elseif ($showDelivery): ?>
                <section class="aw-card" id="delivery" aria-labelledby="delivery-title" tabindex="-1">
                    <h2 id="delivery-title"<?= $focusSection ?>>اطلاعات تحویل اشتراک</h2>
                    <p class="aw-notice" role="status">لینک فعلی اشتراک در دسترس نیست.</p>
                    <a class="btn btn-outline" href="<?= $escape($url(['delivery' => '1'] + $subscriptionHref)) ?>#delivery">بررسی دوبارهٔ لینک</a>
                </section>
            <?php endif; ?>
        <?php else: ?>
            <form class="aw-card aw-filter" method="post" action="<?= $escape($url(['tab' => $tab, 'sort' => $sort, 'status' => $filter] + ($debtOnly ? ['debt' => '1'] : []))) ?>">
                <?= $csrf ?><input type="hidden" name="_action" value="lookup">
                <label>جست‌وجو در <?= $tab === 'orders' ? 'سفارش‌های دستی' : 'اشتراک‌ها' ?>
                    <input name="q" type="search" dir="auto" maxlength="4000" autocomplete="off" placeholder="<?= $tab === 'orders' ? 'نام، شمارهٔ سفارش یا شناسهٔ اشتراک' : 'نام، شناسه یا لینک اشتراک' ?>" required></label>
                <div class="aw-filter__actions"><button class="btn btn-primary">🔎 جست‌وجو</button><?php if ($term !== ''): ?><a class="btn btn-outline" href="<?= $escape($url(['tab' => $tab])) ?>">🧹 پاک‌کردن جست‌وجو</a><?php endif; ?></div>
            </form>
        <?php endif; ?>
        <section class="aw-card" aria-labelledby="list-title">
            <div class="aw-card__head ms-list-head">
                <div><h2 id="list-title"><?= $sub !== null ? 'سفارش‌های این اشتراک' : (match ($tab) {'renew' => 'انتخاب اشتراک برای تمدید', 'attach' => 'انتخاب اشتراک برای ثبت بدهی', default => $tabs[$tab]}) ?></h2>
                    <?php if ($tab === 'subscriptions' && $sub === null): ?><p>روز و حجم از آخرین بررسی پنل</p><?php endif; ?>
                </div>
                <?php if ($sub === null && !in_array($tab, ['renew', 'attach'], true)): ?>
                    <nav class="aw-tabs ms-filters" aria-label="فیلتر فهرست">
                        <?php if ($tab === 'orders'): foreach ($filterIcons as $key => $emoji): ?>
                            <a href="<?= $escape($url(['status' => $filter === $key ? 'all' : $key] + $args)) ?>"<?= $filter === $key ? ' aria-current="page"' : '' ?>><?= $emoji ?> <?= ManualSales::FILTERS[$key] ?></a>
                        <?php endforeach; else: ?><a href="<?= $escape($url(['debt' => $debtOnly ? '0' : '1'] + $args)) ?>"<?= $debtOnly ? ' aria-current="true"' : '' ?>>💳 فقط بدهکارها</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>
            <?php if (in_array($failedRead, ['workspace', 'list', 'subscription'], true)): ?><p class="aw-note">فهرست در دسترس نیست.</p>
            <?php elseif ($rows === []): ?><p class="aw-note"><?= in_array($tab, ['renew', 'attach'], true) && $term === '' ? 'اشتراک مورد نظر را با فرم بالا پیدا کنید.' : 'در این صفحه موردی پیدا نشد.' ?></p>
            <?php else: ?>
                <div class="aw-table-wrap" role="region" aria-labelledby="list-title" tabindex="0"><table class="aw-table ms-table"><thead><tr>
                    <?php if (in_array($tab, ['renew', 'attach'], true)): ?><th>👤 نام اشتراک</th><th>📍 موقعیت</th><th>⚙️ عملیات</th>
                    <?php elseif ($tab === 'orders' || $sub !== null): echo $sortHeading('👤 نام اشتراک', 'name', 'name_desc'),
                        $sortHeading('💰 مبلغ (تومان)', 'amount', 'amount_asc'), $sortHeading('وضعیت عملیات و پرداخت', 'status', 'status_desc');
                    else: echo $sortHeading('👤 نام اشتراک', 'name', 'name_desc'), $sortHeading('⏳ روز / حجم مانده', 'quota', 'quota_desc'), $sortHeading('💰 بدهی (تومان)', 'debt', 'debt_asc'); endif; ?>
                </tr></thead><tbody>
                <?php foreach (array_slice($rows, 0, 8) as $row): ?>
                    <?php if (in_array($tab, ['renew', 'attach'], true)): $identity = $targetIdentity($row); ?>
                        <tr><td><bdi><?= $escape($row['username']) ?></bdi>
                            <?php if (isset($identity['id'])): ?><br>کد دفتر <bdi><?= $escape($identity['id']) ?></bdi>
                            <?php elseif (str_starts_with($row['key'], 'invoice:')): ?><br>کد فاکتور <bdi><?= $escape($row['id']) ?></bdi><?php endif; ?>
                        </td><td><?= $escape($row['panel']) ?></td>
                        <td><a class="btn btn-outline" href="<?= $escape($url(['target' => substr(hash('sha256', $row['key']), 0, 20)] + $args)) ?>"><?= $tab === 'attach' ? '📥 انتخاب' : '🔄 انتخاب' ?></a></td></tr>
                    <?php elseif ($tab === 'orders' || $sub !== null): ?>
                        <tr><td><a href="<?= $escape($url(['order' => $row['id'], 'from' => $sub !== null ? 'sub' : '', 'page' => $page] + $args)) ?>">
                            <?= $formatKind($row) ?> · <bdi><?= $escape($row['username']) ?></bdi><br><bdi><?= $escape($row['id']) ?></bdi></a></td>
                            <td><bdi><?= $ledgerAmount($row['amount']) ?></bdi></td>
                            <td><?= $operation($row) ?><br><?= $payment($row) ?>
                            <?php if (ManualSales::needsSettlementReview($row)): ?><br>تسویه نیازمند بررسی<?php endif; ?></td></tr>
                    <?php else: $usage = ManualSales::remaining($row); ?>
                        <tr><td><a href="<?= $escape($url(['subscription' => $row['id'], 'page' => $page] + $args)) ?>">
                            <span role="img" title="<?= $usage['description'] ?>" aria-label="<?= $usage['description'] ?>"><?= $usage['badge'] ?></span> <bdi><?= $escape($row['username']) ?></bdi><br><bdi><?= $escape($row['id']) ?></bdi></a></td>
                            <td><span class="ms-metric<?= $usage['low_days'] ? ' ms-metric--alert' : '' ?>"><?= $escape(Pagination::fx_persian_num($usage['days'])) ?></span>
                                <span aria-hidden="true"> / </span><span class="ms-metric<?= $usage['low_traffic'] ? ' ms-metric--alert' : '' ?>"><?= $escape(Pagination::fx_persian_num($usage['traffic'])) ?></span></td>
                            <td><strong class="ms-metric<?= $usage['high_debt'] ? ' ms-metric--alert' : '' ?>"><bdi><?= $ledgerAmount($row['debt']) ?></bdi></strong></td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
            <nav class="ms-pagination" aria-label="صفحه‌بندی فهرست">
                <?php if ($page > 0 && !in_array($failedRead, ['workspace', 'list', 'subscription'], true)): ?><a class="btn btn-outline" href="<?= $escape($url(['page' => $page - 1] + $args)) ?>">◀️ قبلی</a><?php endif; ?>
                <?php if (count($rows) > 8 && $page < 9999): ?><a class="btn btn-outline" href="<?= $escape($url(['page' => $page + 1] + $args)) ?>">▶️ بعدی</a><?php endif; ?>
            </nav>
        </section>
    <?php endif; ?>
</div></main></div></body></html>
