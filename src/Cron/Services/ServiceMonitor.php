<?php

namespace Faoxima\Cron\Services;

use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionCleanup;
use Faoxima\Services\Subscriptions\SubscriptionStatus;
use Faoxima\Services\Subscriptions\ServiceSearch;
use ManagePanel;
use PDO;
use Throwable;
use stdClass;

final class ServiceMonitor
{
    private $Panel;
    private $pdo;
    private $setting;
    private $reportCron;
    private $text_Purchased_services;
    private $status_cron;
    const SECONDS_PER_DAY = 86400;
    const DELETE_BUDGET = 5;
    const FAILED_CHECK_DELAY = 300;
    private $deletionAttempts = 0;
    private $textBotLang;

    public function __construct()
    {
        global $pdo;
        $this->pdo = $pdo;
        $this->Panel = new ManagePanel();
        $this->reportCron = \Faoxima\Core\Database\Db::select("topicid", "idreport", "report", "reportcron", "select")['idreport'];
        $this->setting = \Faoxima\Core\Database\Db::select("setting", "*");
        $this->status_cron = \Faoxima\Core\Cron\Crontab::normalizeCronStatus($this->setting['cron_status'] ?? null);
        $this->text_Purchased_services = \Faoxima\Core\Database\Db::select("textbot", "text", "id_text", "text_Purchased_services", "select")['text'];
        $this->textBotLang = \Faoxima\Telegram\Conversation\ConversationData::languagechange('../text.json');
    }

    public function RunNotifactions()
    {
        [$worker] = \Faoxima\Cron\Runtime\CronRuntime::rx_cron_shard();
        if ($worker === 0 && !\Faoxima\Cron\Runtime\CronRuntime::rx_cron_budget_exhausted()) {
            try {
                \Faoxima\Services\Subscriptions\SubscriptionRelocation::recheckNext($this->pdo, $this->Panel, time());
            } catch (Throwable $error) {
                error_log('[cron:notifications] relocation recovery check failed: ' . $error::class);
            }
        }
        $invoices = $this->getActiveInvoices();
        if ($invoices == false) return;
        $this->deletionAttempts = 0;
        foreach ($invoices as $invoice) {
            if (\Faoxima\Cron\Runtime\CronRuntime::rx_cron_budget_exhausted()) {
                break;
            }
            if ($invoice['time_cron'] != null) {
                $time_cron = time() - $invoice['time_cron'];
                if ($time_cron < 1600) continue;
            }
            if ($this->deletionAttempts >= self::DELETE_BUDGET) break;
            try {
                $this->runInvoiceCheck($invoice);
            } catch (Throwable $e) {
                $this->rescheduleInvoiceCheck($invoice['id_invoice'], self::FAILED_CHECK_DELAY);
                error_log('[cron:notifications] invoice ' . $invoice['id_invoice'] . ': ' . $e->getMessage());
            }
        }
    }

    private function runInvoiceCheck(array $invoice): void
    {
        $data = $this->processInvoice($invoice);
        if (!is_array($data)) {
            $delay = ($data === false) ? 3600 : self::FAILED_CHECK_DELAY;
            $this->rescheduleInvoiceCheck($invoice['id_invoice'], $delay);
            return;
        }
        if (in_array($data['userData']['status'] ?? '', ['Unsuccessful', 'deleted'], true)) {
            \Faoxima\Core\Database\Db::update("invoice", "time_cron", time(), "id_invoice", $invoice['id_invoice']);
            $this->applyCleanup($data, $invoice);
            return;
        }

        $initialState = json_decode((string) ($invoice['notifctions'] ?? ''), true);
        if (!is_array($initialState)) {
            $initialState = [];
        }
        $volumeCycle = (int) ($initialState['volume_cycle'] ?? 0);
        $timeCycle = (int) ($initialState['time_cycle'] ?? 0);
        \Faoxima\Core\Database\Db::update("invoice", "time_cron", time(), "id_invoice", $invoice['id_invoice']);
        $data = $this->persistProviderState($data, $invoice);
        $freshInvoice = SubscriptionInvoice::find($this->pdo, (string) $invoice['id_user'], $invoice['username'], (string) $invoice['id_invoice']);
        if ($freshInvoice === null || $freshInvoice['Service_location'] !== $invoice['Service_location']) {
            return;
        }
        $invoice = $freshInvoice;
        $check_send = json_decode((string) ($invoice['notifctions'] ?? ''), true);
        if (!is_array($check_send)) {
            $check_send = [];
        }
        $data['invoice'] = $invoice;
        $this->applyMaintenancePolicy($data, $invoice, $check_send, $volumeCycle, $timeCycle);
    }

