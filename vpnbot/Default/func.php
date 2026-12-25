<?php

function readJsonFileIfExists($path, $default = [])
{
    if (!is_file($path)) {
        return $default;
    }

    $content = file_get_contents($path);
    if ($content === false || $content === '') {
        return $default;
    }

    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : $default;
}

/**
 * Atomically claim a card-to-card receipt before crediting the wallet.
 * Returns the row snapshot plus the previous status so a failed credit can
 * restore the exact pre-claim state for a later retry.
 */
function faoximaDirectPaymentClaim($order_id)
{
    $pdo = \Faoxima\Core\Database\Db::getDatabaseConnection();
    if (!($pdo instanceof PDO)) {
        return ['ok' => false, 'reason' => 'db_error', 'message' => 'Database unavailable'];
    }
    $orderId = (string) $order_id;
    try {
        $select = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1');
        $select->execute([$orderId]);
        $report = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($report)) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => 'Transaction not found'];
        }
        $previous = (string) ($report['payment_Status'] ?? '');
        if (in_array($previous, ['paid', 'reject', 'approving'], true)) {
            return [
                'ok' => false,
                'reason' => $previous === 'approving' ? 'in_progress' : 'already_reviewed',
                'previous_status' => $previous,
                'report' => $report,
            ];
        }
        $claim = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'approving'
            WHERE id_order = ? AND payment_Status = ?
              AND payment_Status NOT IN ('paid', 'reject', 'approving')");
        $claim->execute([$orderId, $previous]);
        if ($claim->rowCount() !== 1) {
            $fresh = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1');
            $fresh->execute([$orderId]);
            $freshReport = $fresh->fetch(PDO::FETCH_ASSOC);
            $state = is_array($freshReport) ? (string) ($freshReport['payment_Status'] ?? '') : '';
            return [
                'ok' => false,
                'reason' => $state === 'approving' ? 'in_progress' : 'already_reviewed',
                'previous_status' => $state,
                'report' => is_array($freshReport) ? $freshReport : $report,
            ];
        }
        return ['ok' => true, 'reason' => 'claimed', 'previous_status' => $previous, 'report' => $report];
    } catch (\Throwable $error) {
        error_log('DirectPaymentbot claim failed for ' . $orderId . ': ' . $error->getMessage());
        return ['ok' => false, 'reason' => 'db_error', 'message' => $error->getMessage()];
    }
}

/** Restore an approving claim after a failed wallet credit. */
function faoximaDirectPaymentRestoreClaim($order_id, $previousStatus)
{
    $pdo = \Faoxima\Core\Database\Db::getDatabaseConnection();
    if (!($pdo instanceof PDO)) {
        return false;
    }
    $previous = (string) $previousStatus;
    if (in_array($previous, ['paid', 'reject', 'approving'], true)) {
        return false;
    }
    try {
        $restore = $pdo->prepare("UPDATE Payment_report SET payment_Status = ?
            WHERE id_order = ? AND payment_Status = 'approving'");
        $restore->execute([$previous, (string) $order_id]);
        return $restore->rowCount() === 1;
    } catch (\Throwable $error) {
        error_log('DirectPaymentbot claim restore failed for ' . $order_id . ': ' . $error->getMessage());
        return false;
    }
}

/** Mark an approving claim paid; never overwrites paid/reject/approving from another path. */
function faoximaDirectPaymentMarkPaid($order_id)
{
    $pdo = \Faoxima\Core\Database\Db::getDatabaseConnection();
    if (!($pdo instanceof PDO)) {
        return false;
    }
    try {
        $paid = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid'
            WHERE id_order = ? AND payment_Status = 'approving'");
        $paid->execute([(string) $order_id]);
        return $paid->rowCount() === 1;
    } catch (\Throwable $error) {
        error_log('DirectPaymentbot paid update failed for ' . $order_id . ': ' . $error->getMessage());
        return false;
    }
}

/** Atomically reject a pending card-to-card receipt; paid/approving/reject rows are untouched. */
function faoximaDirectPaymentReject($order_id)
{
    $pdo = \Faoxima\Core\Database\Db::getDatabaseConnection();
    if (!($pdo instanceof PDO)) {
        return ['ok' => false, 'reason' => 'db_error', 'message' => 'Database unavailable'];
    }
    $orderId = (string) $order_id;
    try {
        $select = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1');
        $select->execute([$orderId]);
        $report = $select->fetch(PDO::FETCH_ASSOC);
        if (!is_array($report)) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => 'Transaction not found'];
        }
        $previous = (string) ($report['payment_Status'] ?? '');
        if (in_array($previous, ['paid', 'reject', 'approving'], true)) {
            return [
                'ok' => false,
                'reason' => $previous === 'approving' ? 'in_progress' : 'already_reviewed',
                'previous_status' => $previous,
                'report' => $report,
            ];
        }
        $reject = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'reject'
            WHERE id_order = ? AND payment_Status = ?
              AND payment_Status NOT IN ('paid', 'reject', 'approving')");
        $reject->execute([$orderId, $previous]);
        if ($reject->rowCount() !== 1) {
            return [
                'ok' => false,
                'reason' => 'in_progress',
                'previous_status' => $previous,
                'report' => $report,
            ];
        }
        $report['payment_Status'] = 'reject';
        return ['ok' => true, 'reason' => 'rejected', 'previous_status' => $previous, 'report' => $report];
    } catch (\Throwable $error) {
        error_log('DirectPaymentbot reject failed for ' . $orderId . ': ' . $error->getMessage());
        return ['ok' => false, 'reason' => 'db_error', 'message' => $error->getMessage()];
    }
}

