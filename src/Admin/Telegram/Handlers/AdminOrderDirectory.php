<?php

declare(strict_types=1);

namespace Faoxima\Admin\Telegram\Handlers;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Admin\Keyboard\AdminBackButton;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Core\Database\Db;
use Faoxima\Orders\Presentation\OrderDisplay;
use Faoxima\Orders\Presentation\OrderEvidence;
use Faoxima\Payments\Receipts\Cancellation;
use Faoxima\Payments\Receipts\ManualReview;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionTable;
use Faoxima\Telegram\Navigation\NavParents;
use Faoxima\Telegram\Navigation\Steps;
use Faoxima\Telegram\Support\Replies;
use PDO;

final class AdminOrderDirectory
{
    private const TITLES = [
        'all' => 'همهٔ سفارش‌ها', 'buy' => 'خرید اشتراک', 'renew' => 'تمدید اشتراک',
        'extra' => 'خرید حجم و زمان اضافه', 'open' => 'سفارش‌های باز', 'receipts' => 'رسیدهای در انتظار تأیید',
    ];
    private const ITEM = '([ior]):([a-zA-Z0-9_-]{1,28}|~[0-9a-f]{24})';
    private const SELECTION = '(all|buy|renew|extra|open|receipts|q[0-9a-f]{10}):([ntas]):([ad]):([1-9][0-9]{0,6})';

    public static function showMenu($chat): void
    {
        Steps::step('home', $chat);
        NavParents::rxNavSetState($chat, 'orders');
        Replies::nm_adminInstantReply($chat, '🧾 <b>مدیریت سفارش‌ها</b>', ['inline_keyboard' => [
            [ManagementDirectory::button('🔎 جستجوی سفارش', 'oadm_find')],
            [ManagementDirectory::button('📋 فهرست سفارش‌ها', 'oadm:all:t:d:1'), ManagementDirectory::button('⏳ سفارش‌های باز', 'oadm:open:t:d:1')],
            [ManagementDirectory::button('🆕 خریدها', 'oadm:buy:t:d:1'), ManagementDirectory::button('🔄 تمدیدها', 'oadm:renew:t:d:1')],
            [ManagementDirectory::button('➕ حجم و زمان اضافه', 'oadm:extra:t:d:1')],
            [ManagementDirectory::button('💳 رسیدهای در انتظار تأیید', 'oadm:receipts:t:d:1')],
            [AdminBackButton::button('adm_hub_main')],
        ]], 'HTML');
    }

    public static function handle(PDO $pdo, $chat, string $callback, array $update, array $user): bool
    {
        if (preg_match('/^oadm_r:([crd]):([0-9]{1,10}):(' . self::SELECTION . ')$/D', $callback, $receipt)) {
            self::receiptAction($pdo, $chat, $receipt[1], $receipt[2], $receipt[3], $user);
            return true;
        }
        if ($callback === '' && ($user['step'] ?? '') === 'admin_receipt_reason' && isset($update['message']['text'])) {
            self::rejectReceipt($pdo, $chat, trim((string) $update['message']['text']), $user);
            return true;
        }
        if ($callback === 'oadm_clear_receipts') {
            Replies::nm_adminInstantReply($chat, 'تمام رسیدهای کارت‌به‌کارت در انتظار تأیید از فهرست خارج شوند؟',
                ['inline_keyboard' => [
                    [['text'=>'🗑 حذف همهٔ رسیدهای معلق', 'callback_data'=>'oadm_clear_receipts_confirm', 'style'=>'danger', '_rxkeep'=>true]],
                    [AdminBackButton::button('oadm:receipts:t:d:1')],
                ]], 'HTML');
            return true;
        }
        if ($callback === 'oadm_clear_receipts_confirm') {
            $count = ManualReview::receiptSoftDeleteAll($pdo);
            self::receiptResult($pdo, $chat, "$count رسید از فهرست انتظار خارج شد.", 'oadm:receipts:t:d:1');
            return true;
        }
        if (preg_match('/^oadm:' . self::SELECTION . '$/D', $callback, $selection)) {
            self::list($pdo, $chat, $selection, $user);
            return true;
        }
        if (preg_match('/^oadm_d:' . self::ITEM . ':(' . self::SELECTION . ')$/D', $callback, $selection)) {
            self::details($pdo, $chat, $selection[1], $selection[2], 'oadm:' . $selection[3]);
            return true;
        }
        return false;
    }

