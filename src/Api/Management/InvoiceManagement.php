<?php

namespace Faoxima\Api\Management;

use Exception;
use Faoxima\Api\Runtime\EndpointSupport;
use ManagePanel;
use PDO;
use Throwable;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionStatus;

final class InvoiceManagement
{
    public static function dispatch(PDO $pdo, string $method, array $data, ManagePanel $ManagePanel, mixed $setting, mixed $errorreport): void
    {
        $action = $data['actions'] ?? null;
        switch ($action) {
            case 'invoices':
                self::invoices($pdo, $method, $data);
                return;
            case 'services':
                self::services($pdo, $method, $data);
                return;
            case 'invoice':
                self::invoice($pdo, $method, $data, $ManagePanel);
                return;
            case 'remove_service':
                self::removeService($pdo, $method, $data, $ManagePanel);
                return;
            case 'invoice_add':
                self::invoiceAdd($pdo, $method, $data, $ManagePanel, $setting, $errorreport);
                return;
            case 'change_status_config':
                self::changeStatusConfig($pdo, $method, $data, $ManagePanel);
                return;
            case 'extend_service_admin':
                self::extendServiceAdmin($pdo, $method, $data, $ManagePanel, $setting, $errorreport);
                return;
            default:
                EndpointSupport::sendJsonResponse(false, "Action Invalid");
                return;
        }
    }

    private static function invoices(PDO $pdo, string $method, array $data): void
    {
        if ($method !== 'GET') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be GET");
        }

        $limit = 50;
        if (isset($data['limit']) && is_numeric($data['limit'])) {
            $limit = min(max((int) $data['limit'], 1), 1000);
        }


        $page = isset($data['page']) && is_numeric($data['page']) ? max((int) $data['page'], 1) : 1;
        $offset = ($page - 1) * $limit;
        $q = isset($data['q']) ? $data['q'] : '';


        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM invoice WHERE (id_user LIKE :id_user OR username LIKE :username OR note LIKE :note)");
            $search = "%$q%";
            $stmt->bindParam(':id_user', $search, PDO::PARAM_STR);
            $stmt->bindParam(':username', $search, PDO::PARAM_STR);
            $stmt->bindParam(':note', $search, PDO::PARAM_STR);

            $stmt->execute();
            $total_record = (int) $stmt->fetchColumn();
            $totalPages = ceil($total_record / $limit);
            $stmt = $pdo->prepare("SELECT id_invoice as id, id_user, username, Service_location,name_product,Status FROM invoice WHERE ( id_user  LIKE CONCAT('%', :id_user, '%') OR username  LIKE CONCAT('%', :username, '%') OR note  LIKE CONCAT('%', :note, '%')) ORDER BY time_sell DESC LIMIT :limit OFFSET :offset");
            $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
            $stmt->bindParam(':id_user', $q, type: PDO::PARAM_INT);
            $stmt->bindParam(':username', $q, type: PDO::PARAM_STR);
            $stmt->bindParam(':note', $q, type: PDO::PARAM_STR);
            $stmt->execute();
            $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