function faoximaDirectPaymentFailureReason($result)
{
    $reason = (string) ($result['reason'] ?? 'error');
    return in_array($reason, ['already_reviewed', 'in_progress'], true)
        ? 'این تراکنش قبلاً بررسی شده یا در حال بررسی است.'
        : '❌ خطا در تأیید پرداخت: ' . (string) ($result['message'] ?? $reason);
}

function faoximaAgentBotRefundOrReport($orderLabel, $pdo, $agentId, $userWalletFile, $agentCharge, $customerCharge, $fromId, $adminIds = [], $settingmain = [], $errorReport = null, $apiKey = null)
{
    try {
        $refund = \Faoxima\Wallet\Balance\AgentBotWallet::credit(
            $pdo,
            (string) $agentId,
            $userWalletFile,
            (int) $agentCharge,
            (int) $customerCharge
        );
    } catch (\Throwable $error) {
        $refund = ['ok' => false, 'reason' => 'exception', 'message' => $error->getMessage()];
    }
    if (empty($refund['ok'])) {
        $detail = (string) ($refund['message'] ?? $refund['reason'] ?? 'unknown');
        error_log('CRITICAL agent_bot_wallet_refund_failed order=' . $orderLabel
            . ' user=' . $fromId . ' agent=' . $agentId
            . ' agent_amount=' . $agentCharge . ' customer_amount=' . $customerCharge
            . ' reason=' . $detail);
        $reportText = "🚨 خطای بحرانی بازگشت وجه ربات نماینده\n"
            . "عملیات: {$orderLabel}\n"
            . "آیدی کاربر: {$fromId}\n"
            . "آیدی نماینده: {$agentId}\n"
            . "مبلغ نماینده: {$agentCharge}\n"
            . "مبلغ مشتری: {$customerCharge}\n"
            . "دلیل: {$detail}";
        if (is_array($adminIds)) {
            foreach ($adminIds as $admin) {
                try {
                    sendmessage($admin, $reportText, null, 'HTML');
                } catch (\Throwable $notifyError) {
                    error_log('Refund failure admin notification failed: ' . $notifyError->getMessage());
                }
            }
        }
        if (is_array($settingmain) && strlen((string) ($settingmain['Channel_Report'] ?? '')) > 0) {
            try {
                telegram('sendmessage', [
                    'chat_id' => $settingmain['Channel_Report'],
                    'message_thread_id' => $errorReport,
                    'text' => $reportText,
                    'parse_mode' => 'HTML',
                ], $apiKey);
            } catch (\Throwable $notifyError) {
                error_log('Refund failure channel notification failed: ' . $notifyError->getMessage());
            }
        }
    }
    return $refund;
}

