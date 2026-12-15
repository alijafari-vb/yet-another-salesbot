<?php

namespace Faoxima\Services\Fulfillment;

use PDO;
use Throwable;
use RuntimeException;
use Faoxima\Payments\Fulfillment\Store;

final class Inventory
{
    private const USABLE_STOCK = "s.status='active' AND s.content REGEXP '[^[:space:]]'";
    private const STOCK_COLUMNS = [
        'nm_config_stock' => [
            'id' => 'bigint unsigned', 'shelf_id' => 'bigint unsigned', 'codepanel' => 'varchar(191)',
            'codeproduct' => 'varchar(191)', 'tier' => 'varchar(32)', 'format' => 'varchar(32)',
            'content' => 'mediumtext', 'sub_link' => 'mediumtext', 'status' => "enum('active','reserved','delivered','disabled')",
            'assigned_user' => 'varchar(64)', 'assigned_invoice' => 'varchar(64)', 'assigned_mode' => 'varchar(64)',
            'created_at' => 'int unsigned', 'reserved_at' => 'int unsigned', 'delivered_at' => 'int unsigned',
        ],
        'nm_stock_shelves' => [
            'id' => 'bigint unsigned', 'source_codepanel' => 'varchar(191)', 'stock_codepanel' => 'varchar(191)',
            'codeproduct' => 'varchar(191)', 'product_name' => 'varchar(191)', 'volume_gb' => 'decimal(10,2)',
            'service_days' => 'int', 'status' => "enum('active','disabled')",
        ],
        'nm_config_stock_log' => [
            'id' => 'bigint unsigned', 'stock_id' => 'bigint unsigned', 'id_user' => 'varchar(64)',
            'id_invoice' => 'varchar(64)', 'action' => 'varchar(64)', 'payload' => 'mediumtext', 'created_at' => 'int unsigned',
        ],
    ];

    /** Read the installed definition on this connection. Inside a transaction the read pins the tables. */
    public static function verifyInstalled($pdo): bool
    {
        if (!$pdo instanceof PDO) {
            return false;
        }
        try {
            $pdo->query('SELECT s.id FROM nm_config_stock s CROSS JOIN nm_stock_shelves
                CROSS JOIN nm_config_stock_log CROSS JOIN invoice CROSS JOIN marzban_panel LIMIT 0')->closeCursor();
            $metadata = $pdo->query("SELECT c.TABLE_NAME, c.COLUMN_NAME, c.COLUMN_TYPE, c.IS_NULLABLE, c.EXTRA, t.ENGINE
                FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
                  ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
                WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
                  AND c.TABLE_NAME IN ('nm_config_stock','nm_stock_shelves','nm_config_stock_log','invoice','marzban_panel')
                  AND (c.TABLE_NAME NOT IN ('invoice','marzban_panel')
                       OR c.COLUMN_NAME IN ('source_panel_code','national_net_status','stock_source_panel'))");
            $actual = [];
            foreach ($metadata->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['ENGINE'] !== 'InnoDB') {
                    return false;
                }
                $row['COLUMN_TYPE'] = preg_replace('/\A((?:big)?int)\([0-9]+\)/', '$1', $row['COLUMN_TYPE']);
                $actual[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
            }
            foreach (self::STOCK_COLUMNS as $table => $columns) {
                foreach ($columns as $name => $type) {
                    if (($actual[$table][$name]['COLUMN_TYPE'] ?? null) !== $type) {
                        return false;
                    }
                }
                if (!str_contains($actual[$table]['id']['EXTRA'], 'auto_increment')) {
                    return false;
                }
            }
            foreach (['assigned_user', 'assigned_invoice', 'assigned_mode', 'reserved_at', 'delivered_at', 'sub_link', 'shelf_id'] as $name) {
                if ($actual['nm_config_stock'][$name]['IS_NULLABLE'] !== 'YES') {
                    return false;
                }
            }
            foreach (['stock_id', 'payload'] as $name) {
                if ($actual['nm_config_stock_log'][$name]['IS_NULLABLE'] !== 'YES') {
                    return false;
                }
            }
            foreach (['invoice' => ['source_panel_code'], 'marzban_panel' => ['national_net_status', 'stock_source_panel']] as $table => $names) {
                foreach ($names as $name) {
                    if (!preg_match('/\Avarchar\(([0-9]+)\)\z/', $actual[$table][$name]['COLUMN_TYPE'] ?? '', $size)
                        || (int) $size[1] < ($name === 'national_net_status' ? 16 : 64)) {
                        return false;
                    }
                }
            }
            $primaryKeys = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'PRIMARY'
                  AND TABLE_NAME IN ('nm_config_stock','nm_stock_shelves','nm_config_stock_log')")->fetchAll(PDO::FETCH_NUM);
            sort($primaryKeys);
            return $primaryKeys === [['nm_config_stock', 'id'], ['nm_config_stock_log', 'id'], ['nm_stock_shelves', 'id']];
        } catch (Throwable) {
            return false;
        }
    }

    private static function stockTransaction(PDO $pdo, callable $operation)
    {
        $execute = static function (PDO $pdo) use ($operation) {
            if (!self::verifyInstalled($pdo)) {
                throw new RuntimeException(InventoryProvisioning::REVIEW_REQUIRED);
            }
            return $operation($pdo);
        };
        return $pdo->inTransaction() ? $execute($pdo) : Store::tx($pdo, $execute);
    }

    public static function nmStockProductsForExtend($runtimePdo, array $panel, $agent = 'all', $onlyAvailable = false)
    {
        $pdo = $runtimePdo;
        if ($onlyAvailable && !self::verifyInstalled($pdo)) {
            return [];
        }
        $rows = [];
        $params = [':loc' => $panel['name_panel'] ?? ''];
        $sql = "SELECT * FROM product WHERE (FIND_IN_SET(:loc, Location)>0 OR Location='/all')";
        $agent = trim((string)$agent);
        if ($agent !== '' && $agent !== 'all') { $sql .= " AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers'))"; $params[':agent'] = $agent; }
        $sql .= " ORDER BY CAST(price_product AS UNSIGNED) ASC, id ASC";
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($onlyAvailable && !self::hasAvailableProduct($pdo, $panel, $row)) continue;
                $rows[] = $row;
            }
        } catch (Throwable $e) { error_log('nmStockProductsForExtend failed: ' . $e->getMessage()); }
        return $rows;
        }