    private function persistProviderState(array $data, array $invoice): array
    {
        if (isset($data['claim'])) {
            return $data['claim']->withInvoiceWriter($invoice, function (array $current) use ($data): array {
                $live = $data['claim']->invoiceUser($current);
                $data['userData'] = $this->stagedMonitorData($live);
                $data['userData']['status'] = SubscriptionStatus::providerState($data['userData'], time());
                SubscriptionInvoice::savePanelSnapshot($this->pdo, $current, $data['userData']);
                return $data;
            });
        }
        $data['userData']['status'] = SubscriptionStatus::providerState($data['userData'], time());
        $data['userData'] = ServiceSearch::preservePanelUserId($invoice, $data['userData']);
        try {
            SubscriptionInvoice::savePanelSnapshot($this->pdo, $invoice, $data['userData']);
        } catch (Throwable $e) {
            error_log('[cron:notifications] provider snapshot persistence failed for invoice ' . $invoice['id_invoice'] . ': ' . get_class($e));
        }
        return $data;
    }

    private function applyMaintenancePolicy(array $data, array $invoice, array $check_send, $volumeCycle = 0, $timeCycle = 0): void
    {
        $volumeUserDone = !empty($check_send['volume']);
        $volumeReportDone = !empty($check_send['volume_report']);
        $volumeCycleStable = $volumeCycle === (int) ($check_send['volume_cycle'] ?? 0);
        if ($volumeCycleStable && (!$volumeUserDone || !$volumeReportDone) && $this->status_cron['volume']) {
            $this->checkVolumeThreshold($data['invoice'], $data['user'], $data['userData'], $invoice['username'], $volumeUserDone, $volumeReportDone, $volumeCycle);
        }
        $timeUserDone = !empty($check_send['time']);
        $timeReportDone = !empty($check_send['time_report']);
        $timeCycleStable = $timeCycle === (int) ($check_send['time_cycle'] ?? 0);
        if ($timeCycleStable && (!$timeUserDone || !$timeReportDone) && $this->status_cron['day']) {
            $this->checkTimeExpiration($data['invoice'], $data['user'], $data['userData'], $invoice['username'], $timeUserDone, $timeReportDone, $timeCycle);
        }
        if (!$this->applyCleanup($data, $invoice) && !\Faoxima\Cron\Runtime\CronRuntime::rx_cron_time_up()
            && $data['panel']['inboundstatus'] === 'oninbounddisable' && $data['panel']['type'] === 'marzban') {
            $this->active_inbound_expire($data['invoice'], $data['userData'], $data['panel']);
        }
    }

    private function rescheduleInvoiceCheck($invoiceId, int $delay): void
    {
        \Faoxima\Core\Database\Db::update("invoice", "time_cron", time() - 3600 + $delay, "id_invoice", $invoiceId);
    }


