<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Services\Fulfillment\DeliveryState;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Wallet\Ledger\Ledger;
use PDO;
use Throwable;

/**
 * Handler stage. Inherited by value: $adminnumber, $pdo.
 * Inherited or exported by reference: $_csrf, $act, $agent_display, $otherservice, $paymentreports, $profileView, $query, $section, $setting, $st, $status, $status_class, $status_label, $user, $userCodes, $userGiftCodes, $value.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class UserRequest
{
    public static function handle(
        &$_csrf,
        &$act,
        $adminnumber,
        &$agent_display,
        &$otherservice,
        &$paymentreports,
        $pdo,
        &$profileView,
        &$query,
        &$section,
        &$setting,
        &$st,
        &$status,
        &$status_class,
        &$status_label,
        &$user,
        &$userCodes,
        &$userGiftCodes,
        &$value
    ) {
        $admin = \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo);
        \Faoxima\Admin\Web\Support\Csrf::fx_csrf_guard();

        $query = $pdo->prepare("SELECT * FROM user WHERE id=:id");
        $targetId = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
        $query->bindValue('id', $targetId, PDO::PARAM_STR);
        $query->execute();
        $user = $query->fetch(PDO::FETCH_ASSOC);
        if ($user === false) {
            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $targetId !== ''
                && \Faoxima\Admin\Security\WebAccess::allowsRole($admin, ['administrator'], $adminnumber ?? null)
                && \Faoxima\Admin\Activity\ActivityHistory::hasUser($pdo, $targetId)) {
                $user = ['id' => $targetId, 'username' => '', 'activity_archive' => true];
                $profileView = 'history';
                $status_class = 'badge-info';
                $status_label = 'بایگانی‌شده';
                return true;
            }
            http_response_code(404);
            echo 'کاربر یافت نشد.';
            return;
        }

        $profileView = UserProfile::view($_GET, PanelAccess::allows($admin, 'subscriptions.php', 'GET', $adminnumber));
        $listContext = UserProfile::listContext($_GET);
        $setting        = \Faoxima\Core\Database\Db::select("setting", "*", null, null);
        $otherservice   = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "otherservice", "select")['idreport'];
        $paymentreports = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "paymentreport", "select")['idreport'];


        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_action'])) {
            $targetUid = (string)($_GET['id'] ?? '');
            $act = (string)$_POST['_action'];
            if (in_array($act, ['user_status', 'user_balance_add', 'user_balance_lower', 'user_agent', 'user_set_discount', 'user_reseller_credit', 'user_access_policy',
                'user_discount_add', 'user_discount_edit', 'user_gift_add', 'user_gift_edit', 'user_code_delete'], true)) {
                \Faoxima\Admin\Web\Support\Csrf::fx_admin_require_access($pdo, ['administrator'], $adminnumber ?? null);
            }
            if ($act === 'user_access_policy') {
                $quota = is_string($_POST['test_quota'] ?? null) ? ServiceSearch::asciiDigits(trim($_POST['test_quota'])) : '';
                $verified = $_POST['verified'] ?? '';
                $previousQuota = $_POST['previous_quota'] ?? null;
                $previousVerify = $_POST['previous_verify'] ?? null;
                if (!preg_match('/^[0-9]{1,6}$/D', $quota) || (int) $quota > 100000 || !in_array($verified, ['0', '1'], true)
                    || !is_string($previousQuota) || !is_string($previousVerify)) {
                    $_SESSION['user_access_feedback'] = [$targetUid, false, 'سهمیهٔ آزمون باید عددی از صفر تا ۱۰۰٬۰۰۰ باشد.'];
                } else {
                    $update = $pdo->prepare("UPDATE user SET limit_usertest = ?, verify = ? WHERE id = ?
                        AND COALESCE(limit_usertest, '') = ? AND COALESCE(verify, '') = ?");
                    $update->execute([(int) $quota, $verified, $targetUid, $previousQuota, $previousVerify]);
                    $same = $update->rowCount() === 1 || ((int) $user['limit_usertest'] === (int) $quota && (string) $user['verify'] === $verified);
                    if ($same) {
                        \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('user', 'id', $targetUid);
                    }
                    $_SESSION['user_access_feedback'] = [$targetUid, $same, $same
                        ? 'احراز هویت و سهمیهٔ تست ذخیره شدند.' : 'مقادیر در این فاصله تغییر کرده‌اند. دوباره بررسی کنید.'];
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#user-access'), true, 303);
                exit;
            }
            if ($act === 'user_reseller_credit') {
                $mode = is_string($_POST['credit_mode'] ?? null) ? $_POST['credit_mode'] : '';
                $amount = is_string($_POST['credit_amount'] ?? null) ? $_POST['credit_amount'] : '';
                try {
                    \Faoxima\Wallet\Balance\ResellerCredit::updateUser($pdo, $targetUid, $mode, $amount);
                    $_SESSION['reseller_credit_feedback'] = [$targetUid, true, 'سقف بدهی کاربر ذخیره شد.'];
                } catch (\InvalidArgumentException $exception) {
                    $_SESSION['reseller_credit_feedback'] = [$targetUid, false, $exception->getMessage()];
                } catch (Throwable $exception) {
                    error_log('[user reseller credit] ' . $exception->getCode());
                    $_SESSION['reseller_credit_feedback'] = [$targetUid, false, 'ذخیرهٔ سقف بدهی ممکن نشد.'];
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#reseller-credit'), true, 303);
                exit;
            }
            if ($act === 'user_status' && $targetUid !== '') {
                $status = (string)($_POST['status'] ?? '');
                if (in_array($status, ['block', 'active'], true)) {
                    if ($status === 'block') {
                        $textblok = "کاربر با آیدی عددی {$_GET['id']} در ربات مسدود گردید \n\n<blockquote>ادمین مسدود کننده : پنل تحت وب</blockquote>\n<blockquote>نام کاربری : {$_SESSION['user']}</blockquote>";
                        if (strlen($setting['Channel_Report']) > 0) {
                            telegram('sendmessage', [
                                'chat_id'           => $setting['Channel_Report'],
                                'message_thread_id' => $otherservice,
                                'text'              => $textblok,
                                'parse_mode'        => "HTML"
                            ]);
                        }
                    } else {
                        sendmessage($_GET['id'], \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_panel_user_unblocked_notice', "✳️ حساب کاربری شما از مسدودی خارج شد ✳️\nاکنون میتوانید از ربات استفاده کنید "), null, 'HTML');
                    }
                    \Faoxima\Admin\Users\UserStatus::change($targetUid, $status, 'update');
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#account-state'), true, 303);
                exit;
            }
            if (in_array($act, ['user_balance_add', 'user_balance_lower'], true)) {
                $isCredit = $act === 'user_balance_add';
                $raw = $_POST[$isCredit ? 'priceadd' : 'pricelow'] ?? '';
                $digits = is_string($raw) ? str_replace([',', '٬'], '', ServiceSearch::asciiDigits(trim($raw))) : '';
                $amount = preg_match('/^[0-9]{1,10}$/D', $digits) === 1 ? (int) $digits : 0;
                $operation = is_string($_POST['adjustment'] ?? null) ? $_POST['adjustment'] : '';
                $reason = is_string($_POST['reason'] ?? null) ? trim($_POST['reason']) : '';
                $profile = UserProfile::url($targetUid, $listContext, 'wallet');
                try {
                    $applied = Ledger::adjustByAdmin($pdo, $targetUid, (string) $admin['id_admin'], $isCredit ? 'credit' : 'debit', $amount, $reason, $operation);
                    $_SESSION['wallet_adjustment_feedback'] = ['user' => $targetUid, 'ok' => true, 'message' =>
                        ($applied ? 'تغییر موجودی ثبت شد.' : 'این تغییر موجودی قبلاً ثبت شده است.') . ' شمارهٔ پیگیری ' . $operation];
                    if ($applied) {
                        $verb = $isCredit ? 'به کیف پول شما اضافه شد' : 'از کیف پول شما کسر شد';
                        $notice = sprintf('مبلغ %s تومان %s. شمارهٔ پیگیری <code>%s</code>', number_format($amount), $verb, $operation);
                        try {
                            sendmessage($targetUid, $notice, null, 'HTML');
                            if (!empty($setting['Channel_Report'])) {
                                telegram('sendmessage', [
                                    'chat_id' => $setting['Channel_Report'],
                                    'message_thread_id' => $paymentreports,
                                    'text' => 'تغییر دستی کیف پول کاربر <code>' . htmlspecialchars($targetUid, ENT_QUOTES, 'UTF-8') . '</code>\n' . $notice,
                                    'parse_mode' => 'HTML',
                                ]);
                            }
                        } catch (Throwable $noticeError) {
                            error_log('[wallet adjustment] notification failed for ' . $operation);
                        }
                    }
                } catch (Throwable $error) {
                    $_SESSION['wallet_adjustment_feedback'] = ['user' => $targetUid, 'ok' => false, 'message' => match ($error->getMessage()) {
                        'invalid_adjustment' => 'مبلغ معتبر و دلیل تغییر موجودی را وارد کنید.',
                        'balance_out_of_range' => 'ماندهٔ نهایی خارج از محدودهٔ قابل ثبت است. مبلغ کوچک‌تری وارد کنید.',
                        'adjustment_conflict' => 'این شمارهٔ درخواست قبلاً با اطلاعات دیگری ثبت شده است.',
                        default => 'ثبت تغییر موجودی تأیید نشد. سوابق کیف پول را بررسی کنید.',
                    }];
                }
                header('Location: ' . $profile, true, 303);
                exit;
            }
            if ($act === 'user_agent' && $targetUid !== '') {
                $agent = $_POST['agent'] ?? '';
                $saved = false;
                $message = 'یک سطح کاربری معتبر انتخاب کنید.';
                if (in_array($agent, ['f', 'n', 'n2'], true)) {
                    try {
                        $change = $pdo->prepare('UPDATE user SET agent = ? WHERE id = ? AND agent <=> ?');
                        $change->execute([$agent, $user['id'], $user['agent']]);
                        $saved = $change->rowCount() === 1;
                        if (!$saved) {
                            $actual = $pdo->prepare('SELECT agent FROM user WHERE id = ?');
                            $actual->execute([$user['id']]);
                            $saved = $actual->fetchColumn() === $agent;
                        }
                        if ($saved) {
                            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('user', 'id', (string) $user['id']);
                        }
                        $message = $saved ? 'سطح کاربری ذخیره شد.' : 'سطح کاربری در این فاصله تغییر کرده است. دوباره بررسی کنید.';
                    } catch (Throwable $error) {
                        error_log('[user level] ' . $error->getCode());
                        $message = 'ذخیرهٔ سطح کاربری ممکن نشد. دوباره تلاش کنید.';
                    }
                }
                $_SESSION['user_agent_feedback'] = [(string) $user['id'], $saved, $message];
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#profile-terms'), true, 303);
                exit;
            }
            if ($act === 'user_message' && $targetUid !== '') {
                $message = is_string($_POST['textmessage'] ?? null) ? trim($_POST['textmessage']) : '';
                $deliveryState = null;
                if ($message !== '') {
                    $messagetext = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_panel_user_admin_message_tpl', "📥 یک پیام از مدیریت برای شما ارسال شد.\n\nمتن پیام : {message}"), ['message' => $message]);
                    $delivery = sendmessage($targetUid, $messagetext, null, 'HTML');
                    \Faoxima\Admin\Activity\ActivityHistory::recordAdminMessage($pdo, $targetUid, $delivery);
                    $deliveryState = DeliveryState::deliveryResultState($delivery);
                    if (strlen($setting['Channel_Report']) > 0) {
                        $author = htmlspecialchars((string) $_SESSION['user'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $body = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $textmsg = "📌 پیام مدیریت ارسال شد\n\n<blockquote>🪪 ادمین : {$author}</blockquote>\n<blockquote>👤 گیرنده : {$targetUid}</blockquote>\n<blockquote>متن : {$body}</blockquote>";
                        telegram('sendmessage', [
                            'chat_id'           => $setting['Channel_Report'],
                            'message_thread_id' => $otherservice,
                            'text'              => $textmsg,
                            'parse_mode'        => "HTML"
                        ]);
                    }
                }
                $_SESSION['user_message_feedback'] = [$targetUid, $deliveryState === 'confirmed', match ($deliveryState) {
                    'confirmed' => 'ارسال پیام در تلگرام تأیید شد.',
                    'failed' => 'ارسال پیام ناموفق بود.',
                    null => 'متن پیام را وارد کنید.',
                    default => 'وضعیت ارسال پیام نامشخص است.',
                }];
                header('Location: ' . UserProfile::url($targetUid, $listContext, $profileView), true, 303);
                exit;
            }
            if ($act === 'user_discount_add' && $targetUid !== '') {
                $code    = trim((string)($_POST['codeDiscount'] ?? ''));
                $vtype   = (string)($_POST['value_type'] ?? 'percent');
                $section = (string)($_POST['section'] ?? 'all');
                $value   = (string)($_POST['price'] ?? '0');
                $limit   = (int)($_POST['limitDiscount'] ?? 0);
                if (preg_match('/^[A-Za-z0-9_\-]{2,40}$/', $code)
                    && in_array($vtype, ['percent', 'amount', 'free'], true)
                    && in_array($section, ['all', 'buy', 'extend', 'volume', 'time', 'charge'], true)) {
                    if ($vtype === 'free') $value = '0';
                    try {
                        $dup = $pdo->prepare("SELECT 1 FROM DiscountSell WHERE codeDiscount = :c LIMIT 1");
                        $dup->execute([':c' => $code]);
                        if (!$dup->fetchColumn()) {
                            $st = $pdo->prepare(
                                "INSERT INTO DiscountSell
                         (codeDiscount, price, limitDiscount, agent, usefirst, useuser, code_product, code_panel, time, type, usedDiscount, section, value_type, target_user, status)
                         VALUES (:c, :p, :l, 'allusers', '0', '0', 'all', '/all', '0', :sec, '0', :sec2, :vt, :tg, 'active')"
                            );
                            $st->execute([':c' => $code, ':p' => $value, ':l' => (string)$limit, ':sec' => $section, ':sec2' => $section, ':vt' => $vtype, ':tg' => $targetUid]);
                        }
                    } catch (\Throwable $e) {  }
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#user-private-codes'), true, 303);
                exit;
            }
            if ($act === 'user_discount_edit' && $targetUid !== '') {
                $id      = (int)($_POST['id'] ?? 0);
                $code    = trim((string)($_POST['codeDiscount'] ?? ''));
                $vtype   = (string)($_POST['value_type'] ?? 'percent');
                $section = (string)($_POST['section'] ?? 'all');
                $value   = (string)($_POST['price'] ?? '0');
                $limit   = (int)($_POST['limitDiscount'] ?? 0);
                if ($id > 0
                    && preg_match('/^[A-Za-z0-9_\-]{2,40}$/', $code)
                    && in_array($vtype, ['percent', 'amount', 'free'], true)
                    && in_array($section, ['all', 'buy', 'extend', 'volume', 'time', 'charge'], true)) {
                    if ($vtype === 'free') $value = '0';
                    try {
                        $dup = $pdo->prepare("SELECT 1 FROM DiscountSell WHERE codeDiscount = :c AND id <> :id LIMIT 1");
                        $dup->execute([':c' => $code, ':id' => $id]);
                        if (!$dup->fetchColumn()) {
                            $st = $pdo->prepare(
                                "UPDATE DiscountSell
                            SET codeDiscount = :c, price = :p, limitDiscount = :l,
                                section = :sec, type = :sec2, value_type = :vt
                          WHERE id = :id AND target_user = :tg"
                            );
                            $st->execute([':c' => $code, ':p' => $value, ':l' => (string)$limit, ':sec' => $section, ':sec2' => $section, ':vt' => $vtype, ':id' => $id, ':tg' => $targetUid]);
                        }
                    } catch (\Throwable $e) {  }
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#user-private-codes'), true, 303);
                exit;
            }
            if ($act === 'user_gift_add' && $targetUid !== '') {
                $code  = trim((string)($_POST['code'] ?? ''));
                $price = (int)($_POST['gift_price'] ?? 0);
                $limit = (int)($_POST['gift_limit'] ?? 0);
                if (preg_match('/^[A-Za-z0-9_\-]{2,40}$/', $code) && $price > 0) {
                    try {
                        $dup = $pdo->prepare("SELECT 1 FROM Discount WHERE code = :c LIMIT 1");
                        $dup->execute([':c' => $code]);
                        if (!$dup->fetchColumn()) {
                            $st = $pdo->prepare(
                                "INSERT INTO Discount (code, price, limituse, limitused, target_user, status)
                         VALUES (:c, :p, :l, '0', :tg, 'active')"
                            );
                            $st->execute([':c' => $code, ':p' => (string)$price, ':l' => (string)$limit, ':tg' => $targetUid]);
                        }
                    } catch (\Throwable $e) {  }
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#user-private-codes'), true, 303);
                exit;
            }
            if ($act === 'user_gift_edit' && $targetUid !== '') {
                $id    = (int)($_POST['id'] ?? 0);
                $code  = trim((string)($_POST['code'] ?? ''));
                $price = (int)($_POST['gift_price'] ?? 0);
                $limit = (int)($_POST['gift_limit'] ?? 0);
                if ($id > 0 && preg_match('/^[A-Za-z0-9_\-]{2,40}$/', $code) && $price > 0) {
                    try {
                        $dup = $pdo->prepare("SELECT 1 FROM Discount WHERE code = :c AND id <> :id LIMIT 1");
                        $dup->execute([':c' => $code, ':id' => $id]);
                        if (!$dup->fetchColumn()) {
                            $st = $pdo->prepare(
                                "UPDATE Discount SET code = :c, price = :p, limituse = :l WHERE id = :id AND target_user = :tg"
                            );
                            $st->execute([':c' => $code, ':p' => (string)$price, ':l' => (string)$limit, ':id' => $id, ':tg' => $targetUid]);
                        }
                    } catch (\Throwable $e) {  }
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#user-private-codes'), true, 303);
                exit;
            }
            if ($act === 'user_code_delete' && $targetUid !== '') {
                $id   = (int)($_POST['id'] ?? 0);
                $kind = (string)($_POST['kind'] ?? '');
                if ($id > 0) {
                    try {
                        if ($kind === 'gift') {
                            $pdo->prepare("DELETE FROM Discount WHERE id = :id AND target_user = :u")->execute([':id' => $id, ':u' => $targetUid]);
                        } else {
                            $pdo->prepare("DELETE FROM DiscountSell WHERE id = :id AND target_user = :u")->execute([':id' => $id, ':u' => $targetUid]);
                        }
                    } catch (\Throwable $e) {  }
                }
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings', '#user-private-codes'), true, 303);
                exit;
            }
            if ($act === 'user_set_discount' && $targetUid !== '') {
                $pd = (int)($_POST['pricediscount'] ?? 0);
                if ($pd < 0)   $pd = 0;
                if ($pd > 100) $pd = 100;
                \Faoxima\Core\Database\Db::update("user", "pricediscount", $pd, "id", $targetUid);
                header('Location: ' . UserProfile::url($targetUid, $listContext, 'settings'), true, 303);
                exit;
            }
        }

        $userCodes = [];
        $userGiftCodes = [];
        if ($profileView === 'settings') {
            try {
                $st = $pdo->prepare("SELECT * FROM DiscountSell WHERE target_user = :u ORDER BY id DESC");
                $st->execute([':u' => (string)($_GET['id'] ?? '')]);
                $userCodes = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {  }
            try {
                $st = $pdo->prepare("SELECT * FROM Discount WHERE target_user = :u ORDER BY id DESC");
                $st->execute([':u' => (string)($_GET['id'] ?? '')]);
                $userGiftCodes = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {  }
        }


        $status_label   = ($user['User_Status'] == 'block') ? 'مسدود' : 'فعال';
        $status_class   = ($user['User_Status'] == 'block') ? 'badge-danger' : 'badge-success';

        $_csrf = \Faoxima\Admin\Web\Support\Csrf::fx_csrf_token();

        $agent_types = [
            'f'  => 'کاربر عادی',
            'n'  => 'نماینده معمولی',
            'n2' => 'نماینده پیشرفته'
        ];
        $agent_display = isset($agent_types[$user['agent']]) ? $agent_types[$user['agent']] : 'نامشخص';

        return true;
    }
}