    private static function sources(string $filter, ?string $query): array
    {
        $parts = [];
        $params = [];
        if (in_array($filter, ['all', 'buy', 'open'], true) || $query !== null) {
            $scope = "COALESCE(name_product,'') <> 'سرویس تست' AND COALESCE(bottype,'') <> ?";
            $params[] = ManualSales::INVOICE_TYPE;
            if ($filter === 'open') {
                $scope .= " AND Status IN ('unpaid','wallet_pending','processing','manual_review')";
            }
            if ($query !== null) {
                $scope .= " AND (id_invoice = ? OR id_user = ? OR username LIKE ? ESCAPE '!')";
                array_push($params, $query, $query, ManagementDirectory::pattern($query));
            }
            $parts[] = self::source('i', 'invoice', $scope, [
                'entry'=>'id_invoice', 'owner'=>'id_user', 'label'=>'username', 'kind'=>"'purchase'",
                'state'=>'Status', 'amount'=>'price_product', 'created'=>'time_sell',
            ]);
        }
        if (in_array($filter, ['all', 'renew', 'extra', 'open'], true) || $query !== null) {
            $renewals = "(type = 'extend_user' OR (type = 'wallet_renewal' AND status NOT IN ('paid','done','completed')))";
            $extras = "type IN ('extra_user','extra_time_user')";
            $scope = match ($filter) {
                'renew' => $renewals,
                'extra' => $extras,
                default => "($renewals OR $extras)",
            };
            if ($filter === 'open') {
                $scope .= " AND status IN ('pending','processing','manual_review','applying','review')";
            }
            if ($query !== null) {
                $scope .= " AND (id = ? OR id_user = ? OR username LIKE ? ESCAPE '!')";
                array_push($params, preg_match('/^[0-9]{1,10}$/D', $query) ? $query : 0, $query, ManagementDirectory::pattern($query));
            }
            $parts[] = self::source('o', 'service_other', $scope, [
                'entry'=>'id', 'owner'=>'id_user', 'label'=>'username', 'kind'=>'type',
                'state'=>'status', 'amount'=>'price', 'created'=>'time',
            ]);
        }
        if ($filter === 'receipts' || $query !== null) {
            $scope = "Payment_Method = 'cart to cart' AND payment_Status = 'waiting'";
            if ($query !== null) {
                // Find exact payment codes without duplicating paid orders in the main list.
                $scope = "id_order = ? AND id_order <> ''";
                $params[] = $query;
            }
            $parts[] = self::source('r', 'Payment_report', $scope, [
                'entry'=>'id', 'owner'=>'id_user', 'label'=>'id_order', 'kind'=>"'receipt'",
                'state'=>'payment_Status', 'amount'=>'price', 'created'=>'time',
            ]);
        }
        return [implode(' UNION ALL ', $parts), $params];
    }

    private static function source(string $source, string $table, string $scope, array $columns): string
    {
        $fields = [];
        foreach ($columns as $alias => $column) {
            // Historic tables and the connection can have different collations, including for cast numbers.
            $fields[] = "CONVERT($column USING utf8mb4) COLLATE utf8mb4_unicode_ci AS $alias";
        }
        return "SELECT '$source' AS source, " . implode(', ', $fields) . " FROM $table WHERE $scope";
    }