    private function getActiveInvoices()
    {
        $time_hours = time() - 3600;
        list($w, $n) = method_exists(\Faoxima\Cron\Runtime\CronRuntime::class, 'rx_cron_shard') ? \Faoxima\Cron\Runtime\CronRuntime::rx_cron_shard() : [0, 1];
        $shard = ($n > 1) ? " AND MOD(CRC32(id_invoice), $n) = $w " : "";
        $limit = method_exists(\Faoxima\Cron\Runtime\CronBatches::class, 'rx_cron_batch_size') ? \Faoxima\Cron\Runtime\CronBatches::rx_cron_batch_size(50) : 30;
        $statuses = "'" . implode("','", SubscriptionCleanup::CANDIDATES) . "'";
        $QUERY = "SELECT * FROM invoice WHERE Status IN ($statuses) AND name_product != 'سرویس تست' AND (time_cron <= '$time_hours' OR time_cron IS NULL)$shard ORDER BY time_cron LIMIT " . (int) $limit;
        $stmt = $this->pdo->prepare($QUERY);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function processInvoice($invoice)
    {
        $username = $invoice['username'];


        $panelInfo = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
        if (!$panelInfo) return false;


        $user = \Faoxima\Core\Database\Db::select("user", "id,status_cron", "id", $invoice['id_user'], "select");
        if ($user == false) return false;


        try {
            $claim = \Faoxima\Services\Subscriptions\RebeccaAccountClaims::forInvoice($this->pdo, $invoice);
            if ($claim === null) {
                $userData = $this->Panel->DataUser($invoice['Service_location'], $username, 'links', (string) $invoice['id_invoice']);
            } else {
                $userData = $claim->withInvoiceWriter($invoice,
                    static fn (array $current): array => $claim->invoiceUser($current, SubscriptionCleanup::pendingAttempt($current) !== null));
                if (($userData['http_code'] ?? null) !== 404) {
                    $userData = $this->stagedMonitorData($userData);
                }
            }
        } catch (\Throwable) {
            return false;
        }
        if (($userData['paused_by'] ?? '') === 'credit') return false;
        if (!is_array($userData) || ($userData['username'] ?? $username) !== $username) return;
        if (in_array($userData['status'] ?? '', ['Unsuccessful', 'deleted'], true) && SubscriptionCleanup::pendingAttempt($invoice) === null) return;
        if ($panelInfo['type'] === 'rebecca') {
            $knownId = ServiceSearch::cachedPanelUserId($invoice);
            $liveId = ServiceSearch::numericId($userData['panel_user_id'] ?? null);
            if ($knownId !== null && $liveId !== null && $knownId !== $liveId) return false;
        }
        return [
            'invoice' => $invoice,
            'panel' => $panelInfo,
            'user' => $user,
            'userData' => $userData,
            'claim' => $claim,
        ];
    }

    private function stagedMonitorData(array $live): array
    {
        $live['expire'] ??= 0;
        $live['data_limit'] ??= 0;
        $live['data_limit_reset'] = $live['data_limit_reset_strategy'] ?? null;
        return $live;
    }

    private function getServiceLabel($invoice, $username)
    {
        $label = trim((string) ($invoice['name_product'] ?? ''));
        if ($label === '') {
            $label = (string) $username;
        }
        return htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function checkVolumeThreshold($invoice, $user, $userData, $username, $userDone = false, $reportDone = false, $cycle = 0)
    {
        $remainingVolume = $userData['data_limit'] - $userData['used_traffic'];
        $volumeWarningThreshold = (int) $this->setting['volumewarn'] * 1024 ** 3;
        $isVolumeWarning = $remainingVolume <= $volumeWarningThreshold && $remainingVolume > 0 && in_array($userData['status'], ['active', 'Unknown']);

        if ($isVolumeWarning) {
            $formattedVolume = \Faoxima\Core\Support\Formatting::formatBytes($remainingVolume);
            $message = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cron_volume_warning_tpl', "با سلام خدمت شما کاربر گرامی 👋\n🚨 از حجم اشتراک «{plan}» شما تنها {volume} باقی مانده است (شناسه سرویس: {username}). لطفاً در صورت تمایل برای خرید حجم اضافه و یا تمدید اشتراکتون از طریق بخش «{purchased_services}» اقدام بفرمایین"), [
                'username' => $username,
                'plan' => $this->getServiceLabel($invoice, $username),
                'volume' => $formattedVolume,
                'purchased_services' => $this->text_Purchased_services,
            ]);
            $reportMessage = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cron_volume_warning_report_tpl', "📌 اطلاعیه کرون حجم\n\n<blockquote>نام اشتراک :‌ <code>{username}</code></blockquote>\n<blockquote>وضعیت اشتراک : {status}</blockquote>\n<blockquote>حجم باقی مانده : {volume}</blockquote>"), [
                'username' => $username,
                'status' => $userData['status'],
                'volume' => $formattedVolume,
            ]);
            $shouldNotify = !empty($user['status_cron'] ?? null);
            if (!$userDone) {
                $sent = $this->send_notifactions($invoice, $shouldNotify, $message, true, $invoice['bottype']);
                if ($sent === 'confirmed') {
                    \Faoxima\Services\Fulfillment\DeliveryState::notificationDelivered($invoice['id_invoice'], 'volume', 'volume_cycle', $cycle);
                }
            }
            if (!$reportDone) {
                $reportSent = $this->sendReportNotification($reportMessage);
                if ($reportSent === 'confirmed') {
                    \Faoxima\Services\Fulfillment\DeliveryState::notificationDelivered($invoice['id_invoice'], 'volume_report', 'volume_cycle', $cycle);
                }
            }
            return true;
        }
    }
    private function applyCleanup(array $data, array $invoice): bool
    {
        $panelType = (string) $data['panel']['type'];
        if (SubscriptionCleanup::pendingAttempt($invoice) === null
            && SubscriptionCleanup::due($invoice, $data['userData'], $panelType, $this->status_cron, $this->setting, time()) === null) {
            return false;
        }
        if (\Faoxima\Cron\Runtime\CronRuntime::rx_cron_time_up()) {
            return true;
        }

        $this->deletionAttempts++;
        $result = SubscriptionCleanup::process($this->pdo, $this->Panel, $invoice, $panelType, $this->status_cron, $this->setting);
        if ($result === 'retry' || $result === 'remove_failed') {
            $this->rescheduleInvoiceCheck($invoice['id_invoice'], self::FAILED_CHECK_DELAY);
            if ($result === 'remove_failed') {
                $name = htmlspecialchars($invoice['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $this->sendReportNotification("⚠️ حذف خودکار اشتراک <code>{$name}</code> در پنل تأیید نشد. بررسی دوباره زمان‌بندی شد.");
            }
            return true;
        }
        if ($result !== 'removeTime' && $result !== 'removevolume') {
            return false;
        }
        $this->notifyCleanup($invoice, $data['user'], $data['userData'], $result === 'removevolume');
        return true;
    }

    private function notifyCleanup(array $invoice, array $user, array $live, bool $volume): void
    {
        $noticeKey = $volume ? 'dyn_cron_removal_volume_notice_tpl' : 'dyn_cron_removal_notice_tpl';
        $reportKey = $volume ? 'dyn_cron_removal_volume_report_tpl' : 'dyn_cron_removal_report_tpl';
        $defaultNotice = "📌 کاربر گرامی بدلیل عدم تمدید، سرویس {username} از لیست سرویس های شما حذف گردید\n\n🌟 جهت تهیه سرویس جدید از بخش خرید اشتراک اقدام فرمایید";
        $defaultReport = "📌 اطلاعیه کرون حذف\n\n<blockquote>نام اشتراک : <code>{username}</code></blockquote>\n<blockquote>وضعیت اشتراک : {status}</blockquote>\n<blockquote>تعداد روز باقی مانده : {days}</blockquote>\n<blockquote>حجم باقی مانده : {volume}</blockquote>";
        if ($volume) {
            $defaultReport .= "\n<blockquote>آخرین اتصال کاربر : {last_online}</blockquote>";
        }
        $status = $volume ? 'limited' : 'expired';
        $observed = json_decode((string) ($invoice['user_info'] ?? ''), true);
        $live += is_array($observed) ? $observed : [];
        $expire = (int) ($live['expire'] ?? 0);
        $variables = [
            'username' => $invoice['username'],
            'status' => $this->textBotLang['users']['stateus'][$status] ?? $status,
            'days' => $expire > 0 ? (int) (($expire - time()) / self::SECONDS_PER_DAY) : '—',
            'volume' => \Faoxima\Core\Support\Formatting::formatBytes(max(0, (int) ($live['data_limit'] ?? 0) - (int) ($live['used_traffic'] ?? 0))),
            'last_online' => $live['online_at'] ?? '—',
        ];
        $message = \Faoxima\Telegram\Support\Texts::faoxima_render_text(
            \Faoxima\Telegram\Support\Texts::faoxima_textbot_get($noticeKey, $defaultNotice), $variables
        );
        $report = \Faoxima\Telegram\Support\Texts::faoxima_render_text(
            \Faoxima\Telegram\Support\Texts::faoxima_textbot_get($reportKey, $defaultReport), $variables
        );
        $this->send_notifactions($invoice, !empty($user['status_cron']), $message, false, $invoice['bottype']);
        $this->sendReportNotification($report);
    }

    private function active_inbound_expire($invoice, $userData, $panel_info)
    {
        // A staged Rebecca account has no admitted inbound/proxy writer.
        if (\Faoxima\Services\Subscriptions\RebeccaAccountClaims::forInvoice($this->pdo, $invoice) !== null) {
            return;
        }
        if ($invoice['uuid'] != null || $userData['data_limit_reset'] != "no_reset") return;
        $inbound = explode("*", $panel_info['inbound_deactive']);
        \Faoxima\Core\Database\Db::update("invoice", "uuid", json_encode($userData['uuid']), "id_invoice", $invoice['id_invoice']);
        $proxies = [];
        $proxies[$inbound[0]] = new stdClass();;
        $inbounds[$inbound[0]][] = $inbound[1];
        $configs  = array(
            "proxies" => $proxies,
            "inbounds" => $inbounds
        );
        $this->Panel->Modifyuser($invoice['username'], $panel_info['code_panel'], $configs);
    }
    private function checkTimeExpiration($invoice, $user, $userData, $username, $userDone = false, $reportDone = false, $cycle = 0)
    {
        if (in_array($userData['status'], ['expired', 'on_hold', 'limited', 'disabled'], true)) {
            return;
        }
        $timeRemaining = $userData['expire'] - time();
        $daysRemaining = intval($timeRemaining / self::SECONDS_PER_DAY);
        $warningThreshold = (int) $this->setting['daywarn'] * self::SECONDS_PER_DAY;

        $isTimeWarning = $timeRemaining <= $warningThreshold && $timeRemaining > 0;

        if ($isTimeWarning) {
            $message = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cron_time_warning_tpl', "با سلام خدمت شما کاربر گرامی 👋\n📌 از مهلت زمانی سرویس «{plan}» شما فقط {days_display} روز باقی مانده است (شناسه سرویس: {username}). لطفاً در صورت تمایل برای تمدید این سرویس، از طریق بخش «{purchased_services}» اقدام بفرمایین. با تشکر از همراهی شما"), [
                'username' => $username,
                'plan' => $this->getServiceLabel($invoice, $username),
                'days' => $daysRemaining,
                'days_display' => $daysRemaining < 1 ? 'کمتر از ۱' : $daysRemaining,
                'purchased_services' => $this->text_Purchased_services,
            ]);
            $reportMessage = \Faoxima\Telegram\Support\Texts::faoxima_render_text(\Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cron_time_warning_report_tpl', "📌 اطلاعیه کرون زمان\n\n<blockquote>نام اشتراک :‌ <code>{username}</code></blockquote>\n<blockquote>وضعیت اشتراک : {status}</blockquote>\n<blockquote>تعداد روز باقی مانده ‌:‌{days}</blockquote>"), [
                'username' => $invoice['username'],
                'status' => $userData['status'],
                'days' => $daysRemaining,
            ]);
            $shouldNotify = !empty($user['status_cron'] ?? null);
            if (!$userDone) {
                $sent = $this->send_notifactions($invoice, $shouldNotify, $message, true, $invoice['bottype']);
                if ($sent === 'confirmed') {
                    \Faoxima\Services\Fulfillment\DeliveryState::notificationDelivered($invoice['id_invoice'], 'time', 'time_cycle', $cycle);
                }
            }
            if (!$reportDone) {
                $reportSent = $this->sendReportNotification($reportMessage);
                if ($reportSent === 'confirmed') {
                    \Faoxima\Services\Fulfillment\DeliveryState::notificationDelivered($invoice['id_invoice'], 'time_report', 'time_cycle', $cycle);
                }
            }
            return true;
        }
    }

    private function send_notifactions($invoice, bool $shouldNotify, $message, $keyboard_active, $bot_token)
    {
        if (!$shouldNotify) {
            return 'skipped';
        }
        $keyboard = $this->createExtendServiceKeyboard($invoice['id_invoice']);
        $keyboard = $keyboard_active ? $keyboard : null;
        $result = sendmessage($invoice['id_user'], $message, $keyboard, 'HTML', $bot_token);
        return \Faoxima\Services\Fulfillment\DeliveryState::deliveryResultState($result);
    }

    private function createExtendServiceKeyboard($invoiceId)
    {
        return json_encode([
            'inline_keyboard' => [
                [
                    rx_cron_btn('cron_extend', ['text' => \Faoxima\Telegram\Support\Texts::faoxima_textbot_get('dyn_cron_extend_service_btn', "💊 تمدید اشتراک"), 'callback_data' => 'extend_' . $invoiceId]),
                ],
            ]
        ]);
    }

    private function sendReportNotification($reportMessage)
    {
        if (empty($this->setting['Channel_Report'])) return 'skipped';


        $result = telegram('sendmessage', [
            'chat_id' => $this->setting['Channel_Report'],
            'message_thread_id' => $this->reportCron,
            'text' => $reportMessage,
            'parse_mode' => "HTML"
        ]);
        return \Faoxima\Services\Fulfillment\DeliveryState::deliveryResultState($result);
    }
}
