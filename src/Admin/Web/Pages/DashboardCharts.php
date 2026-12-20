<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\Icons;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;
use Faoxima\Services\Subscriptions\ServiceSearch;
use PDO;

/**
 * Handler stage. Inherited by value: $adminWebPage, $pdo.
 * Inherited or exported by reference: $cat, $cfg, $items, $json_data, $json_labels, $payload, $r, $resultcontsell, $resultcount, $resultcountday, $st, $stmt, $total_income.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class DashboardCharts
{
    public static function handle(
        $adminWebPage,
        $installationOwner,
        &$cat,
        &$cfg,
        &$items,
        &$json_data,
        &$json_labels,
        &$payload,
        $pdo,
        &$r,
        &$resultcontsell,
        &$resultcount,
        &$resultcountday,
        &$st,
        &$stmt,
        &$total_income
    ) {
        if (($adminWebPage ?? null) !== 'index.php') {
            return;
        }

        $admin = Csrf::fx_admin_require_access($pdo);
        $canManage = WebAccess::allowsRole($admin, ['administrator'], $installationOwner);
        if (($_GET['ajax'] ?? null) === 'chart') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            if (!$canManage) {
                http_response_code(403);
                exit(json_encode(['ok' => false, 'error' => 'forbidden']));
            }
            $range = $_GET['range'] ?? '7d';
            if (!in_array($range, ['24h', '7d', '3m', 'custom'], true)) $range = '7d';
            $days  = isset($_GET['days']) ? (int)$_GET['days'] : 7;
            try {
                $payload = \Faoxima\Admin\Web\Pages\IndexRequestHelpers::faoxima_chart_data($pdo, $range, $days);
                echo json_encode(['ok' => true] + $payload, JSON_UNESCAPED_UNICODE);
            } catch (\Throwable $e) {
                http_response_code(500);
                error_log('[dashboard chart] ' . $e::class);
                echo json_encode(['ok' => false, 'error' => 'unavailable']);
            }
            exit;
        }

        if (isset($_GET['ajax']) && $_GET['ajax'] === 'search') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            $posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
            Csrf::fx_csrf_guard();
            $raw = $posted ? ($_POST['q'] ?? '') : ($_GET['q'] ?? '');
            $q = is_string($raw) ? trim($raw) : '';
            $numeric = ServiceSearch::numericId($q);
            $private = ServiceSearch::isPrivate($q);
            $qLen = function_exists('mb_strlen') ? mb_strlen($q) : strlen($q);
            if (($qLen < 2 && $numeric === null) || strlen($q) > ServiceSearch::MAX_QUERY_LENGTH || ($private && !$posted)) {
                echo json_encode(['ok' => true, 'groups' => []], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $groups = [];
            if ($canManage) {
                try {
                    $rows = SubscriptionsPage::listing($pdo, '', $q, '', '', 1, 6)['rows'];
                    $items = [];
                    foreach ($rows as $row) {
                        $id = $row['panel_user_id'] ?? ServiceSearch::cachedPanelUserId($row);
                        $items[] = [
                            'title' => $row['username'],
                            'sub' => $row['Service_location'] . ' · ' . ($row['owner_username'] ?: $row['id_user'])
                                . ($id === null ? '' : ' · شناسه ' . $id),
                            'url' => 'subscriptions.php?id=' . rawurlencode($row['id_invoice']),
                        ];
                    }
                    if ($items !== []) {
                        $groups[] = ['type' => 'subscriptions', 'label' => 'اشتراک‌ها', 'icon' => Icons::icon('list'), 'items' => $items];
                    }
                } catch (\Throwable $e) {
                    error_log('[search] subscriptions: ' . $e::class);
                }
            }
            if ($private) {
                echo json_encode(['ok' => true, 'groups' => $groups], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $navigation = PanelNavigation::search($admin, $installationOwner, $q, $pdo);
            if ($navigation !== []) {
                $groups[] = ['type' => 'navigation', 'label' => 'صفحه‌های پنل', 'icon' => Icons::icon('list'), 'items' => $navigation];
            }
            try {
                [$condition, $params] = \Faoxima\Admin\Users\UserSearch::condition($pdo, $q);
                $st = $pdo->prepare("SELECT id, username, namecustom, number FROM user WHERE $condition ORDER BY (id + 0) DESC LIMIT 8");
                $st->execute($params);
                $items = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $uname = (string)($r['username'] ?? '');
                    if ($uname === '' || $uname === 'none') $uname = (string)($r['namecustom'] ?? '');
                    $title = ($uname !== '' && $uname !== 'none') ? $uname : (string)$r['id'];
                    $sub = 'آیدی: ' . (string)$r['id'];
                    $num = (string)($r['number'] ?? '');
                    if ($canManage && $num !== '' && $num !== 'none') $sub .= ' — ' . $num;
                    $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'user.php?id=' . urlencode((string)$r['id'])];
                }
                if ($items) $groups[] = ['type' => 'users', 'label' => 'کاربران', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('users', 'svg-icon'), 'items' => $items];
            } catch (\Throwable $e) { error_log('[search] users: ' . $e::class); }
            try {
                $filter = $numeric !== null ? '(id_invoice = ? OR id_user = ?)'
                    : "(id_invoice LIKE ? ESCAPE '!' OR id_user LIKE ? ESCAPE '!' OR username LIKE ? ESCAPE '!' OR name_product LIKE ? ESCAPE '!')";
                $st = $pdo->prepare("SELECT id_invoice, id_user, username, name_product, price_product FROM invoice WHERE $filter AND name_product != 'سرویس تست' ORDER BY (time_sell + 0) DESC LIMIT 6");
                $st->execute($numeric !== null ? [$numeric, $numeric] : [$like, $like, $like, $like]);
                $items = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $title = (string)$r['name_product'];
                    $cfg = (string)($r['username'] ?? '');
                    if ($cfg !== '') $title .= ' — ' . $cfg;
                    $sub = 'سفارش: ' . (string)$r['id_invoice'] . ' — ' . number_format((float)$r['price_product']) . ' تومان';
                    $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'invoice.php?q=' . urlencode('order:' . (string) $r['id_invoice'])];
                }
                if ($items) $groups[] = ['type' => 'invoices', 'label' => 'سفارش‌های خرید', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('receipt', 'svg-icon'), 'items' => $items];
            } catch (\Throwable $e) { error_log('[search] invoices: ' . $e::class); }
            try {
                $st = $pdo->prepare("SELECT id, name_product, price_product, category FROM product WHERE id LIKE ? ESCAPE '!' OR name_product LIKE ? ESCAPE '!' OR category LIKE ? ESCAPE '!' ORDER BY id ASC LIMIT 6");
                $st->execute([$like, $like, $like]);
                $items = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $title = (string)$r['name_product'];
                    $sub = number_format((float)$r['price_product']) . ' تومان';
                    $cat = (string)($r['category'] ?? '');
                    if ($cat !== '') $sub .= ' — ' . $cat;
                    $items[] = ['title' => $title, 'sub' => $sub, 'url' => ($canManage ? 'productedit.php?id=' : 'product.php?q=') . urlencode((string)$r['id'])];
                }
                if ($items) $groups[] = ['type' => 'products', 'label' => 'محصولات', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('package', 'svg-icon'), 'items' => $items];
            } catch (\Throwable $e) { error_log('[search] products: ' . $e::class); }
            if ($canManage) {
                try {
                    $st = $pdo->prepare("SELECT id_user, id_order, price, Payment_Method FROM Payment_report WHERE id_order LIKE ? ESCAPE '!' OR id_user LIKE ? ESCAPE '!' ORDER BY time DESC LIMIT 6");
                    $st->execute([$like, $like]);
                    $items = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $title = 'پیگیری: ' . (string)$r['id_order'];
                        $sub = 'کاربر ' . (string)$r['id_user'] . ' — ' . number_format((float)$r['price']) . ' تومان';
                        $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'payment.php?q=' . urlencode($q)];
                    }
                    if ($items) $groups[] = ['type' => 'payments', 'label' => 'تراکنش‌ها', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('money-bill', 'svg-icon'), 'items' => $items];
                } catch (\Throwable $e) { error_log('[search] payments: ' . $e::class); }
            }
            try {
                $st = $pdo->prepare("SELECT id, id_user, username, type, price FROM service_other WHERE id_user LIKE ? OR username LIKE ? ORDER BY id DESC LIMIT 6");
                $st->execute([$like, $like]);
                $items = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $title = (string)($r['username'] ?? '');
                    if ($title === '') $title = 'سرویس #' . (string)$r['id'];
                    $sub = 'کاربر ' . (string)$r['id_user'];
                    $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'service.php?q=' . urlencode($q)];
                }
                if ($items) $groups[] = ['type' => 'services', 'label' => 'سرویس‌ها', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('server', 'svg-icon'), 'items' => $items];
            } catch (\Throwable $e) { error_log('[search] services: ' . $e::class); }
            if ($canManage) {
                try {
                    $st = $pdo->prepare("SELECT id, id_user, id_order, id_invoice, price FROM Payment_report WHERE id_user LIKE ? ESCAPE '!' OR id_order LIKE ? ESCAPE '!' OR id_invoice LIKE ? ESCAPE '!' ORDER BY id DESC LIMIT 6");
                    $st->execute([$like, $like, $like]);
                    $items = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $title = 'درخواست #' . (string)$r['id'] . ' — کاربر ' . (string)$r['id_user'];
                        $sub = number_format((float)$r['price']) . ' تومان';
                        $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'cancelService.php?q=' . urlencode($q)];
                    }
                    if ($items) $groups[] = ['type' => 'requests', 'label' => 'درخواست‌ها', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('list', 'svg-icon'), 'items' => $items];
                } catch (\Throwable $e) { error_log('[search] requests: ' . $e::class); }
            }
            if (PanelAccess::allows($admin, 'tickets.php', 'GET', $installationOwner)) {
                try {
                    $st = $pdo->prepare("SELECT s.Tracking, s.iduser, s.name_departman, s.status, s.text FROM support_message s INNER JOIN (SELECT Tracking, MIN(id) mid FROM support_message WHERE Tracking LIKE ? OR iduser LIKE ? OR text LIKE ? GROUP BY Tracking ORDER BY MAX(id) DESC LIMIT 6) f ON s.id = f.mid");
                    $st->execute([$like, $like, $like]);
                    $items = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $subj = '';
                        if (preg_match('/\[\[subj:([^\]]*)\]\]/u', (string)$r['text'], $m)) $subj = trim($m[1]);
                        $title = $subj !== '' ? $subj : ('تیکت ' . (string)$r['Tracking']);
                        $sub = 'کد: ' . (string)$r['Tracking'] . ' — کاربر ' . (string)$r['iduser'];
                        $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'tickets.php?t=' . urlencode((string)$r['Tracking'])];
                    }
                    if ($items) $groups[] = ['type' => 'tickets', 'label' => 'تیکت‌ها', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('message', 'svg-icon'), 'items' => $items];
                } catch (\Throwable $e) { error_log('[search] tickets: ' . $e::class); }
            }
            if ($canManage) {
                try {
                    $st = $pdo->prepare("SELECT id, namerecord, username, codeproduct, status FROM manualsell WHERE namerecord LIKE ? OR username LIKE ? OR codeproduct LIKE ? ORDER BY id DESC LIMIT 6");
                    $st->execute([$like, $like, $like]);
                    $items = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $title = (string)($r['namerecord'] ?? '');
                        if ($title === '') $title = 'کانفیگ #' . (string)$r['id'];
                        $sub = (string)($r['codeproduct'] ?? '');
                        $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'manual_service.php?q=' . urlencode($q)];
                    }
                    if ($items) $groups[] = ['type' => 'manual_sales', 'label' => 'فروش دستی', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('cart-check', 'svg-icon'), 'items' => $items];
                } catch (\Throwable $e) { error_log('[search] manual_sales: ' . $e::class); }
            }
            if ($canManage) {
                try {
                    $st = $pdo->prepare("SELECT nm.id, nm.shelf_id, nm.assigned_user, nm.status, sh.name AS shelf_name FROM nm_config_stock nm LEFT JOIN nm_stock_shelves sh ON sh.id = nm.shelf_id WHERE nm.assigned_user LIKE ? OR nm.content LIKE ? OR nm.sub_link LIKE ? ORDER BY nm.id DESC LIMIT 6");
                    $st->execute([$like, $like, $like]);
                    $items = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $title = (string)($r['shelf_name'] ?? ('انبار #' . (string)$r['shelf_id']));
                        $assigned = (string)($r['assigned_user'] ?? '');
                        $sub = $assigned !== '' ? ('کاربر: ' . $assigned) : ('کانفیگ #' . (string)$r['id']);
                        $items[] = ['title' => $title, 'sub' => $sub, 'url' => 'stock.php?shelf=' . urlencode((string)$r['shelf_id']) . '&q=' . urlencode($q)];
                    }
                    if ($items) $groups[] = ['type' => 'national_net', 'label' => 'انبار شبکه ملی', 'icon' => \Faoxima\Admin\Web\Support\Icons::icon('package', 'svg-icon'), 'items' => $items];
                } catch (\Throwable $e) { error_log('[search] national_net: ' . $e::class); }
            }
            echo json_encode(['ok' => true, 'groups' => $groups], JSON_UNESCAPED_UNICODE);
            exit;
        }


        $datefirstday = time() - 86400;


        @set_time_limit(20);


        $total_income = \Faoxima\Admin\Reporting\Statistics::rx_stats_total_sales_amount($pdo);


        $resultcount = \Faoxima\Admin\Reporting\Statistics::rx_stats_total_users($pdo);


        $stmt = $pdo->prepare("SELECT COUNT(*) FROM user WHERE register > :time_register AND register != 'none'");
        $stmt->bindValue(':time_register', $datefirstday, PDO::PARAM_INT);
        $stmt->execute();
        $resultcountday = (int)$stmt->fetchColumn();


        $resultcontsell = \Faoxima\Admin\Reporting\Statistics::rx_stats_total_sales_count($pdo);


        $initialChart = \Faoxima\Admin\Web\Pages\IndexRequestHelpers::faoxima_chart_data($pdo, '7d');
        $json_labels  = json_encode($initialChart['labels'], JSON_UNESCAPED_UNICODE);
        $json_data    = json_encode($initialChart['data']);


        $__VALID = "(status = 'active' OR status = 'end_of_time' OR status = 'end_of_volume' OR status = 'sendedwarn' OR status = 'send_on_hold')";

        return true;
    }
}