    private static function list(PDO $pdo, $chat, array $selection, array $user): void
    {
        [, $filter, $sort, $direction, $page] = $selection;
        $query = isset(self::TITLES[$filter]) ? null : ManagementDirectory::query($user, 'o', $filter);
        if (!isset(self::TITLES[$filter]) && $query === null) {
            ManagementDirectory::handle($pdo, $chat, 'oadm_find', [], $user);
            return;
        }
        [$sources, $params] = self::sources($filter, $query);
        $numericAmount = "CASE WHEN amount REGEXP '^-?[0-9]+([.][0-9]+)?$' THEN CAST(amount AS DECIMAL(20,2)) END";
        $dateOrder = "CASE WHEN created REGEXP '^[0-9]{1,11}$' THEN CAST(created AS UNSIGNED)
            ELSE UNIX_TIMESTAMP(REPLACE(LEFT(created, 19), '/', '-')) END";
        $order = match ($sort) {
            'n' => 'label', 'a' => $numericAmount, 's' => 'state', default => $dateOrder,
        };
        [$rows, $total, $page, $pages] = ManagementDirectory::page($pdo, '*', "($sources) AS orders", $params, $order, $direction,
            "$dateOrder DESC, source ASC, entry DESC", (int) $page);
        $prefix = "oadm:$filter";
        $labels = ['n'=>$filter === 'receipts' ? 'کد پرداخت' : 'سفارش', 'a'=>'مبلغ', 's'=>'وضعیت', 't'=>'زمان'];
        $table = [ManagementDirectory::headers($prefix, $sort, $direction, $labels)];
        foreach ($rows as $row) {
            $entry = (string) $row['entry'];
            if ($row['source'] === 'i' && !preg_match('/^[a-zA-Z0-9_-]{1,28}$/D', $entry)) {
                $entry = '~' . substr(hash('sha256', $entry), 0, 24);
            }
            $target = "oadm_d:{$row['source']}:$entry:$filter:$sort:$direction:$page";
            $display = OrderDisplay::telegram($row['source'], $row['kind'], $row['state'], $row['amount']);
            $name = trim((string) $row['label']) ?: (string) $row['entry'];
            $table[] = [
                ManagementDirectory::cell($display['kind_marker'] . " $name", $target),
                ManagementDirectory::cell($display['amount_label'], $target),
                ManagementDirectory::cell($display['state_marker'], $target),
                ManagementDirectory::cell(self::date($row['created'], false), $target),
            ];
        }
        ManagementDirectory::pagination($table, "$prefix:$sort:$direction", $page, $pages);
        if ($filter === 'receipts' && $total > 0) {
            $table[] = [ManagementDirectory::button('🧹 حذف همهٔ رسیدهای معلق', 'oadm_clear_receipts')];
        }
        $table[] = [ManagementDirectory::button('🔎 جستجوی سفارش', 'oadm_find')];
        $table[] = [AdminBackButton::button('adm_orders')];
        $title = self::TITLES[$filter] ?? 'نتایج جستجوی سفارش';
        $caption = "🧾 <b>$title</b>\n\n" . ManagementDirectory::caption($total, $page, $pages, $filter === 'receipts' ? 'رسید' : 'نتیجه');
        if ($total > 0) {
            $caption .= "\nمبلغ به تومان · برای جزئیات روی ردیف بزنید.";
            if ($filter !== 'receipts') {
                $caption .= "\n✅ انجام‌شده · 💳 پرداخت ثبت شده · ⏳ باز · ⚠️ بررسی · ❌ بسته · ▫️ نامشخص";
            }
        }
        Steps::step('home', $chat, $pdo);
        NavParents::rxNavSetState($chat, 'orders');
        Replies::nm_adminInstantReply($chat, $caption, ['inline_keyboard' => $table], 'HTML');
    }