    public static function nmStockResolveProductToken($runtimePdo, $token, array $panel, $agent = 'all')
    {
        $pdo = $runtimePdo;
        $token = trim((string)$token);
        $params = [':loc' => $panel['name_panel'] ?? ''];
        if (preg_match('/^pid_([0-9]+)$/', $token, $m)) { $sql = "SELECT * FROM product WHERE id=:id AND (FIND_IN_SET(:loc, Location)>0 OR Location='/all') LIMIT 1"; $params[':id'] = (int)$m[1]; }
        else { $sql = "SELECT * FROM product WHERE code_product=:code AND (FIND_IN_SET(:loc, Location)>0 OR Location='/all') LIMIT 1"; $params[':code'] = $token; }
        $agent = trim((string)$agent);
        if ($agent !== '' && $agent !== 'all') { $sql = str_replace(' LIMIT 1', " AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers')) LIMIT 1", $sql); $params[':agent'] = $agent; }
        try { $stmt = $pdo->prepare($sql); $stmt->execute($params); $row = $stmt->fetch(PDO::FETCH_ASSOC); return $row ?: false; }
        catch (Throwable $e) { error_log('nmStockResolveProductToken failed: ' . $e->getMessage()); return false; }
        }

    public static function nmStockSafeUsername($userId, $current = '')
    {
        $base = preg_replace('/[^A-Za-z0-9-]/', '', str_replace('_', '-', (string)$current));
        if ($base === '' || strlen($base) < 3) $base = preg_replace('/[^A-Za-z0-9-]/', '', str_replace('_', '-', (string)$userId)) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        if (strlen($base) > 28) $base = substr($base, 0, 28);
        if (strlen($base) < 3) $base = 'u' . substr(bin2hex(random_bytes(6)), 0, 10);
        return $base;
        }

    public static function nmInvoiceTimestamp(array $invoice){
    $raw=$invoice['time_sell']??null;
    if(is_numeric($raw)) return (int)$raw;
    if(is_string($raw)&&trim($raw)!==''){ $x=strtotime($raw); if($x!==false) return $x; }
    return time();
    }