            EndpointSupport::sendJsonResponse(true, "Successful", [
                'invoices' => $invoices,
                'pagination' => [
                    'total_record' => $total_record,
                    'total_pages' => $totalPages,
                    'per_page' => $limit
                ]
            ]);
        } catch (Exception $e) {
            error_log("Database error in users: " . $e->getMessage());
            EndpointSupport::sendJsonResponse(false, "Database error occurred", [], 500);
        }
    }

    private static function services(PDO $pdo, string $method, array $data): void
    {
        if ($method !== 'GET') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be GET");
        }

        $limit = 50;
        if (isset($data['limit']) && is_numeric($data['limit'])) {
            $limit = min(max((int) $data['limit'], 1), 1000);
        }


        $page = isset($data['page']) && is_numeric($data['page']) ? max((int) $data['page'], 1) : 1;
        $offset = ($page - 1) * $limit;
        $q = isset($data['q']) ? $data['q'] : '';


        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM service_other WHERE (id_user LIKE :id_user OR username LIKE :username) AND (status = 'paid' OR status IS NULL)");
            $search = "%$q%";
            $stmt->bindParam(':id_user', $search, PDO::PARAM_STR);
            $stmt->bindParam(':username', $search, PDO::PARAM_STR);

            $stmt->execute();
            $total_record = (int) $stmt->fetchColumn();
            $totalPages = ceil($total_record / $limit);
            $stmt = $pdo->prepare("SELECT * FROM service_other WHERE ( id_user  LIKE CONCAT('%', :id_user, '%') OR username  LIKE CONCAT('%', :username, '%')) AND (status = 'paid' OR status IS NULL) ORDER BY time DESC LIMIT :limit OFFSET :offset");
            $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
            $stmt->bindParam(':id_user', $q, type: PDO::PARAM_INT);
            $stmt->bindParam(':username', $q, type: PDO::PARAM_STR);
            $stmt->execute();
            $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

            EndpointSupport::sendJsonResponse(true, "Successful", [
                'services' => $invoices,
                'pagination' => [
                    'total_record' => $total_record,
                    'total_pages' => $totalPages,
                    'per_page' => $limit
                ]
            ]);
        } catch (Exception $e) {
            error_log("Database error in users: " . $e->getMessage());
            EndpointSupport::sendJsonResponse(false, "Database error occurred", [], 500);
        }
    }

    private static function invoice(PDO $pdo, string $method, array $data, ManagePanel $ManagePanel): void
    {
        if ($method !== 'GET') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be GET");
        }
        if (!isset($data['id_invoice'])) {
            EndpointSupport::sendJsonResponse(false, "id_invoice empty", []);
        }

        $stmt = $pdo->prepare("SELECT id_invoice, id_user, username, Service_location, time_sell, name_product, price_product,Service_time,Service_time,Volume, Status, note, refral FROM invoice WHERE id_invoice = :id_invoice");
        $stmt->execute([':id_invoice' => $data['id_invoice']]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($invoice === false) {
            EndpointSupport::sendJsonResponse(false, "user not found", []);
        } else {
            $user_data = \Faoxima\Core\Database\Db::select("user", "*", "id", $invoice['id_user'], "select");
            $stmt = $pdo->prepare("SELECT SUM(price_product) as total_order,COUNT(username) as count_order FROM invoice WHERE name_product != 'سرویس تست' AND  id_user = :user_id AND Status != 'Unpaid'");
            $stmt->bindValue(':user_id', intval($invoice['id_user']), PDO::PARAM_INT);
            $stmt->execute();
            $order_fince = $stmt->fetch(PDO::FETCH_ASSOC);
            $data_user = $ManagePanel->DataUser($invoice['Service_location'], $invoice['username']);
            $invoice['number'] = $user_data['number'];
            $invoice['agent'] = $user_data['agent'];
            $invoice['count_order'] = $order_fince['count_order'];
            $invoice['total_order'] = $order_fince['total_order'];
            $invoice['user_data'] = $data_user;
            EndpointSupport::sendJsonResponse(true, "Successful", $invoice);
        }
    }

    private static function removeService(PDO $pdo, string $method, array $data, ManagePanel $ManagePanel): void
    {
        if ($method !== 'POST') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be POST");
        }
        if (!isset($data['id_invoice'])) {
            EndpointSupport::sendJsonResponse(false, "id_invoice empty", []);
        }
        $invoice = \Faoxima\Core\Database\Db::select("invoice", "*", "id_invoice", $data['id_invoice'], "select");
        if ($invoice == false) {
            EndpointSupport::sendJsonResponse(false, "Invalid ID_INVOICE", []);
        }
        if (!in_array($data['type'], ['one', 'tow', 'three'])) {
            EndpointSupport::sendJsonResponse(false, "type empty", []);
        }
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
        } catch (Throwable) {
            EndpointSupport::sendJsonResponse(false, 'Rebecca account could not be verified', [], 409);
            return;
        }
        if ($claim !== null && $data['type'] !== 'three') {
            $removed = self::removeRebeccaInvoice($pdo, $claim, $invoice, $data);
            EndpointSupport::sendJsonResponse($removed, $removed ? 'Successful' : 'Rebecca removal requires review', [], $removed ? 200 : 409);
            return;
        }
        if ($data['type'] == "one") {
            \Faoxima\Core\Database\Db::update("invoice", "Status", "removebyadmin", "id_invoice", $data["id_invoice"]);
            $ManagePanel->RemoveUser($invoice['Service_location'], $invoice['username']);
        } elseif ($data['type'] == "tow") {
            if (!isset($data['amount'])) {
                EndpointSupport::sendJsonResponse(false, "id_invoice empty", []);
            }
            if (!is_numeric($data['amount']) || (float) $data['amount'] < 0 || (float) $data['amount'] != floor((float) $data['amount'])) {
                EndpointSupport::sendJsonResponse(false, "amount invalid", []);
            }
            $rxApiRefund = \Faoxima\Payments\Settlement\SettlementRuntime::rx_refund_invoice_once(
                (string) $data['id_invoice'],
                "UPDATE invoice SET Status = 'removebyadmin' WHERE id_invoice = :inv AND Status NOT IN ('removebyadmin','removedbyadmin','removebyuser','refunded')",
                [':inv' => (string) $data['id_invoice']],
                $invoice['id_user'],
                (int) $data['amount'],
                'بازگشت وجه لغو سرویس'
            );
            if ($rxApiRefund === 'claimed') {
                EndpointSupport::sendJsonResponse(false, "service already removed", []);
            }
            if ($rxApiRefund !== 'refunded') {
                EndpointSupport::sendJsonResponse(false, "refund failed", []);
            }
            $ManagePanel->RemoveUser($invoice['Service_location'], $invoice['username']);
        } elseif ($data['type'] == "three") {
            if (\Faoxima\Services\Subscriptions\InvoiceDeletion::selected($pdo, [(string) $data['id_invoice']]) !== 1) {
                EndpointSupport::sendJsonResponse(false, \Faoxima\Services\Subscriptions\InvoiceDeletion::RESTRICTION, [], 409);
                return;
            }
        }
        EndpointSupport::sendJsonResponse(true, "Successful", $invoice);
    }

    private static function removeRebeccaInvoice(PDO $pdo, RebeccaAccountClaims $claim, array $invoice, array $data): bool
    {
        $id = (string) $invoice['id_invoice'];
        $amount = $data['type'] === 'tow'
            ? filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : 0;
        if ($id !== (string) $data['id_invoice'] || $amount === false) {
            return false;
        }
        try {
            return $claim->archiveInvoice($invoice, 'removebyadmin', $data['type'] === 'tow' ? $amount : null);
        } catch (Throwable) {
            return false;
        }
    }

    private static function invoiceAdd(PDO $pdo, string $method, array $data, ManagePanel $ManagePanel, array $setting, mixed $errorreport): void
    {
        if ($method !== 'POST') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be POST");
        }

        $required_fields = ['chat_id', 'username', 'code_product', 'location_code'];
        $missing_fields = array_diff($required_fields, array_keys($data));

        if (!empty($missing_fields)) {
            EndpointSupport::sendJsonResponse(false, "Missing required fields: " . implode(', ', $missing_fields), []);
        }
        $data['username'] = strtolower($data['username']);
        if ($data['code_product'] == "customvolume") {
            if (empty($data["time_service"]) || empty($data["volume_service"]))
                EndpointSupport::sendJsonResponse(false, "invalid value service time or volume", []);
            $product['name_product'] = "⚙️ سرویس دلخواه";
            $product['code_product'] = "customvolume";
            $product['Service_time'] = $data['time_service'];
            $product['price_product'] = 1;
            $product['Volume_constraint'] = $data['volume_service'];
        } else {
            $product = \Faoxima\Core\Database\Db::select("product", "*", "code_product", $data['code_product'], "select");
        }
        if (!$product) {
            EndpointSupport::sendJsonResponse(false, "product not found", []);
        }
        $invoiceCount = \Faoxima\Core\Database\Db::select("invoice", "*", "username", $data['username'], "count");
        if ($invoiceCount > 0) {
            EndpointSupport::sendJsonResponse(false, "User exists in the database.", []);
        }
        $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "code_panel", $data['location_code'], "select");
        if (!$panel) {
            EndpointSupport::sendJsonResponse(false, "panel code not found", []);
        }
        try {
            $claim = RebeccaAccountClaims::forPanel($pdo, $panel);
            if ($claim !== null) {
                $output = self::createRebeccaInvoice($pdo, $claim, $panel, $product, $data);
                $success = ($output['status'] ?? '') === 'successful';
                EndpointSupport::sendJsonResponse($success, $success ? 'Successful' : 'Rebecca account requires review');
                return;
            }
        } catch (Throwable) {
            EndpointSupport::sendJsonResponse(false, 'Rebecca account could not be verified', [], 409);
            return;
        }
        $DataUserOut = $ManagePanel->DataUser($panel['name_panel'], $data['username']);
        if ($DataUserOut['status'] == "Unsuccessful") {
            $datetimestep = strtotime("+" . $product['Service_time'] . "days");
            $datetimestep = $product['Service_time'] == 0 ? 0 : strtotime(date("Y-m-d H:i:s", $datetimestep));
            $datac = array(
                'expire' => $datetimestep,
                'data_limit' => $product['Volume_constraint'] * pow(1024, 3),
                'from_id' => $data['chat_id'],
                'username' => "",
                'type' => 'add order by admin'
            );
            $DataUserOut = $ManagePanel->createUser($panel['name_panel'], $product['code_product'], $data['username'], $datac);
            if ($DataUserOut['username'] == null) {
                sendmessage($data['chat_id'], "❌ خطایی در ساخت اشتراک رخ داده است برای رفع مشکل علت خطا را در گروه گزارش تان بررسی کنید", null, 'HTML');
                $DataUserOut['msg'] = \Faoxima\Services\Panels\PanelMessages::rx_panel_error_text($DataUserOut['msg'] ?? null, $DataUserOut['detail'] ?? null);
                $texterros = "
خطا در ساخت کافنیگ از پنل ادمین
<blockquote>✍️ دلیل خطا : {$DataUserOut['msg']}</blockquote>
<blockquote>آیدی ادمین : {$data['chat_id']}</blockquote>
<blockquote>نام پنل : {$panel['name_panel']}</blockquote>";
                if (strlen($setting['Channel_Report']) > 0) {
                    telegram('sendmessage', [
                        'chat_id' => $setting['Channel_Report'],
                        'message_thread_id' => $errorreport,
                        'text' => $texterros,
                        'parse_mode' => "HTML"
                    ]);
                }
                EndpointSupport::sendJsonResponse(false, "error in create Account", [], 200);

            }
        } else {
            $DataUserOut['configs'] = $DataUserOut['links'];
        }
        $notifctions = json_encode(array(
            'volume' => false,
            'time' => false,
        ));

        $stmt = $pdo->prepare("INSERT IGNORE INTO invoice (id_user, id_invoice, username, time_sell, Service_location, name_product, price_product, Volume, Service_time, Status,notifctions) VALUES (:id_user, :id_invoice, :username, :time_sell, :service_location, :name_product, :price_product, :volume, :service_time, :status, :notifctions)");


        $randomString = bin2hex(random_bytes(4));

        $stmt->execute([
            ':id_user' => $data['chat_id'],
            ':id_invoice' => $randomString,
            ':username' => $data['username'],
            ':time_sell' => time(),
            ':service_location' => $panel['name_panel'],
            ':name_product' => $product['name_product'],
            ':price_product' => $product['price_product'],
            ':volume' => $product['Volume_constraint'],
            ':service_time' => $product['Service_time'],
            ':status' => 'active',
            ':notifctions' => $notifctions
        ]);

        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    private static function createRebeccaInvoice(PDO $pdo, RebeccaAccountClaims $claim, array $panel, array $product, array $data): array
    {
        $invoiceId = bin2hex(random_bytes(4));
        $bytes = (float) $product['Volume_constraint'] * 1073741824;
        $days = filter_var($product['Service_time'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_numeric($product['Volume_constraint']) || $bytes < 0 || $bytes >= PHP_INT_MAX
            || floor($bytes) !== $bytes || $days === false || ($days > 0 && ($expire = strtotime("+$days days")) === false)) {
            return ['status' => 'Unsuccessful'];
        }
        $payload = ['expire' => $expire ?? 0, 'data_limit' => (int) $bytes, 'from_id' => $data['chat_id'],
            'username' => '', 'type' => 'add order by admin'];
        return $claim->createInvoice($invoiceId, (string) $data['chat_id'], $data['username'], $product, $payload,
            static function (string $status) use ($pdo, $invoiceId, $panel, $product, $data): void {
                $stmt = $pdo->prepare('INSERT INTO invoice (id_user,id_invoice,username,time_sell,Service_location,
                    name_product,price_product,Volume,Service_time,Status,notifctions) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
                $stmt->execute([$data['chat_id'], $invoiceId, $data['username'], time(), $panel['name_panel'],
                    $product['name_product'], $product['price_product'], $product['Volume_constraint'], $product['Service_time'],
                    $status, '{"volume":false,"time":false}']);
            });
    }

    private static function changeStatusConfig(PDO $pdo, string $method, array $data, ManagePanel $ManagePanel): void
    {
        if ($method !== 'POST') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be POST");
        }

        $required_fields = ['id_invoice'];
        $missing_fields = array_diff($required_fields, array_keys($data));

        if (!empty($missing_fields)) {
            EndpointSupport::sendJsonResponse(false, "Missing required fields: " . implode(', ', $missing_fields), []);
        }
        $invoice = \Faoxima\Core\Database\Db::select("invoice", "*", "id_invoice", $data['id_invoice'], "select");
        if (!$invoice)
            EndpointSupport::sendJsonResponse(false, "invoice  not found", [], 200);
        $desired = (string) ($data['desired_status'] ?? '');
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            $result = $claim === null
                ? SubscriptionStatus::change($pdo, $ManagePanel, $invoice, $desired, asAdmin: true)
                : self::changeRebeccaStatus($pdo, $ManagePanel, $claim, $invoice, (string) $data['id_invoice'], $desired);
        } catch (Throwable) {
            $result = ['code' => 409, 'message' => 'Rebecca account status could not be verified'];
        }
        EndpointSupport::sendJsonResponse($result['code'] === 200, $result['message'], [], $result['code']);
    }

    private static function changeRebeccaStatus(PDO $pdo, ManagePanel $provider, RebeccaAccountClaims $claim, array $invoice, string $id, string $desired): array
    {
        $failure = ['code' => 409, 'message' => 'Rebecca account status could not be verified'];
        if (!in_array($desired, ['active','disabled'], true) || $id !== (string) $invoice['id_invoice']
            || !SubscriptionInvoice::holdChange($pdo, $id)) {
            return $failure;
        }
        try {
            return $claim->withInvoiceWriter($invoice, static function (array $current, string $lease) use ($pdo, $provider, $claim, $id, $desired, $failure): array {
                if (SubscriptionInvoice::pendingMutation($pdo, $current) !== null || $claim->unresolvedRenewal($id)) {
                    return $failure;
                }
                $live = $claim->invoiceUser($current);
                if (($live['status'] ?? '') === 'on_hold'
                    || ($desired === 'disabled' && $live['status'] === 'active'
                        && !$provider->HasLiveConnectionHistory(['type' => 'rebecca'], $live))
                    || (!SubscriptionInvoice::canExtend($current) && !in_array($current['Status'], ['disabled','disablebyadmin'], true))) {
                    return $failure;
                }
                if ($live['status'] !== $desired && ($claim->updateOwner($claim->renewalOwner($current), $lease, ['status' => $desired])['state'] ?? '') !== 'confirmed') {
                    return $failure;
                }
                $statement = $pdo->prepare('UPDATE invoice SET Status=? WHERE BINARY id_invoice=? AND BINARY id_user=?
                    AND BINARY Service_location=? AND BINARY username=?');
                $statement->execute([$desired === 'disabled' ? 'disablebyadmin' : 'active',
                    $id, $current['id_user'], $current['Service_location'], $current['username']]);
                \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
                SubscriptionStatus::invalidate($current['Service_location'], $current['username'], $id);
                return ['code' => 200, 'message' => $desired === 'active' ? '✅ اشتراک فعال شد' : '✅ اشتراک غیرفعال شد'];
            });
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function extendServiceAdmin(PDO $pdo, string $method, array $data, ManagePanel $ManagePanel, array $setting, mixed $errorreport): void
    {
        if ($method !== 'POST') {
            EndpointSupport::sendJsonResponse(false, "method invalid; must be POST");
        }

        $required_fields = ['id_invoice', 'time_service', 'volume_service'];
        $missing_fields = array_diff($required_fields, array_keys($data));

        if (!empty($missing_fields)) {
            EndpointSupport::sendJsonResponse(false, "Missing required fields: " . implode(', ', $missing_fields), []);
        }
        $invoice = \Faoxima\Core\Database\Db::select("invoice", "*", "id_invoice", $data['id_invoice'], "select");
        if (!$invoice)
            EndpointSupport::sendJsonResponse(false, "invoice  not found", [], 200);
        $DataUserOut = $ManagePanel->DataUser($invoice['Service_location'], $invoice['username']);
        $panel = \Faoxima\Core\Database\Db::select("marzban_panel", "*", "name_panel", $invoice['Service_location'], "select");
        if (!$panel)
            EndpointSupport::sendJsonResponse(false, "Panel Not Found", [], 200);
        $rxApiRef = 'api:' . bin2hex(random_bytes(6));
        $extend = $ManagePanel->extend($panel['Methodextend'], $data['volume_service'], $data['time_service'], $invoice['username'], "custom_volume", $panel['code_panel'], null, [
            'source' => 'admin',
            'selected_invoice' => (string) $invoice['id_invoice'],
            'ref' => $rxApiRef,
            'id_user' => $invoice['id_user'],
            'price' => 0,
            'reservation' => is_array($data['reservation'] ?? null) ? array_merge($data['reservation'], ['payment_ref' => $rxApiRef]) : ['payment_ref' => $rxApiRef],
        ]);
        if (\Faoxima\Services\Renewal\ProviderRenewal::renewalIsPending($extend)) {
            EndpointSupport::sendJsonResponse(false, "Renewal sent to panel; verification pending", ['operation_id' => (string) ($extend['operation_id'] ?? ''), 'pending_verification' => true], 202);
        }
        if ($extend['status'] == false) {
            $extend['msg'] = \Faoxima\Services\Panels\PanelMessages::rx_panel_error_text($extend['msg'] ?? null, $extend['detail'] ?? null);
            $textreports = "
        خطای تمدید اشتراک
<blockquote>نام پنل : {$panel['name_panel']}</blockquote>
<blockquote>نام اشتراک : {$invoice['username']}</blockquote>
<blockquote>دلیل خطا : {$extend['msg']}</blockquote>";
            sendmessage($invoice['id_user'], (($extend['code'] ?? '') === 'manual_stock_empty') ? "❌ موجودی انبار برای این محصول تمام شده است." : \Faoxima\Services\Renewal\RenewalText::rxRenewalFailureText($extend, "❌خطایی در تمدید اشتراک رخ داده با پشتیبانی در ارتباط باشید"), null, 'HTML');
            if (strlen($setting['Channel_Report']) > 0) {
                telegram('sendmessage', [
                    'chat_id' => $setting['Channel_Report'],
                    'message_thread_id' => $errorreport,
                    'text' => $textreports,
                    'parse_mode' => "HTML"
                ]);
            }
            EndpointSupport::sendJsonResponse(false, "Error in extend service", [[json_decode($extend["msg"], true)]], 200);
        }
        $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output) VALUES (:id_user, :username, :value, :type, :time, :price, :output)");
        $date = date('Y/m/d H:i:s');
        $value = $data['volume_service'] . "_" . $data['time_service'];
        $type = "extend_user_by_admin";
        $price = 0;
        $stmt->bindParam(':id_user', $invoice['id_user'], PDO::PARAM_STR);
        $stmt->bindParam(':username', $invoice['username'], PDO::PARAM_STR);
        $stmt->bindParam(':value', $value, PDO::PARAM_STR);
        $stmt->bindParam(':type', $type, PDO::PARAM_STR);
        $stmt->bindParam(':time', $date, PDO::PARAM_STR);
        $stmt->bindParam(':price', $price, PDO::PARAM_STR);
        $output_json = json_encode($extend);
        $output_json_var = $output_json;
        $stmt->bindParam(':output', $output_json_var, PDO::PARAM_STR);
        $stmt->execute();
        if (empty($extend['queued']) && ($invoice['Status'] ?? '') !== 'disablebyadmin') {
            \Faoxima\Core\Database\Db::update("invoice", "Status", "active", "id_invoice", $data['id_invoice']);
        }
        EndpointSupport::sendJsonResponse(true, "Successful", [
            'queued' => !empty($extend['queued']),
            'reservation_id' => $extend['reservation_id'] ?? null,
            'operation_id' => $extend['operation_id'] ?? null,
            'after' => $extend['rx_renewal']['after'] ?? null,
        ]);
    }
}