function DirectPaymentbot($order_id,$image = 'images.jpg'){
    global $pdo,$ManagePanel,$textbotlang,$keyboardextendfnished,$keyboard,$Confirm_pay,$from_id,$message_id,$datatextbot;
    $orderId = (string) $order_id;
    $claim = faoximaDirectPaymentClaim($orderId);
    if (empty($claim['ok'])) {
        if (!in_array((string) ($claim['reason'] ?? ''), ['already_reviewed', 'in_progress'], true)) {
            error_log('DirectPaymentbot claim rejected for ' . $orderId . ': ' . (string) ($claim['reason'] ?? 'unknown'));
        }
        return $claim;
    }
    $previousStatus = (string) $claim['previous_status'];
    $Payment_report = $claim['report'];
    $setting = \Faoxima\Core\Database\Db::select("setting", "*");
    $paymentNote = method_exists(\Faoxima\Payments\Settlement\PendingInvoices::class, 'formatPaymentReportNote')
        ? \Faoxima\Payments\Settlement\PendingInvoices::formatPaymentReportNote($Payment_report['dec_not_confirmed'] ?? null)
        : ($Payment_report['dec_not_confirmed'] ?? '');
    $format_price_cart = number_format($Payment_report['price']);
    $Balance_id = \Faoxima\Core\Database\Db::select("user", "*", "id", $Payment_report['id_user'],"select");
    if (!is_array($Balance_id)) {
        $restored = faoximaDirectPaymentRestoreClaim($orderId, $previousStatus);
        error_log('CRITICAL DirectPaymentbot user missing for order ' . $orderId
            . '; claim_restore=' . ($restored ? 'ok' : 'failed'));
        return ['ok' => false, 'reason' => 'user_missing', 'message' => 'User not found', 'claim_restored' => $restored];
    }
    $walletFile = "data/{$Payment_report['id_user']}/{$Payment_report['id_user']}.json";
    $creditApplied = false;
    $Balance_confrim = null;
    try {
        $credited = \Faoxima\Wallet\Balance\AgentBotWallet::creditUserFile(
            $walletFile,
            (int) $Payment_report['price']
        );
        if (empty($credited['ok'])) {
            throw new \RuntimeException((string) ($credited['reason'] ?? 'credit_failed'));
        }
        $Balance_confrim = (int) $credited['balance'];
        $creditApplied = true;
    } catch (\Throwable $creditError) {
        $restored = faoximaDirectPaymentRestoreClaim($orderId, $previousStatus);
        $detail = $creditError->getMessage();
        error_log('DirectPaymentbot wallet credit failed for ' . $Payment_report['id_user']
            . ' order=' . $orderId . ': ' . $detail . '; claim_restore=' . ($restored ? 'ok' : 'failed'));
        if (!$restored) {
            error_log('CRITICAL DirectPaymentbot could not restore claim for order ' . $orderId);
        }
        return [
            'ok' => false,
            'reason' => $restored ? 'credit_failed' : 'credit_and_restore_failed',
            'message' => $detail,
            'previous_status' => $previousStatus,
            'claim_restored' => $restored,
        ];
    }
    if ($creditApplied && !faoximaDirectPaymentMarkPaid($orderId)) {
        error_log('CRITICAL DirectPaymentbot credited wallet but could not mark payment paid for order ' . $orderId
            . ' user=' . $Payment_report['id_user']);
        return [
            'ok' => false,
            'reason' => 'paid_update_failed',
            'message' => 'Wallet was credited but payment status could not be marked paid; reconcile order ' . $orderId,
            'balance' => $Balance_confrim,
            'claim_restored' => false,
        ];
    }
    try {
        \Faoxima\Core\Database\Db::update("user","Processing_value","0", "id",$Balance_id['id']);
        \Faoxima\Core\Database\Db::update("user","Processing_value_one","0", "id",$Balance_id['id']);
        \Faoxima\Core\Database\Db::update("user","Processing_value_tow","0", "id",$Balance_id['id']);
        \Faoxima\Core\Database\Db::update("user","Processing_value_four","0", "id",$Balance_id['id']);
    } catch (\Throwable $clearError) {
        error_log('DirectPaymentbot processing clear failed after paid for order ' . $orderId . ': ' . $clearError->getMessage());
    }
    try {
        $Payment_report['price'] = number_format($Payment_report['price'], 0);
        $format_price_cart = $Payment_report['price'];
        if($Payment_report['Payment_Method'] == "cart to cart" or   $Payment_report['Payment_Method'] == "arze digital offline"){
            $textconfrom = "⭕️ یک پرداخت جدید انجام شده است
افزایش موجودی.
👤 شناسه کاربر: <code>{$Balance_id['id']}</code>
🛒 کد پیگیری پرداخت: {$Payment_report['id_order']}
⚜️ نام کاربری: @{$Balance_id['username']}
💸 مبلغ پرداختی: $format_price_cart تومان
✍️ توضیحات : {$paymentNote}";
            if (!empty($from_id) && !empty($message_id)) {
                Editmessagetext($from_id, $message_id, $textconfrom, $Confirm_pay);
            }
        }
        sendmessage($Payment_report['id_user'], "💎 کاربر گرامی مبلغ {$Payment_report['price']} تومان به کیف پول شما واریز گردید با تشکراز پرداخت شما.

🛒 کد پیگیری شما: {$Payment_report['id_order']}", null, 'HTML');
    } catch (\Throwable $notifyError) {
        error_log('DirectPaymentbot notification failed after paid for order ' . $orderId . ': ' . $notifyError->getMessage());
    }
    return ['ok' => true, 'reason' => 'paid', 'balance' => $Balance_confrim, 'previous_status' => $previousStatus];
}
function channel_check($id_channel){
    global $from_id;
        $channel_link = array();
         $response = telegram('getChatMember',[
                'chat_id' => $id_channel,
                'user_id' => $from_id
                ]);
            if($response['ok']){
        if(!in_array($response['result']['status'], ['member', 'creator', 'administrator'])){
                $channel_link[] = $id_channel;
            }
        }

        if(count($channel_link) == 0){
            return [];
        }else{
            return $channel_link;
        }
}