    private static function details(PDO $pdo, $chat, string $source, string $entry, string $back): void
    {
        $actions = [];
        $detail = "oadm_d:$source:$entry:" . substr($back, strlen('oadm:'));
        if ($source === 'i') {
            $match = str_starts_with($entry, '~') ? 'LEFT(SHA2(id_invoice, 256), 24) = ?' : 'id_invoice = ?';
            $query = $pdo->prepare("SELECT id_invoice AS code, id_user AS owner, username AS label, 'purchase' AS kind,
                Status AS state, price_product AS amount, time_sell AS created, name_product, Service_location, Volume, Volume_unit,
                Service_time, (" . ServiceSearch::ADMIN_STATUS . ") AS has_service FROM invoice
                WHERE $match AND COALESCE(name_product, '') <> 'سرویس تست' AND COALESCE(bottype,'') <> ? LIMIT 2");
            $query->execute([ltrim($entry, '~'), ManualSales::INVOICE_TYPE]);
        } elseif ($source === 'o') {
            $query = $pdo->prepare("SELECT id AS code, id_user AS owner, username AS label, type AS kind, status AS state,
                price AS amount, time AS created FROM service_other WHERE id = ?
                AND type IN ('extend_user','extra_user','extra_time_user','wallet_renewal') LIMIT 1");
            $query->execute([$entry]);
        } else {
            $query = $pdo->prepare("SELECT id_order AS code, id_user AS owner, 'receipt' AS kind, payment_Status AS state,
                price AS amount, time AS created, Payment_Method AS method, id_invoice AS payment_for
                FROM Payment_report WHERE id = ? LIMIT 1");
            $query->execute([$entry]);
        }
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $caption = 'این سفارش در دسترس نیست.';
        if (count($rows) === 1) {
            $record = $rows[0];
            $display = OrderDisplay::telegram($source, $record['kind'], $record['state'], $record['amount']);
            $esc = static fn($value): string => htmlspecialchars((string) ($value ?? '—'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $caption = "{$display['kind_marker']} <b>{$display['kind_label']}</b>\n\n"
                . '🧾 ' . ($source === 'r' ? 'کد پرداخت' : 'کد سفارش') . ' <code>' . $esc($record['code']) . "</code>\n"
                . "👤 شناسهٔ تلگرام <code>" . $esc($record['owner']) . "</code>\n";
            if ($source !== 'r') {
                $caption .= '📦 نام اشتراک <code>' . $esc($record['label']) . "</code>\n";
            }
            $caption .= "💰 مبلغ " . $display['amount_label'] . " تومان\n"
                . "{$display['state_marker']} وضعیت " . $esc($display['state_label']) . "\n"
                . "🕒 زمان " . self::date($record['created'], true);
            $evidence = OrderEvidence::fromRecord($source, $record['kind'], $record['state']);
            $caption .= "\nℹ️ شواهد: " . $esc($evidence['note']);
            $invoiceId = null;
            if ($source === 'i') {
                $caption .= "\n\n🏷 طرح " . $esc($record['name_product']) . "\n🖥 پنل " . $esc($record['Service_location'])
                    . "\n💾 حجم " . $esc($record['Volume']) . ' ' . $esc($record['Volume_unit'])
                    . "\n📅 مدت " . $esc($record['Service_time']) . ' روز';
                $invoiceId = (int) $record['has_service'] === 1 ? $record['code'] : null;
            } elseif ($source === 'o' && $record['label'] !== null && $record['label'] !== '') {
                $invoice = SubscriptionInvoice::find($pdo, (string) $record['owner'], $record['label']);
                $invoiceId = $invoice['id_invoice'] ?? null;
            }
            if (is_string($invoiceId) && preg_match('/^[a-zA-Z0-9_-]{1,36}$/D', $invoiceId)) {
                $returnTo = strlen('manageinvoice_' . $invoiceId . ':' . $detail) <= 64 ? $detail : $back;
                $actions[] = [ManagementDirectory::button('📦 جزئیات اشتراک', SubscriptionTable::adminDetails($invoiceId, $returnTo))];
            }
            if ($source === 'r') {
                $purpose = match (explode('|', (string) $record['payment_for'], 2)[0]) {
                    'getconfigafterpay' => 'خرید اشتراک', 'getextenduser' => 'تمدید اشتراک',
                    'getextravolumeuser' => 'حجم اضافه', 'getextratimeuser' => 'زمان اضافه', default => 'شارژ کیف پول یا سایر پرداخت‌ها',
                };
                $method = $record['method'] === 'cart to cart' ? 'کارت‌به‌کارت' : $record['method'];
                $caption .= "\n💳 روش " . $esc($method) . "\n📌 بابت " . $purpose;
                if ($record['method'] === 'cart to cart' && $record['state'] === 'waiting'
                    && (string) $record['code'] !== '') {
                    $selection = substr($back, strlen('oadm:'));
                    $actions[] = [
                        ['text'=>'✅ تأیید رسید', 'callback_data'=>"oadm_r:c:$entry:$selection", 'style'=>'success', '_rxkeep'=>true],
                        ['text'=>'❌ رد رسید', 'callback_data'=>"oadm_r:r:$entry:$selection", 'style'=>'danger', '_rxkeep'=>true],
                    ];
                    $actions[] = [ManagementDirectory::button('🗑 حذف رسید', "oadm_r:d:$entry:$selection")];
                }
            }
            if (preg_match('/^[0-9]{1,20}$/D', (string) $record['owner'])) {
                $userButton = 'manageuser_' . $record['owner'] . ':';
                // The refresh callback has a longer prefix than the initial user button.
                $returnTo = strlen('updateinfouser_' . $record['owner'] . ':' . $detail) <= 64 ? $detail : $back;
                $actions[] = [ManagementDirectory::button('👤 مدیریت کاربر', $userButton . $returnTo)];
            }
        }
        $actions[] = [AdminBackButton::button($back)];
        Steps::step('home', $chat, $pdo);
        NavParents::rxNavSetState($chat, 'orders');
        Replies::nm_adminInstantReply($chat, $caption, ['inline_keyboard' => $actions], 'HTML');
    }

    private static function waitingReceipt(PDO $pdo, string $entry): ?string
    {
        $statement = $pdo->prepare("SELECT id_order FROM Payment_report WHERE id = ?
            AND id_order <> '' AND Payment_Method = 'cart to cart' AND payment_Status = 'waiting'");
        $statement->execute([$entry]);
        $order = $statement->fetchColumn();
        return is_string($order) ? $order : null;
    }

    private static function receiptAction(PDO $pdo, $chat, string $action, string $entry, string $selection, array $user): void
    {
        $detail = "oadm_d:r:$entry:$selection";
        $order = self::waitingReceipt($pdo, $entry);
        if ($order === null) {
            self::receiptResult($pdo, $chat, 'این رسید در انتظار تأیید نیست.', $detail);
            return;
        }
        if ($action === 'r') {
            $state = json_decode((string) ($user['Processing_value'] ?? ''), true);
            $state = is_array($state) ? $state : [];
            $state['admin_receipt_rejection'] = [$entry, $selection];
            Db::update('user', 'Processing_value', json_encode($state, JSON_THROW_ON_ERROR), 'id', $chat);
            Steps::step('admin_receipt_reason', $chat, $pdo);
            Replies::nm_adminInstantReply($chat, '✍️ دلیل رد رسید را برای ارسال به کاربر بنویسید.',
                ['inline_keyboard' => [[AdminBackButton::button($detail)]]], 'HTML');
            return;
        }
        if ($action === 'c') {
            $result = ManualReview::receiptConfirm($pdo, $GLOBALS['setting'] ?? [], $order, ['actor_id'=>$chat, 'actor_label'=>(string) $chat]);
            $notice = !empty($result['ok']) ? '✅ رسید تأیید شد.' : match ($result['reason'] ?? '') {
                'purchase_receipts_pending' => 'ابتدا رسیدهای خرید و تمدید این کاربر را بررسی کنید.',
                'processing', 'race_lost' => '⏳ رسید در حال پردازش است. کمی بعد وضعیت را بررسی کنید.',
                default => '⚠️ تأیید انجام نشد. وضعیت تازهٔ رسید را بررسی کنید.',
            };
        } else {
            $notice = Cancellation::receiptHardDelete($pdo, $order, waitingOnly: true)
                ? '🗑 رسید از فهرست حذف شد.' : '⚠️ حذف انجام نشد. وضعیت تازهٔ رسید را بررسی کنید.';
        }
        self::receiptResult($pdo, $chat, $notice, $action === 'd' ? 'oadm:' . $selection : $detail);
    }

    private static function rejectReceipt(PDO $pdo, $chat, string $reason, array $user): void
    {
        $state = json_decode((string) ($user['Processing_value'] ?? ''), true);
        $pending = $state['admin_receipt_rejection'] ?? null;
        if (!is_array($pending) || !preg_match('/^[0-9]{1,10}$/D', $pending[0] ?? '')
            || !preg_match('/^' . self::SELECTION . '$/D', $pending[1] ?? '')) {
            self::receiptResult($pdo, $chat, 'این درخواست دیگر فعال نیست.', 'oadm:receipts:t:d:1');
            return;
        }
        [$entry, $selection] = $pending;
        $detail = "oadm_d:r:$entry:$selection";
        if ($reason === '' || strlen($reason) > 1600) {
            Replies::nm_adminInstantReply($chat, 'یک دلیل کوتاه برای رد رسید بنویسید.',
                ['inline_keyboard' => [[AdminBackButton::button($detail)]]], 'HTML');
            return;
        }
        $order = self::waitingReceipt($pdo, $entry);
        $result = $order === null ? [] : ManualReview::receiptReject($pdo, $order, $reason, ['actor_id'=>$chat, 'actor_label'=>(string) $chat]);
        unset($state['admin_receipt_rejection']);
        Db::update('user', 'Processing_value', json_encode($state, JSON_THROW_ON_ERROR), 'id', $chat);
        $notice = !empty($result['ok']) ? '❌ رسید رد شد.' : '⚠️ رد انجام نشد. وضعیت تازهٔ رسید را بررسی کنید.';
        self::receiptResult($pdo, $chat, $notice, $detail);
    }

    private static function receiptResult(PDO $pdo, $chat, string $notice, string $back): void
    {
        Steps::step('home', $chat, $pdo);
        Replies::nm_adminInstantReply($chat, $notice, ['inline_keyboard' => [[AdminBackButton::button($back)]]], 'HTML');
    }

    public static function returnCallback(string $callback): ?string
    {
        return preg_match('/:(oadm:' . self::SELECTION . '|oadm_d:' . self::ITEM . ':' . self::SELECTION . ')$/D', $callback, $match) ? $match[1] : null;
    }

    private static function date($raw, bool $full): string
    {
        $raw = trim((string) $raw);
        $zone = new DateTimeZone('Asia/Tehran');
        if (preg_match('/^[0-9]{9,11}$/D', $raw)) {
            return (new DateTimeImmutable('@' . $raw))->setTimezone($zone)->format($full ? 'Y/m/d H:i' : 'm/d H:i');
        }
        $input = str_replace('/', '-', substr($raw, 0, 19));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $input, $zone)
            ?: DateTimeImmutable::createFromFormat('!Y-m-d H:i', $input, $zone);
        return $date === false ? '—' : $date->format($full ? 'Y/m/d H:i' : 'm/d H:i');
    }
}