    public static function nmStockForInvoice($runtimePdo, array $invoice)
    {
        $id = (string) ($invoice['id_invoice'] ?? '');
        $owner = (string) ($invoice['id_user'] ?? '');
        $content = trim((string) ($invoice['user_info'] ?? ''));
        $source = (string) ($invoice['source_panel_code'] ?? '');
        if ($id === '' || $owner === '' || ($content === '' && $source === '') || !self::verifyInstalled($runtimePdo)) {
            return false;
        }
        try {
            $query = $runtimePdo->prepare("SELECT * FROM nm_config_stock WHERE assigned_invoice=? AND BINARY assigned_invoice=?
                ORDER BY COALESCE(delivered_at,reserved_at,created_at,0) DESC, id DESC LIMIT 1");
            $query->execute([$id, $id]);
            $stock = $query->fetch(PDO::FETCH_ASSOC);
            if ($stock) {
                // The latest assignment must agree with the installed invoice projection and owner.
                return $stock['status'] === 'delivered' && $stock['assigned_user'] === $owner
                    && ($content === '' || trim((string) $stock['content']) === $content) ? $stock : false;
            }
            if ($content !== '') {
                $query = $runtimePdo->prepare('SELECT * FROM nm_config_stock WHERE content=? AND BINARY content=? LIMIT 1');
                $query->execute([$content, $content]);
                $stock = $query->fetch(PDO::FETCH_ASSOC);
                if ($stock) {
                    return $stock['status'] === 'delivered' && (string) $stock['assigned_invoice'] === ''
                        && in_array((string) $stock['assigned_user'], ['', $owner], true) && $source !== '' ? $stock : false;
                }
            }
        } catch (Throwable $error) {
            error_log('Inventory lookup unavailable: ' . $error->getMessage());
            return false;
        }
        if ($content !== '' && $source !== '') {
            return ['id' => null, 'content' => $content, 'sub_link' => '', 'tier' => self::nmStockTierFromVolume($invoice['Volume'] ?? 0),
                'format' => self::nmStockDetectFormat($content), 'status' => 'delivered', 'assigned_invoice' => $id];
        }
        return false;
    }

    public static function nmStockSubLinkForInvoice($runtimePdo, array $invoice, ?array $stock = null): string
    {
        $stock ??= self::nmStockForInvoice($runtimePdo, $invoice);
        if (!is_array($stock)) {
            return '';
        }
        $sub = trim((string) ($stock['sub_link'] ?? ''));
        $content = trim((string) ($stock['content'] ?? ''));
        return $sub !== '' ? $sub : (preg_match('/^https?:\/\//i', $content) ? $content : '');
    }

    public static function nmStockEnsureSchema($runtimePdo)
    {
        $pdo = $runtimePdo;
        if (!$pdo instanceof PDO || $pdo->inTransaction()) {
            return false;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS nm_config_stock (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, shelf_id BIGINT UNSIGNED NULL, codepanel VARCHAR(191) NOT NULL DEFAULT 'auto', codeproduct VARCHAR(191) NOT NULL DEFAULT 'auto', tier VARCHAR(32) NOT NULL DEFAULT 'auto', format VARCHAR(32) NOT NULL DEFAULT 'link', content MEDIUMTEXT NOT NULL, sub_link MEDIUMTEXT NULL, status ENUM('active','reserved','delivered','disabled') NOT NULL DEFAULT 'active', assigned_user VARCHAR(64) NULL, assigned_invoice VARCHAR(64) NULL, assigned_mode VARCHAR(64) NULL, created_at INT UNSIGNED NOT NULL DEFAULT 0, reserved_at INT UNSIGNED NULL, delivered_at INT UNSIGNED NULL, UNIQUE KEY uq_nm_config_stock_content (content(191)), KEY idx_nm_stock_lookup (status, codepanel, codeproduct, tier), KEY idx_nm_stock_shelf (status, shelf_id), KEY idx_nm_stock_invoice (assigned_invoice)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS nm_stock_shelves (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(191) NOT NULL, source_codepanel VARCHAR(191) NOT NULL DEFAULT 'auto', stock_codepanel VARCHAR(191) NOT NULL DEFAULT 'auto', category_id VARCHAR(64) NULL, category_name VARCHAR(191) NULL, codeproduct VARCHAR(191) NOT NULL DEFAULT 'auto', product_name VARCHAR(191) NULL, volume_gb DECIMAL(10,2) NOT NULL DEFAULT 0, service_days INT NOT NULL DEFAULT 0, price BIGINT NOT NULL DEFAULT 0, status ENUM('active','disabled') NOT NULL DEFAULT 'active', created_at INT UNSIGNED NOT NULL DEFAULT 0, updated_at INT UNSIGNED NULL, UNIQUE KEY uq_nm_stock_shelf_name_panel (name, source_codepanel), KEY idx_nm_stock_shelf_lookup (status, source_codepanel, codeproduct)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS nm_config_stock_log (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, stock_id BIGINT UNSIGNED NULL, id_user VARCHAR(64) NULL, id_invoice VARCHAR(64) NULL, action VARCHAR(64) NOT NULL, payload MEDIUMTEXT NULL, created_at INT UNSIGNED NOT NULL DEFAULT 0, KEY idx_nm_stock_log_invoice (id_invoice), KEY idx_nm_stock_log_user (id_user)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS nm_stock_product_map (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, source_codepanel VARCHAR(191) NOT NULL DEFAULT 'auto', stock_codepanel VARCHAR(191) NOT NULL DEFAULT 'auto', codeproduct VARCHAR(191) NOT NULL DEFAULT 'auto', category VARCHAR(191) NULL, volume_gb DECIMAL(10,2) NOT NULL DEFAULT 0, service_days INT NOT NULL DEFAULT 0, price BIGINT NOT NULL DEFAULT 0, status ENUM('active','disabled') NOT NULL DEFAULT 'active', created_at INT UNSIGNED NOT NULL DEFAULT 0, updated_at INT UNSIGNED NULL, UNIQUE KEY uq_nm_stock_product_map (source_codepanel, stock_codepanel, codeproduct), KEY idx_nm_stock_product_lookup (status, source_codepanel, codeproduct)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            foreach (['national_net_status' => "VARCHAR(50) NOT NULL DEFAULT 'off_national_net'", 'stock_source_panel' => "VARCHAR(191) NULL"] as $field => $definition) { try { $pdo->exec("ALTER TABLE marzban_panel ADD COLUMN $field $definition"); } catch (Throwable $e) {} }
            foreach (['shelf_id' => "BIGINT UNSIGNED NULL", 'sub_link' => "MEDIUMTEXT NULL"] as $field => $definition) { try { $pdo->exec("ALTER TABLE nm_config_stock ADD COLUMN $field $definition"); } catch (Throwable $e) {} }
            foreach (['category_id' => "VARCHAR(64) NULL", 'category_name' => "VARCHAR(191) NULL"] as $field => $definition) { try { $pdo->exec("ALTER TABLE nm_stock_product_map ADD COLUMN $field $definition"); } catch (Throwable $e) {} }
            foreach (['source_panel_code' => "VARCHAR(191) NULL"] as $field => $definition) { try { $pdo->exec("ALTER TABLE invoice ADD COLUMN $field $definition"); } catch (Throwable $e) {} }
            return self::verifyInstalled($pdo);
        } catch (Throwable $e) {
            error_log('nmStockEnsureSchema failed: ' . $e->getMessage());
        }
        return false;
        }

    public static function nmStockTierFromVolume($volume)
    {
        $volume = (int)ceil((float)$volume);
        if ($volume <= 0) return 'auto';
        if ($volume <= 10) return '10-10';
        $lower = (int)(floor(($volume - 1) / 10) * 10);
        return $lower . '-' . ($lower + 10);
        }

    public static function nmStockDetectFormat($content)
    {
        $content = trim((string)$content);
        if (preg_match('/^https?:\/\//i', $content)) return 'subscription';
        if (preg_match('/^(vmess|vless|trojan|ss|ssr|hysteria2|hy2|tuic|wireguard|wg|vpn|awg|amneziawg|tg):\/\//i', $content)) return 'single';
        if (stripos($content, '[Interface]') !== false || stripos($content, 'PrivateKey') !== false) return 'wireguard';
        return 'text';
        }

    public static function nmStockLog($runtimePdo, $stockId, $userId, $invoiceId, $action, $payload = null): void
    {
        try {
            self::stockTransaction($runtimePdo, static function (PDO $pdo) use ($stockId, $userId, $invoiceId, $action, $payload): void {
                self::writeStockLog($pdo, $stockId, $userId, $invoiceId, $action, $payload);
            });
        } catch (Throwable $error) {
            error_log('Inventory log unavailable: ' . $error->getMessage());
        }
    }

    private static function writeStockLog(PDO $pdo, $stockId, $userId, $invoiceId, string $action, $payload): void
    {
        $stmt = $pdo->prepare('INSERT INTO nm_config_stock_log (stock_id,id_user,id_invoice,action,payload,created_at)
            VALUES (?, ?, ?, ?, ?, ?)');
        $payloadText = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!$stmt->execute([$stockId, (string) $userId, (string) $invoiceId, $action, $payloadText, time()])) {
            throw new RuntimeException(InventoryProvisioning::REVIEW_REQUIRED);
        }
    }

    public static function nmStockCounts($runtimePdo, $panelCode = null)
    {
        $pdo = $runtimePdo;
        if (!self::verifyInstalled($runtimePdo)) return [];
        $where = "status = 'active'";
        $params = [];
        if ($panelCode !== null && trim((string)$panelCode) !== '') { $where .= " AND (codepanel = :codepanel OR codepanel = 'auto')"; $params[':codepanel'] = (string)$panelCode; }
        $stmt = $pdo->prepare("SELECT tier, format, COUNT(*) AS cnt FROM nm_config_stock WHERE $where GROUP BY tier, format ORDER BY tier, format");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

    private static function reserveByTier(PDO $pdo, $panelCode, $productCode, $volume, $userId, $invoiceId, $mode = 'fallback')
    {
        $panelCode = trim((string)$panelCode) !== '' ? trim((string)$panelCode) : 'auto';
        $productCode = trim((string)$productCode) !== '' ? trim((string)$productCode) : 'auto';
        $tier = self::nmStockTierFromVolume($volume);
        $stmt = $pdo->prepare('SELECT s.* FROM nm_config_stock s LEFT JOIN nm_stock_shelves sh ON sh.id=s.shelf_id WHERE '
            . self::USABLE_STOCK . " AND s.tier=:tier AND (s.codepanel=:codepanel_where OR s.codepanel='auto') AND (s.codeproduct=:codeproduct_where OR s.codeproduct='auto') AND (sh.id IS NULL OR sh.status='active') ORDER BY (s.codeproduct=:codeproduct_order) DESC, (s.codepanel=:codepanel_order) DESC, s.shelf_id IS NULL ASC, s.id ASC LIMIT 1");
        $stmt->execute([
            ':tier' => $tier,
            ':codepanel_where' => $panelCode,
            ':codepanel_order' => $panelCode,
            ':codeproduct_where' => $productCode,
            ':codeproduct_order' => $productCode,
        ]);
        return self::reserveSelected($pdo, $stmt->fetch(PDO::FETCH_ASSOC), $userId, $invoiceId, $mode, ['mode' => $mode, 'tier' => $tier, 'product' => $productCode]);
    }

    public static function nmStockReleaseReservation($runtimePdo, $stock): bool
    {
        if (!is_array($stock) || !isset($stock['id'], $stock['assigned_user'], $stock['assigned_invoice'], $stock['assigned_mode'], $stock['reserved_at'])) {
            return false;
        }
        try {
            return self::stockTransaction($runtimePdo, static function (PDO $pdo) use ($stock): bool {
                $update = $pdo->prepare("UPDATE nm_config_stock SET status='active', assigned_user='', assigned_invoice='',
                    assigned_mode='', reserved_at=NULL WHERE id=? AND status='reserved' AND BINARY assigned_user=?
                    AND BINARY assigned_invoice=? AND BINARY assigned_mode=? AND reserved_at=?");
                $update->execute([$stock['id'], $stock['assigned_user'], $stock['assigned_invoice'], $stock['assigned_mode'], $stock['reserved_at']]);
                if ($update->rowCount() !== 1) {
                    return false;
                }
                self::writeStockLog($pdo, $stock['id'], '', '', 'released', ['reason' => 'reservation_rolled_back']);
                return true;
            });
        } catch (Throwable $error) {
            error_log('Inventory release held: ' . $error->getMessage());
            return false;
        }
    }

    private static function reserveSelected(PDO $pdo, $row, $userId, $invoiceId, string $mode, array $log)
    {
        if (!$row) {
            return false;
        }
        $reservedAt = time();
        $update = $pdo->prepare("UPDATE nm_config_stock SET status='reserved', assigned_user=?, assigned_invoice=?,
            assigned_mode=?, reserved_at=? WHERE id=? AND status='active'");
        if (!$update->execute([(string) $userId, (string) $invoiceId, $mode, $reservedAt, $row['id']]) || $update->rowCount() !== 1) {
            throw new RuntimeException(InventoryProvisioning::REVIEW_REQUIRED);
        }
        self::writeStockLog($pdo, $row['id'], $userId, $invoiceId, 'reserved', $log);
        return array_replace($row, ['status' => 'reserved', 'assigned_user' => (string) $userId,
            'assigned_invoice' => (string) $invoiceId, 'assigned_mode' => $mode, 'reserved_at' => $reservedAt]);
    }

    private static function reserveByShelfMatch(PDO $pdo, array $panel, array $product, $userId, $invoiceId, $mode = 'fallback')
    {
        $stockPanel = is_callable([\Faoxima\Services\Fulfillment\Inventory::class, 'nmPanelResolveStockCode']) ? self::nmPanelResolveStockCode($panel) : (trim((string)($panel['code_panel'] ?? '')) ?: 'auto');
        $sourcePanel = trim((string)($panel['code_panel'] ?? '')) ?: $stockPanel;
        $panelCandidates = array_values(array_unique(array_filter([$stockPanel, $sourcePanel, 'auto'], static function ($v) {
            return trim((string)$v) !== '';
        })));
        $productCode = trim((string)($product['code_product'] ?? 'auto')) ?: 'auto';
        $productName = \Faoxima\Telegram\Support\AdminInput::nmNormalizeText($product['name_product'] ?? '');
        $volume = (float)($product['Volume_constraint'] ?? 0);
        $days = (int)($product['Service_time'] ?? 0);
        $tier = self::nmStockTierFromVolume($volume);

        $panelWhereSql = [];
        $panelOrderSql = [];
        $params = [
            ':product_code_stock_where' => $productCode,
            ':product_code_shelf_where' => $productCode,
            ':product_code_stock_order' => $productCode,
            ':product_code_shelf_order' => $productCode,
            ':product_name_where' => $productName,
            ':product_name_order' => $productName,
            ':volume_where' => $volume,
            ':volume_order' => $volume,
            ':days_where' => $days,
            ':days_order' => $days,
        ];
        foreach ($panelCandidates as $i => $candidate) {
            $whereKey = ':panel_where_' . $i;
            $orderKey = ':panel_order_' . $i;
            $panelWhereSql[] = $whereKey;
            $panelOrderSql[] = $orderKey;
            $params[$whereKey] = (string)$candidate;
            $params[$orderKey] = (string)$candidate;
        }


        $stmt = $pdo->prepare('SELECT s.* FROM nm_config_stock s INNER JOIN nm_stock_shelves sh ON sh.id=s.shelf_id WHERE '
            . self::USABLE_STOCK . " AND sh.status='active' AND s.codepanel IN (" . implode(',', $panelWhereSql) . ") AND (s.codeproduct=:product_code_stock_where OR sh.codeproduct=:product_code_shelf_where OR sh.codeproduct='auto' OR sh.product_name=:product_name_where OR (ABS(sh.volume_gb - :volume_where) < 0.001 AND sh.service_days=:days_where)) ORDER BY (s.codeproduct=:product_code_stock_order OR sh.codeproduct=:product_code_shelf_order) DESC, (sh.product_name=:product_name_order) DESC, (ABS(sh.volume_gb - :volume_order) < 0.001 AND sh.service_days=:days_order) DESC, FIELD(s.codepanel, " . implode(',', $panelOrderSql) . "), s.id ASC LIMIT 1");
        $stmt->execute($params);
        return self::reserveSelected($pdo, $stmt->fetch(PDO::FETCH_ASSOC), $userId, $invoiceId, $mode, ['mode' => $mode, 'tier' => $tier, 'product' => $productCode, 'shelf_match' => true]);
    }

    /** Only the winning transition for this exact reservation may publish new delivery. */
    public static function nmStockMarkDelivered($runtimePdo, $stockId, $userId, $invoiceId, $payload = null): bool
    {
        try {
            return self::stockTransaction($runtimePdo, static function (PDO $pdo) use ($stockId, $userId, $invoiceId, $payload): bool {
                $update = $pdo->prepare("UPDATE nm_config_stock SET status='delivered', delivered_at=?
                    WHERE id=? AND status='reserved' AND BINARY assigned_user=? AND BINARY assigned_invoice=?");
                $update->execute([time(), $stockId, (string) $userId, (string) $invoiceId]);
                if ($update->rowCount() !== 1) {
                    return false;
                }
                self::writeStockLog($pdo, $stockId, $userId, $invoiceId, 'delivered', $payload);
                return true;
            });
        } catch (Throwable $error) {
            error_log('Inventory delivery held: ' . $error->getMessage());
            return false;
        }
    }

    public static function nmStockProductForInvoice($runtimePdo, array $invoice)
    {
        $pdo = $runtimePdo;
        try {
            $stmt = $pdo->prepare("SELECT * FROM product WHERE name_product=:name AND (FIND_IN_SET(:loc, Location)>0 OR Location='/all') LIMIT 1");
            $stmt->execute([':name' => $invoice['name_product'] ?? '', ':loc' => $invoice['Service_location'] ?? '']);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($product) return $product;
        } catch (Throwable $e) { error_log('nmStockProductForInvoice failed: ' . $e->getMessage()); }
        return ['code_product' => 'auto', 'name_product' => $invoice['name_product'] ?? '', 'Volume_constraint' => $invoice['Volume'] ?? 0, 'Service_time' => $invoice['Service_time'] ?? 0, 'price_product' => $invoice['price_product'] ?? 0];
        }

    public static function nmStockPanelForInvoice(array $invoice)
    {
        $sourceCode = trim((string)($invoice['source_panel_code'] ?? ''));
        if ($sourceCode !== '') {
            try { $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'code_panel', $sourceCode, 'select'); if (is_array($panel)) return $panel; } catch (Throwable $e) { error_log('nmStockPanelForInvoice source lookup failed: ' . $e->getMessage()); }
        }
        $location = trim((string)($invoice['Service_location'] ?? ''));
        if ($location !== '') {
            try { $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $location, 'select'); if (is_array($panel)) return $panel; } catch (Throwable $e) { error_log('nmStockPanelForInvoice name lookup failed: ' . $e->getMessage()); }
            try { $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'code_panel', $location, 'select'); if (is_array($panel)) return $panel; } catch (Throwable $e) { }
        }
        return false;
        }

    public static function nmStockHasAvailableForProduct($runtimePdo, array $panel, array $product)
    {
        return self::verifyInstalled($runtimePdo) && self::hasAvailableProduct($runtimePdo, $panel, $product);
    }

    private static function hasAvailableProduct(PDO $pdo, array $panel, array $product): bool
    {
        $stockPanel = self::nmPanelResolveStockCode($panel);
        $sourcePanel = trim((string)($panel['code_panel'] ?? '')) ?: $stockPanel;
        $productCode = trim((string)($product['code_product'] ?? 'auto')) ?: 'auto';
        $productName = method_exists(\Faoxima\Telegram\Support\AdminInput::class, 'nmNormalizeText') ? \Faoxima\Telegram\Support\AdminInput::nmNormalizeText($product['name_product'] ?? '') : (string)($product['name_product'] ?? '');
        $volume = (float)($product['Volume_constraint'] ?? 0);
        $days = (int)($product['Service_time'] ?? 0);
        $panelCandidates = array_values(array_unique(array_filter([$stockPanel, $sourcePanel, 'auto'], static function($v){ return trim((string)$v) !== ''; })));
        $panelParamsS = [];
        $panelParamsTier = [];
        $panelParamsSrc = [];
        $panelParamsSt = [];

        $params = [
            ':code_stock' => $productCode,
            ':code_shelf' => $productCode,
            ':tier' => self::nmStockTierFromVolume($volume),
            ':tier_product' => $productCode,
            ':product_name_where' => $productName,
            ':vol' => $volume,
            ':days' => $days,
        ];
        foreach ($panelCandidates as $idx => $candidate) {
            $kS = ':panels_' . $idx;
            $kTier = ':paneltier_' . $idx;
            $kSrc = ':panelsrc_' . $idx;
            $kSt = ':panelst_' . $idx;
            $panelParamsS[] = $kS;
            $panelParamsTier[] = $kTier;
            $panelParamsSrc[] = $kSrc;
            $panelParamsSt[] = $kSt;
            $params[$kS] = (string)$candidate;
            $params[$kTier] = (string)$candidate;
            $params[$kSrc] = (string)$candidate;
            $params[$kSt] = (string)$candidate;
        }
        try {
            // Same eligibility as tier selection and the final shelf fallback. Stop at the first qualifying row.
            $sql = 'SELECT 1 FROM nm_config_stock s LEFT JOIN nm_stock_shelves sh ON sh.id=s.shelf_id WHERE '
                . self::USABLE_STOCK . ' AND ((s.tier=:tier AND s.codepanel IN (' . implode(',', $panelParamsTier) . ")
                    AND (s.codeproduct=:tier_product OR s.codeproduct='auto') AND (sh.id IS NULL OR sh.status='active'))
                OR (sh.status='active' AND (s.codepanel IN (" . implode(',', $panelParamsS) . ') OR sh.source_codepanel IN ('
                . implode(',', $panelParamsSrc) . ') OR sh.stock_codepanel IN (' . implode(',', $panelParamsSt) . "))
                    AND (s.codeproduct=:code_stock OR sh.codeproduct=:code_shelf OR sh.codeproduct='auto'
                        OR sh.product_name=:product_name_where OR (ABS(sh.volume_gb - :vol) < 0.001 AND sh.service_days=:days)))) LIMIT 1";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable $e) { error_log('nmStockHasAvailableForProduct failed: ' . $e->getMessage()); return false; }
        }

    public static function nmPanelBool(?array $panel = null, $field = 'national_net_status', $onValue = 'on_national_net')
    {
        if (!$panel) return false;
        return (($panel[$field] ?? '') === $onValue || ($panel[$field] ?? '') === 'on' || ($panel[$field] ?? '') === 'active');
        }

        public static function nmPanelNationalEnabled(?array $panel = null) { return self::nmPanelBool($panel, 'national_net_status', 'on_national_net'); }

    public static function nmPanelResolveStockCode(?array $panel = null)
    {
        if (!$panel) return 'auto';
        $code = trim((string)($panel['stock_source_panel'] ?? ''));
        if ($code !== '') return $code;
        return trim((string)($panel['code_panel'] ?? '')) !== '' ? $panel['code_panel'] : 'auto';
        }

    public static function nmStockReserveForProduct($runtimePdo, array $panel, array $product, $userId, $invoiceId,
        $mode = 'national_buy', bool $holdUnverified = false)
    {
        try {
            return self::stockTransaction($runtimePdo, static function (PDO $pdo) use ($panel, $product, $userId, $invoiceId, $mode) {
                $invoice = InventoryProvisioning::invoiceForOwner($pdo, (string) $invoiceId, (string) $userId);
                $current = $invoice === null ? null : InventoryProvisioning::currentPanel($pdo, (string) $invoice['Service_location'], $panel);
                if ($current === null || self::nmPanelNationalEnabled($current) !== self::nmPanelNationalEnabled($panel)
                    || !InventoryProvisioning::permitsStock($pdo, $current, $invoice)) {
                    throw new RuntimeException(InventoryProvisioning::REVIEW_REQUIRED);
                }
                $existing = $pdo->prepare("SELECT id FROM nm_config_stock WHERE assigned_invoice=? AND status='reserved' LIMIT 1");
                $existing->execute([(string) $invoiceId]);
                if ($existing->fetchColumn() !== false) {
                    throw new RuntimeException(InventoryProvisioning::REVIEW_REQUIRED);
                }
                $panel = $current;
                $stockPanel = self::nmPanelResolveStockCode($panel);
                $sourcePanel = trim((string)($panel['code_panel'] ?? '')) ?: $stockPanel;
                $productCode = trim((string)($product['code_product'] ?? 'auto')) ?: 'auto';
                $volume = $product['Volume_constraint'] ?? 0;
                $stock = self::reserveByTier($pdo, $stockPanel, $productCode, $volume, $userId, $invoiceId, $mode);
                if (!$stock && $sourcePanel !== $stockPanel) $stock = self::reserveByTier($pdo, $sourcePanel, $productCode, $volume, $userId, $invoiceId, $mode);
                if (!$stock) $stock = self::reserveByShelfMatch($pdo, $panel, $product, $userId, $invoiceId, $mode);
                if (!$stock) $stock = self::reserveByTier($pdo, $stockPanel, 'auto', $volume, $userId, $invoiceId, $mode);
                if (!$stock && $sourcePanel !== $stockPanel) $stock = self::reserveByTier($pdo, $sourcePanel, 'auto', $volume, $userId, $invoiceId, $mode);


                if (!$stock) $stock = self::reserveByShelfLoose($pdo, $panel, $product, $userId, $invoiceId, $mode);
                return $stock;
            });
        } catch (Throwable $error) {
            // The paid renewal caller uses false to authorize its known-empty refund.
            if ($holdUnverified || $mode === 'paid_extend_national_stock' || ($runtimePdo instanceof PDO && $runtimePdo->inTransaction())) {
                throw new RuntimeException(InventoryProvisioning::REVIEW_REQUIRED, previous: $error);
            }
            error_log('Inventory reservation held: ' . $error->getMessage());
            return false;
        }
    }

    private static function reserveByShelfLoose(PDO $pdo, array $panel, array $product, $userId, $invoiceId, $mode = 'fallback_loose')
    {
        $stockPanel = is_callable([\Faoxima\Services\Fulfillment\Inventory::class, 'nmPanelResolveStockCode']) ? self::nmPanelResolveStockCode($panel) : (trim((string)($panel['code_panel'] ?? '')) ?: 'auto');
        $sourcePanel = trim((string)($panel['code_panel'] ?? '')) ?: $stockPanel;
        $panelCandidates = array_values(array_unique(array_filter([$stockPanel, $sourcePanel, 'auto'], static function ($v) {
            return trim((string)$v) !== '';
        })));
        $productCode = trim((string)($product['code_product'] ?? 'auto')) ?: 'auto';
        $productName = method_exists(\Faoxima\Telegram\Support\AdminInput::class, 'nmNormalizeText') ? \Faoxima\Telegram\Support\AdminInput::nmNormalizeText($product['name_product'] ?? '') : (string)($product['name_product'] ?? '');
        $volume = (float)($product['Volume_constraint'] ?? 0);
        $days = (int)($product['Service_time'] ?? 0);
        $panelWhereSqlS = [];
        $panelWhereSqlSrc = [];
        $panelWhereSqlSt = [];
        $params = [
            ':product_code_stock_where' => $productCode,
            ':product_code_shelf_where' => $productCode,
            ':product_name_where' => $productName,
            ':volume_where' => $volume,
            ':days_where' => $days,
        ];
        foreach ($panelCandidates as $i => $candidate) {
            $kS = ':panel_where_s_' . $i;
            $kSrc = ':panel_where_src_' . $i;
            $kSt = ':panel_where_st_' . $i;
            $panelWhereSqlS[] = $kS;
            $panelWhereSqlSrc[] = $kSrc;
            $panelWhereSqlSt[] = $kSt;
            $params[$kS] = (string)$candidate;
            $params[$kSrc] = (string)$candidate;
            $params[$kSt] = (string)$candidate;
        }

        $stmt = $pdo->prepare('SELECT s.* FROM nm_config_stock s INNER JOIN nm_stock_shelves sh ON sh.id=s.shelf_id WHERE '
            . self::USABLE_STOCK . " AND sh.status='active' AND (s.codepanel IN (" . implode(',', $panelWhereSqlS) . ") OR sh.source_codepanel IN (" . implode(',', $panelWhereSqlSrc) . ") OR sh.stock_codepanel IN (" . implode(',', $panelWhereSqlSt) . ")) AND (sh.codeproduct=:product_code_shelf_where OR s.codeproduct=:product_code_stock_where OR sh.codeproduct='auto' OR sh.product_name=:product_name_where OR (ABS(sh.volume_gb - :volume_where) < 0.001 AND sh.service_days=:days_where)) ORDER BY s.id ASC LIMIT 1");
        $stmt->execute($params);
        return self::reserveSelected($pdo, $stmt->fetch(PDO::FETCH_ASSOC), $userId, $invoiceId, $mode, ['mode' => $mode, 'product' => $productCode, 'shelf_loose' => true]);
    }

    public static function nmStockShelfById($runtimePdo, $id)
    {
        $pdo = $runtimePdo;
        if (!self::verifyInstalled($runtimePdo)) { error_log('[STOCK_SHELF_BY_ID] schema_not_ready id=' . var_export($id, true)); return false; }
        try {
            $stmt = $pdo->prepare("SELECT * FROM nm_stock_shelves WHERE id=:id LIMIT 1");
            $stmt->execute([':id' => (int)$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                error_log(sprintf('[STOCK_SHELF_BY_ID] not_found requested_id=%s casted_int=%d', var_export($id, true), (int)$id));
                return false;
            }
            return $row;
        } catch (Throwable $e) {
            error_log('[STOCK_SHELF_BY_ID] exception id=' . var_export($id, true) . ' err=' . $e->getMessage());
            return false;
        }
        }

    public static function nmAnyNationalNetEnabled($runtimePdo)
    {
        $pdo = $runtimePdo;
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM marzban_panel WHERE status = 'active' AND national_net_status = 'on_national_net'");
            $stmt->execute();
            return ((int)$stmt->fetchColumn()) > 0;
        } catch (Throwable $e) {
            return false;
        }
        }

    public static function nmServicePanelAccessBlocked(?array $invoice = null)
    {
        if (!$invoice) return false;
        $serviceLocation = trim((string)($invoice['Service_location'] ?? ''));
        if ($serviceLocation === '') return false;
        try {
            $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $serviceLocation, 'select');
            if (!$panel && !empty($invoice['source_panel_code'])) $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'code_panel', $invoice['source_panel_code'], 'select');
            if (!$panel) return false;
            return self::nmPanelNationalEnabled($panel);
        } catch (Throwable $e) {
            error_log('nmServicePanelAccessBlocked failed: ' . $e->getMessage());
            return false;
        }
        }
}
