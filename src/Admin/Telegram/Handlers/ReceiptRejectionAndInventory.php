<?php

namespace Faoxima\Admin\Telegram\Handlers;

use Faoxima\Core\Database\PdoQueries;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

/**
 * Handler stage. Inherited by value: $adminAction, $adminExecution, $backadmin, $callback_query_id, $cmAuto, $cmBack, $cmConf, $cmMan, $cmRej, $from_id, $keyboardadmin, $message_id, $paymentreports, $setting, $text, $text_inline, $update, $user, $username.
 * Inherited or exported by reference: none.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ReceiptRejectionAndInventory
{
    public static function handle(
        $adminAction,
        $adminExecution,
        $backadmin,
        $callback_query_id,
        $cmAuto,
        $cmBack,
        $cmConf,
        $cmMan,
        $cmRej,
        $from_id,
        $keyboardadmin,
        $message_id,
        $paymentreports,
        $setting,
        $text,
        $text_inline,
        $update,
        $user,
        $username
    ) {
        if (!isset($adminExecution) || !$adminExecution instanceof \Faoxima\Admin\Security\TelegramAccess) {
            return;
        }

        if ((string) $adminExecution->senderId !== (string) $from_id) {
            return;
        }

        if ($adminAction >= 2 && $adminAction <= 8) {
            $pdo = \Faoxima\Api\Runtime\Db::pdo();
            if (!ManualCrypto::receiptReviewer($pdo, (string) $from_id)) {
                return;
            }
        }

        switch ($adminAction) {
        case 1:
            if (!isset($update['message']) && empty($text)) { return; }
            $Payment_report = \Faoxima\Core\Database\Db::select("Payment_report", "*", "id_order", $user['Processing_value_one'], "select");
            \Faoxima\Core\Database\Db::update("Payment_report", "dec_not_confirmed", $text, "id_order", $user['Processing_value_one']);
            $text_reject = "❌ کاربر گرامی پرداخت شما به دلیل زیر رد گردید.
✍️ $text
🛒 کد پیگیری پرداخت: {$user['Processing_value_one']}
                ";
            $_reject_origin = explode(':', (string) ($user['Processing_value_four'] ?? ''), 3);
            $_reject_chat_id = $_reject_origin[0] ?? '';
            $_reject_message_id = $_reject_origin[1] ?? '';
            $_reject_thread_id = (int) ($_reject_origin[2] ?? 0);
            if ($_reject_chat_id === '' || $_reject_message_id === '') {
                $_reject_chat_id = (string) ($Payment_report['report_chat_id'] ?? '');
                $_reject_message_id = (string) ($Payment_report['report_message_id'] ?? '');
                $_reject_thread_id = (int) ($Payment_report['report_thread_id'] ?? 0);
            }
            $_reject_confirmed_text = "❌ رسید پرداخت رد شد.

اطلاعات :
<blockquote>💸 روش پرداخت : {$Payment_report['Payment_Method']}</blockquote>
<blockquote>👤آیدی عددی  ادمین رد کننده : $from_id</blockquote>
<blockquote>نام کاربری ادمین رد کننده : @$username</blockquote>
<blockquote>💰 مبلغ پرداخت : " . \Faoxima\Core\Support\Formatting::rxFormatToman($Payment_report['price']) . "</blockquote>
<blockquote>دلیل رد کردن : $text</blockquote>
<blockquote>👤 ایدی عددی کاربر: {$Payment_report['id_user']}</blockquote>";
            if ($_reject_chat_id !== '' && $_reject_message_id !== '') {
                Editmessagetext($_reject_chat_id, $_reject_message_id, $_reject_confirmed_text, null, 'HTML', $_reject_thread_id > 0 ? $_reject_thread_id : null);
                \Faoxima\Core\Database\Db::update("user", "Processing_value_four", "", "id", $from_id);
            }
            $_reject_admin_msg_chat = $update['message']['chat']['id'] ?? null;
            $_reject_admin_msg_id = $update['message']['message_id'] ?? null;
            if ($_reject_admin_msg_chat && $_reject_admin_msg_id) {
                $_reject_del_result = deletemessage($_reject_admin_msg_chat, $_reject_admin_msg_id);
                if (function_exists('rx_log_event') && (!is_array($_reject_del_result) || empty($_reject_del_result['ok']))) {
                    rx_log_event('REJECT_DEC_DELETE_FAILED', 'Failed to delete admin reason message', [
                        'chat_id' => $_reject_admin_msg_chat,
                        'message_id' => $_reject_admin_msg_id,
                        'result' => $_reject_del_result,
                    ]);
                }
            } else {
                if (function_exists('rx_log_event')) {
                    rx_log_event('REJECT_DEC_DELETE_SKIPPED', 'No message context to delete', [
                        'update_message_isset' => isset($update['message']),
                    ]);
                }
            }
            $_target_user_id = $Payment_report['id_user'] ?? null;
            if ($_target_user_id) { sendmessage($_target_user_id, $text_reject, null, 'HTML'); }
            \Faoxima\Telegram\Navigation\Steps::step('home', $from_id);
            break;
        case 2:
            $cmOrderId = (string) $cmConf[1];
            $cmPayment = self::openReview($pdo, $cmOrderId, (string) $from_id, $update, 'approve', 'home');
            if ($cmPayment === null) {
                self::unavailable($callback_query_id);
                return;
            }
            $cmAutoIrr = (int) ($cmPayment['price'] ?? 0);
            $cmCoinAmtPick = (string) ($cmPayment['crypto_amount'] ?? '');
            $cmCoinAmtPick = rtrim(rtrim(number_format((float) $cmCoinAmtPick, 9, '.', ''), '0'), '.');
            $cmPickMsg = "🟢 <b>تایید درخواست بررسی دستی</b>\n\n"
                       . "🛒 کد پیگیری: <code>{$cmOrderId}</code>\n"
                       . "👤 کاربر: <code>{$cmPayment['id_user']}</code>\n"
                       . "💎 ارز: " . htmlspecialchars((string) $cmPayment['crypto_currency']) . "\n"
                       . "🪙 مقدار: <code>{$cmCoinAmtPick}</code>\n"
                       . "💵 معادل خودکار: <b>" . number_format($cmAutoIrr) . " تومان</b>\n\n"
                       . "👇 روش تایید را انتخاب کنید:";
            $cmPickKb = json_encode([
                'inline_keyboard' => [
                    [['text' => '⚡ تایید با همان مبلغ خودکار', 'callback_data' => 'cmauto_' . $cmOrderId]],
                    [['text' => '✏️ ویرایش مبلغ و تایید',       'callback_data' => 'cmmanual_' . $cmOrderId]],
                    [['text' => '🔙 بازگشت',                     'callback_data' => 'cmback_' . $cmOrderId]],
                ],
            ], JSON_UNESCAPED_UNICODE);
            $hasPhoto = !empty($update['callback_query']['message']['photo']);
            telegram($hasPhoto ? 'editMessageCaption' : 'editMessageText', [
                'chat_id' => $from_id, 'message_id' => $update['callback_query']['message']['message_id'],
                $hasPhoto ? 'caption' : 'text' => $cmPickMsg, 'reply_markup' => $cmPickKb, 'parse_mode' => 'HTML',
            ]);
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'cache_time' => 0]);
            break;
        case 3:
            $cmOrderId = (string) $cmAuto[1];
            $review = self::readReview($pdo, (string) $from_id, $update, 'approve', $cmOrderId);
            if ($review === null) {
                self::unavailable($callback_query_id);
                return;
            }
            $approved = ManualCrypto::cm_apply_payment($cmOrderId, $review['price'], $from_id, $username, $setting,
                $paymentreports, $message_id, $callback_query_id, $text_inline ?? '', $review);
            if ($approved) {
                self::finishReview($pdo, (string) $from_id, $review);
            }
            break;
        case 4:
            $cmOrderId = (string) $cmMan[1];
            $review = self::readReview($pdo, (string) $from_id, $update, 'approve', $cmOrderId);
            $cmPayment = $review === null ? null : self::findReviewable($pdo, $cmOrderId);
            if ($cmPayment === null || !hash_equals($review['version'], ManualCrypto::receiptVersion($cmPayment))
                || !self::saveReview($pdo, (string) $from_id, $review, 'cm_manual_irr_input', $review['draft'])) {
                self::unavailable($callback_query_id);
                return;
            }
            $cmCoinAmt = (string) ($cmPayment['crypto_amount'] ?? '');
            $cmCoinAmt = rtrim(rtrim(number_format((float) $cmCoinAmt, 9, '.', ''), '0'), '.');
            $cmAutoIrrShow = (int) ($cmPayment['price'] ?? 0);
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply(
                $from_id,
                "✏️ <b>وارد کردن مبلغ تومانی دستی</b>\n\n"
                . "🛒 کد پیگیری: <code>{$cmOrderId}</code>\n"
                . "💎 ارز: " . htmlspecialchars((string) $cmPayment['crypto_currency']) . "\n"
                . "🪙 مقدار: <code>{$cmCoinAmt}</code>\n"
                . "💵 مبلغ خودکار: <b>" . number_format($cmAutoIrrShow) . " تومان</b>\n\n"
                . "💰 مبلغ تومانی نهایی را وارد کنید (فقط عدد):",
                $backadmin,
                'HTML'
            );
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'cache_time' => 1]);
            break;
        case 5:
            $review = self::readReview($pdo, (string) $from_id, $update, 'approve', step: 'cm_manual_irr_input');
            if ($review === null) {
                self::unavailable(null, $from_id, $keyboardadmin);
                return;
            }
            $amount = ltrim(trim(str_replace([',', '،'], ['', ''], (string) $text)), '0');
            if (!ctype_digit($amount) || (string) (int) $amount !== $amount || (int) $amount <= 0) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, '❌ مبلغ باید عدد صحیح مثبت باشد. مثال: 50000', null, 'HTML');
                return;
            }
            $cmFinalIrr = (int) $amount;
            $approved = ManualCrypto::cm_apply_payment($review['order'], $cmFinalIrr, $from_id, $username, $setting,
                $paymentreports, $review['message'], null, '', $review);
            self::finishReview($pdo, (string) $from_id, $review);
            $message = $approved ? '✅ تایید شد با مبلغ ' . number_format($cmFinalIrr) . ' تومان.'
                : 'تأیید انجام نشد. وضعیت همین فاکتور را بررسی کنید.';
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, $message, $keyboardadmin, 'HTML');
            break;
        case 6:
            $cmOrderId = (string) $cmBack[1];
            $review = self::readReview($pdo, (string) $from_id, $update, 'approve', $cmOrderId);
            if ($review === null) {
                self::unavailable($callback_query_id);
                return;
            }
            self::finishReview($pdo, (string) $from_id, $review);
            $cmKb = json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => '✅ تایید و شارژ', 'callback_data' => 'confirmcryptomanual_' . $cmOrderId],
                        ['text' => '❌ رد درخواست',           'callback_data' => 'rejectcryptomanual_' . $cmOrderId],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE);
            if (!empty($message_id)) {
                telegram('editMessageReplyMarkup', [
                    'chat_id'      => $from_id,
                    'message_id'   => $message_id,
                    'reply_markup' => $cmKb,
                ]);
            }
            telegram('answerCallbackQuery', ['callback_query_id' => $callback_query_id, 'cache_time' => 0]);
            break;
        case 7:
            $cmOrderId = (string) $cmRej[1];
            if (self::openReview($pdo, $cmOrderId, (string) $from_id, $update, 'reject', 'reject_crypto_manual_reason') === null) {
                self::unavailable($callback_query_id);
                return;
            }
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, '✍️ دلیل رد کردن این درخواست را وارد کنید:', $backadmin, 'HTML');
            break;
        case 8:
            $review = self::readReview($pdo, (string) $from_id, $update, 'reject', step: 'reject_crypto_manual_reason');
            if ($review === null) {
                self::unavailable(null, $from_id, $keyboardadmin);
                return;
            }
            $cmOrderId = $review['order'];
            $cmReason = trim((string) $text);
            if ($cmReason === '' || mb_strlen($cmReason) > 500) {
                \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "❌ دلیل معتبر نیست. حداکثر ۵۰۰ کاراکتر.", null, 'HTML');
                return;
            }
            $payment = ManualCrypto::rejectReceipt($pdo, $cmOrderId, (string) $from_id, $cmReason, $review);
            self::finishReview($pdo, (string) $from_id, $review);
            if ($payment === null) {
                self::unavailable(null, $from_id, $keyboardadmin);
                return;
            }
            $cmUserId = $payment['id_user'];

            sendmessage(
                $cmUserId,
                "❌ <b>درخواست بررسی دستی پرداخت کریپتوی شما رد شد.</b>\n\n"
                . "🛒 کد پیگیری: <code>{$cmOrderId}</code>\n"
                . "📝 دلیل: " . htmlspecialchars($cmReason) . "\n\n"
                . "در صورت اعتراض با پشتیبانی در ارتباط باشید.",
                null,
                'HTML'
            );
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($from_id, "✅ درخواست با موفقیت رد شد.", $keyboardadmin, 'HTML');
            if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $paymentreports,
                    'text' => "❌ بررسی دستی پرداخت کریپتو رد شد\n\n"
                        . "🛒 کد پیگیری: <code>{$cmOrderId}</code>\n"
                        . "👤 کاربر: <code>{$cmUserId}</code>\n"
                        . "📝 دلیل: " . htmlspecialchars($cmReason) . "\n"
                        . "👨‍💼 ادمین: <code>{$from_id}</code> (@{$username})",
                    'parse_mode' => 'HTML',
                ]);
            }
            break;
        }

        return true;
    }

    private static function findReviewable(PDO $pdo, string $order, bool $reject = false): ?array
    {
        $rows = (new PdoQueries($pdo))->fetchAll('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 2', [$order]);
        return count($rows) === 1 && (string) $rows[0]['id_order'] === $order && ManualCrypto::canReviewReceipt($rows[0], $reject)
            ? $rows[0] : null;
    }

    private static function openReview(PDO $pdo, string $order, string $actor, array $update, string $action, ?string $step = null): ?array
    {
        $payment = self::findReviewable($pdo, $order, $action === 'reject');
        $callback = $update['callback_query'] ?? [];
        $message = $callback['message'] ?? [];
        if ($payment === null || (string) ($callback['from']['id'] ?? '') !== $actor
            || (string) ($message['chat']['id'] ?? '') !== $actor || (int) ($message['message_id'] ?? 0) <= 0) {
            return null;
        }
        // A callback identifies the order, while the originating private message identifies the displayed proof.
        $photo = (string) ($payment['card_photo_file_id'] ?? '');
        $legacyRecheck = $payment['Payment_Method'] === 'manual crypto recheck';
        if ($legacyRecheck && !empty($message['photo'])) {
            $photo = (string) ($payment['dec_not_confirmed'] ?? '');
        }
        $visibleText = (string) ($message['caption'] ?? $message['text'] ?? '');
        if ($photo !== '') {
            if (!in_array($photo, array_column((array) ($message['photo'] ?? []), 'file_id'), true)) {
                return null;
            }
        } elseif (!preg_match('/(?<![a-zA-Z0-9_])' . preg_quote($order, '/') . '(?![a-zA-Z0-9_])/', $visibleText)
            || !str_contains($visibleText, (string) $payment['crypto_tx_hash'])) {
            return null;
        }
        $review = ['kind' => 'offline-crypto-review', 'action' => $action, 'order' => $order,
            'chat' => $actor, 'message' => (int) $message['message_id'], 'price' => (int) $payment['price'],
            'version' => ManualCrypto::receiptVersion($payment)];
        return self::saveReview($pdo, $actor, $review, $step) ? $payment : null;
    }

    private static function readReview(PDO $pdo, string $actor, array $update, string $action, ?string $order = null, ?string $step = null): ?array
    {
        $row = (new PdoQueries($pdo))->fetchOne('SELECT step, Processing_value_four FROM user WHERE id = ?', [$actor]);
        $raw = (string) ($row['Processing_value_four'] ?? '');
        $draft = json_decode($raw, true);
        if (!is_array($draft) || ($draft['kind'] ?? '') !== 'offline-crypto-review' || ($draft['action'] ?? '') !== $action
            || ($draft['chat'] ?? '') !== $actor || !is_string($draft['order'] ?? null) || !is_int($draft['message'] ?? null)
            || !is_int($draft['price'] ?? null) || !is_string($draft['version'] ?? null)) {
            return null;
        }
        if ($step !== null) {
            if (($row['step'] ?? '') !== $step || (string) ($update['message']['chat']['id'] ?? '') !== $actor
                || (string) ($update['message']['from']['id'] ?? '') !== $actor
                || (int) ($update['message']['message_id'] ?? 0) <= $draft['message']) {
                return null;
            }
        } else {
            $callback = $update['callback_query'] ?? [];
            if ($draft['order'] !== $order || (string) ($callback['from']['id'] ?? '') !== $actor
                || (string) ($callback['message']['chat']['id'] ?? '') !== $actor
                || (int) ($callback['message']['message_id'] ?? 0) !== $draft['message']) {
                return null;
            }
        }
        return array_merge($draft, ['draft' => $raw, 'step' => $step]);
    }

    private static function saveReview(PDO $pdo, string $actor, array $review, ?string $step, ?string $expected = null): bool
    {
        unset($review['draft'], $review['step']);
        $encoded = json_encode($review, JSON_THROW_ON_ERROR);
        $params = [$encoded, $step, $actor];
        $sql = 'UPDATE user SET Processing_value_four=?, step=COALESCE(?, step) WHERE id=?';
        if ($expected !== null) {
            $sql .= ' AND BINARY Processing_value_four=?';
            $params[] = $expected;
        }
        $changed = (new PdoQueries($pdo))->execute($sql, $params);
        self::clearReviewCache($actor);
        if ($changed === 1) {
            return true;
        }
        if ($expected !== null) {
            return false;
        }
        $current = (new PdoQueries($pdo))->fetchOne('SELECT step, Processing_value_four FROM user WHERE id = ?', [$actor]);
        return ($current['Processing_value_four'] ?? null) === $encoded && ($step === null || $current['step'] === $step);
    }

    private static function finishReview(PDO $pdo, string $actor, array $review): void
    {
        (new PdoQueries($pdo))->execute("UPDATE user SET Processing_value_four='', step='home' WHERE id=? AND BINARY Processing_value_four=?",
            [$actor, $review['draft']]);
        self::clearReviewCache($actor);
    }

    private static function clearReviewCache(string $actor): void
    {
        Store::clearCache(['user']);
        \Faoxima\Core\Cache\RedisCache::rx_redis_del('faoxima:step:' . $actor);
    }

    private static function unavailable($callback, $actor = null, $keyboard = null): void
    {
        $text = 'این درخواست دیگر قابل بررسی نیست. وضعیت فاکتور و پیام رسید را دوباره بررسی کنید.';
        if ($callback) {
            telegram('answerCallbackQuery', ['callback_query_id' => $callback, 'text' => $text, 'show_alert' => true]);
        } elseif ($actor !== null) {
            \Faoxima\Telegram\Support\Replies::nm_adminInstantReply($actor, $text, $keyboard, 'HTML');
        }
    }

}
