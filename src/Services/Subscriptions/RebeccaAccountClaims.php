<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Admin\Reporting\ManualSubscriptionRename;
use Faoxima\Core\Database\Db;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\PanelHttp;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Renewal\ReservationStore;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use stdClass;
use Throwable;

/** Staged, durable ownership for one exact local association and provider account. */
final class RebeccaAccountClaims
{
    public const INVOICE = 'invoice';
    public const MANUAL = 'manual';
    private const TABLE = 'rebecca_account_claim';
    private const LEASE_SECONDS = 300;
    private const REMAINING_SECONDS = 120;

    private function __construct(private readonly PDO $pdo, private readonly array $panel, private readonly string $binding)
    {
    }

    /** Explicit maintenance only. Requests use available() and never call install(). */
    public static function install(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('rebecca_claim_install_in_transaction');
        }
        if ($pdo->exec("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
            owner_kind ENUM('invoice','manual') NOT NULL,
            owner_id VARBINARY(200) NOT NULL,
            panel_id VARCHAR(19) NOT NULL,
            binding CHAR(64) NOT NULL,
            alias VARCHAR(32) NOT NULL,
            username VARCHAR(32) NOT NULL,
            provider_id VARCHAR(19) NULL,
            state ENUM('reserved','attempted','observed','confirmed','review','rejected','retiring','retired') NOT NULL,
            expected VARCHAR(255) NULL,
            attempted_at BIGINT UNSIGNED NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            updated_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (owner_kind,owner_id),
            UNIQUE KEY uniq_rac_alias (panel_id,alias),
            UNIQUE KEY uniq_rac_account (panel_id,provider_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin") === false || !self::available($pdo)) {
            throw new RuntimeException('rebecca_claim_schema_unavailable');
        }
    }

    public static function available(PDO $pdo): bool
    {
        $table = self::query($pdo, 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
            [self::TABLE])->fetchColumn();
        if ($table === false) {
            try {
                self::query($pdo, 'SELECT 1 FROM ' . self::TABLE . ' LIMIT 0');
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1146) {
                    return false;
                }
                throw $error;
            }
        }
        if ($table !== 'InnoDB') {
            throw new RuntimeException('rebecca_claim_schema_incompatible');
        }
        $columns = self::query($pdo, 'SHOW FULL COLUMNS FROM ' . self::TABLE)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $expected = [
            'owner_kind' => "enum('invoice','manual')", 'owner_id' => 'varbinary(200)', 'panel_id' => 'varchar(19)',
            'binding' => 'char(64)', 'alias' => 'varchar(32)', 'username' => 'varchar(32)', 'provider_id' => 'varchar(19)',
            'state' => "enum('reserved','attempted','observed','confirmed','review','rejected','retiring','retired')", 'expected' => 'varchar(255)',
            'attempted_at' => 'bigint unsigned', 'created_at' => 'bigint unsigned', 'updated_at' => 'bigint unsigned',
        ];
        foreach ($expected as $name => $type) {
            $column = $columns[$name] ?? [];
            $actual = preg_replace('/^bigint\([0-9]+\)/', 'bigint', $column['Type'] ?? '');
            $collation = str_starts_with($type, 'bigint') || $name === 'owner_id' ? null : 'ascii_bin';
            if ($actual !== $type || ($column['Collation'] ?? null) !== $collation
                || ($column['Null'] ?? null) !== (in_array($name, ['provider_id','expected','attempted_at'], true) ? 'YES' : 'NO')) {
                throw new RuntimeException('rebecca_claim_schema_incompatible');
            }
        }
        $keys = [];
        foreach (self::query($pdo, 'SHOW INDEX FROM ' . self::TABLE)->fetchAll(PDO::FETCH_ASSOC) as $index) {
            if ((int) $index['Non_unique'] === 0 && $index['Sub_part'] === null) {
                $keys[$index['Key_name']][(int) $index['Seq_in_index']] = $index['Column_name'];
            }
        }
        foreach (['PRIMARY' => ['owner_kind','owner_id'], 'uniq_rac_alias' => ['panel_id','alias'],
            'uniq_rac_account' => ['panel_id','provider_id']] as $name => $columns) {
            $parts = $keys[$name] ?? [];
            ksort($parts);
            if (array_values($parts) !== $columns) {
                throw new RuntimeException('rebecca_claim_schema_incompatible');
            }
        }
        return true;
    }

    /** Absence preserves compatibility for legacy paths. Present staging requires an exact local panel. */
    public static function forPanel(PDO $pdo, array $candidate): ?self
    {
        if (($candidate['type'] ?? null) !== 'rebecca' || !self::available($pdo)) {
            return null;
        }
        $url = Rebecca::rebeccaGetBaseUrl($candidate['url_panel'] ?? null);
        if (!Rebecca::claimTransportAvailable($url) || PanelHttp::faoxima_panel_timeout() > 30) {
            throw new InvalidArgumentException('rebecca_claim_panel_unavailable');
        }
        $panel = self::query($pdo, "SELECT * FROM marzban_panel
            WHERE code_panel=? OR name_panel=? OR (type='rebecca' AND TRIM(TRAILING '/' FROM url_panel)=?) LIMIT 2",
            [$candidate['code_panel'], $candidate['name_panel'], $url])->fetchAll(PDO::FETCH_ASSOC);
        $row = $panel[0] ?? [];
        if (count($panel) !== 1 || ($row['type'] ?? null) !== 'rebecca' || ($row['status'] ?? null) !== 'active'
            || ($row['national_net_status'] ?? null) === 'on_national_net'
            || ((string) $row['id']) !== ((string) $candidate['id']) || Rebecca::canonicalUserId($row['id']) === null
            || $row['code_panel'] !== $candidate['code_panel'] || $row['name_panel'] !== $candidate['name_panel']
            || $row['code_panel'] === '' || $row['name_panel'] === '' || Rebecca::rebeccaGetBaseUrl($row['url_panel']) !== $url
            || !is_string($row['api_key']) || !preg_match('/\A[\x21-\x7e]+\z/', $row['api_key'])) {
            throw new InvalidArgumentException('rebecca_claim_panel_unverified');
        }
        $row['url_panel'] = $url;
        $binding = hash('sha256', json_encode([(string) $row['id'], $row['code_panel'], $row['name_panel'], $url], JSON_THROW_ON_ERROR));
        if (self::query($pdo, 'SELECT 1 FROM ' . self::TABLE . ' WHERE panel_id=? AND binding<>? LIMIT 1', [(string) $row['id'], $binding])
            ->fetchColumn() !== false) {
            throw new InvalidArgumentException('rebecca_claim_binding_changed');
        }
        return new self($pdo, $row, $binding);
    }

    /** Classify a writer even when the binding itself can no longer be verified. */
    public static function stagedPanel(PDO $pdo, string $namePanel): bool
    {
        return self::query($pdo, "SELECT 1 FROM marzban_panel WHERE name_panel=? AND type='rebecca' LIMIT 1", [$namePanel])
            ->fetchColumn() !== false && self::available($pdo);
    }

    public static function forInvoice(PDO $pdo, array $invoice): ?self
    {
        $location = (string) ($invoice['Service_location'] ?? '');
        $rows = self::query($pdo, "SELECT * FROM marzban_panel WHERE name_panel=?
            ORDER BY (type='rebecca') DESC LIMIT 2", [$location])->fetchAll(PDO::FETCH_ASSOC);
        $panel = $rows[0] ?? null;
        if (($panel['type'] ?? null) === 'rebecca') {
            if (count($rows) !== 1 || $panel['name_panel'] !== $location) {
                if (self::available($pdo) || self::hasPresentationProof($invoice)) {
                    throw new InvalidArgumentException('rebecca_claim_panel_unverified');
                }
                return null;
            }
            $claim = self::forPanel($pdo, $panel);
            if ($claim === null && isset($invoice['id_invoice']) && (self::hasPresentationProof($invoice)
                || SubscriptionInvoice::hasStagedAttempt($pdo, $invoice))) {
                throw new InvalidArgumentException('rebecca_claim_schema_withdrawn');
            }
            return $claim;
        }
        if (isset($invoice['id_invoice']) && self::available($pdo)
            && self::query($pdo, 'SELECT 1 FROM ' . self::TABLE . " WHERE owner_kind='invoice' AND owner_id=?",
                [(string) $invoice['id_invoice']])->fetchColumn() !== false) {
            throw new InvalidArgumentException('rebecca_claim_binding_changed');
        }
        if (isset($invoice['id_invoice']) && (self::hasPresentationProof($invoice)
            || (ServiceSearch::cachedPanelUserId($invoice) !== null && SubscriptionInvoice::hasStagedAttempt($pdo, $invoice)))) {
            throw new InvalidArgumentException('rebecca_claim_binding_changed');
        }
        return null;
    }

    public static function hasPresentationProof(array $invoice): bool
    {
        $info = json_decode((string) ($invoice['user_info'] ?? ''), true);
        return isset($info['_rebecca_invoice_binding']);
    }

    /** Page rows use persisted observations and a batched exact claim check. */
    public function presentationIds(array $invoices): array
    {
        $ids = array_values(array_unique(array_filter(array_column($invoices, 'id_invoice'), 'is_string')));
        $claims = [];
        foreach (array_chunk($ids, 100) as $batch) {
            $marks = implode(',', array_fill(0, count($batch), '?'));
            $rows = self::query($this->pdo, "SELECT owner_id,username,provider_id FROM " . self::TABLE . "
                WHERE binding=? AND owner_kind='invoice' AND state='confirmed' AND owner_id IN ($marks)", [$this->binding, ...$batch]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $claims[$row['owner_id']] = $row;
            }
        }
        $result = [];
        foreach ($invoices as $invoice) {
            $order = $invoice['id_invoice'] ?? '';
            $recorded = $claims[$order] ?? [];
            $id = ServiceSearch::cachedPanelUserId($invoice);
            $cache = json_decode((string) ($invoice['user_info'] ?? ''), true);
            if ($id !== null && $id === ($recorded['provider_id'] ?? null) && $invoice['username'] === $recorded['username']
                && ($cache['_rebecca_invoice_binding'] ?? $this->binding) === $this->binding) {
                $result[$order] = $id;
            }
        }
        return $result;
    }

    public function presentationInvoice(string $id): ?array
    {
        $row = self::query($this->pdo, "SELECT owner_id,username FROM " . self::TABLE . "
            WHERE binding=? AND owner_kind='invoice' AND state='confirmed' AND provider_id=?", [$this->binding, $id])->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** A null return permits legacy delivery. A staged failure contains no credentials. */
    public static function credentialObservation(?PDO $pdo, array $invoice, string $actor): ?array
    {
        $unavailable = ['live' => null];
        if ($pdo === null || (string) ($invoice['id_user'] ?? '') !== $actor) {
            return $unavailable;
        }
        try {
            $claim = self::forInvoice($pdo, $invoice);
            if ($claim === null) {
                return null;
            }
            return $claim->withInvoiceWriter($invoice, static function (array $current, string $lease) use ($pdo, $claim, $invoice, $unavailable): array {
                if (!in_array($current['Status'], ['active','sendedwarn','end_of_time','end_of_volume','expired','limited',
                    'on_hold','send_on_hold','disabled','disablebyadmin'], true) || $current['Status'] !== $invoice['Status']
                    || ($current['subscription_token'] ?? null) !== ($invoice['subscription_token'] ?? null)
                    || !empty($current['source_panel_code']) || SubscriptionInvoice::hasOpenTransfer($pdo, $current['id_invoice'])
                    || SubscriptionInvoice::stagedPending($pdo, $current) !== null) {
                    return $unavailable;
                }
                $proof = $claim->invoiceEvidence($current);
                $live = $claim->presentationUser($current);
                $claim->requireInvoiceWriter($current, $lease, $proof);
                $latest = $claim->invoiceRow($current);
                if ($latest['Status'] !== $current['Status'] || ($latest['subscription_token'] ?? null) !== ($current['subscription_token'] ?? null)
                    || ($live['paused_by'] ?? '') === 'credit') {
                    return $unavailable;
                }
                $live['links'] = Rebecca::rebeccaVerifiedConfigLinks($live['links']);
                if (!\Faoxima\Services\Delivery\ServiceDelivery::rxValidSubscriptionUrl($live['subscription_url'])) {
                    $live['subscription_url'] = '';
                }
                unset($live['single_config_file']);
                return ['live' => $live];
            });
        } catch (Throwable) {
            return $unavailable;
        }
    }

    /** Render from the original authenticated by-ID response without additional alias lookups. */
    public function presentationUser(array $invoice): array
    {
        $live = $this->invoiceUser($invoice);
        foreach (['expire', 'data_limit', 'used_traffic'] as $field) {
            if (!array_key_exists($field, $live)
                || ($live[$field] === null ? $field === 'used_traffic' : !is_int($live[$field]) || $live[$field] < 0)) {
                throw new InvalidArgumentException('rebecca_claim_presentation_unverified');
            }
        }
        $traffic = ['usage_bytes' => is_int($live['used_traffic'] ?? null) && $live['used_traffic'] > 0 ? $live['used_traffic'] : null];
        $quota = $live['data_limit'] ?? null;
        if (array_key_exists('data_limit', $live) && ($quota === null || (is_int($quota) && $quota > 0))) {
            $traffic['quota_bytes'] = $quota;
        }
        $time = [];
        $expiry = $live['expire'] ?? null;
        if (($live['on_hold_expire_duration'] ?? null) === null && ($live['on_hold_timeout'] ?? null) === null
            && array_key_exists('expire', $live) && $live['status'] !== 'on_hold'
            && (is_int($expiry) || ($expiry === null && (in_array($live['status'], ['active','limited'], true)
                || ($live['status'] === 'disabled' && array_key_exists('on_hold_expire_duration', $live) && array_key_exists('on_hold_timeout', $live)))))) {
            $time['expire'] = $expiry;
        }
        if (is_string($live['online_at'] ?? null) && strlen($live['online_at']) <= 30) {
            $time['online_at'] = $live['online_at'];
        }
        $link = $live['subscription_url'];
        if (($this->panel['subvip'] ?? '') === 'onsubvip' && !empty($GLOBALS['domainhosts'])) {
            $link = 'https://' . $GLOBALS['domainhosts'] . '/sub/' . ($invoice['subscription_token'] ?? $invoice['id_invoice']);
        }
        $links = array_values(array_filter(is_array($live['links'] ?? null) ? $live['links'] : [],
            static fn ($value): bool => is_string($value) && trim($value) !== ''));
        if ($links === [] && $link !== '') {
            $links[] = $link;
        }
        return array_replace($live, [
            'subscription_url' => $link, 'links' => $links, 'data_limit' => (int) $quota, 'expire' => (int) $expiry,
            'used_traffic' => (int) ($live['used_traffic'] ?? 0), 'data_limit_reset' => $live['data_limit_reset_strategy'] ?? null,
            '_rebecca_traffic_evidence' => $traffic, '_rebecca_time_evidence' => $time,
        ]);
    }

    /** Insert and reserve together. The callback must insert exactly the supplied invoice and owner. */
    public function createInvoice(string $order, string $actor, string $name, array $product, array $payload, callable $insert): array
    {
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('rebecca_claim_runtime_unavailable');
        }
        $this->pdo->beginTransaction();
        try {
            $insert('processing');
            $invoice = $this->invoiceRow(['id_invoice' => $order, 'id_user' => $actor, 'username' => $name]);
            if ($invoice['Status'] !== 'processing' || !empty($invoice['user_info'])) {
                throw new InvalidArgumentException('rebecca_claim_projection_conflict');
            }
            $this->reserve(self::INVOICE, $order, $name);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        try {
            $output = $this->provision(self::INVOICE, $order, $name, $product, $payload);
            $success = ($output['status'] ?? '') === 'successful';
            $state = $success ? 'active' : (!empty($output['no_mutation']) ? 'Unsuccessful' : 'manual_review');
            $cache = $success ? json_encode(array_intersect_key($output,
                array_flip(['username','panel_user_id','subscription_url'])) + ['_rebecca_invoice_binding' => $this->binding], JSON_THROW_ON_ERROR) : null;
            if (self::query($this->pdo, "UPDATE invoice SET Status=?,user_info=? WHERE BINARY id_invoice=?
                AND BINARY id_user=? AND BINARY Service_location=? AND BINARY username=? AND Status='processing'
                AND (user_info IS NULL OR user_info='')", [$state, $cache, $order, $actor, $this->panel['name_panel'], $name])->rowCount() === 1
                && $output !== null) {
                \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $order);
                return $output;
            }
        } catch (Throwable $e) {
            error_log('[rebecca_claim] invoice provisioning requires review: ' . $e::class);
        }
        self::query($this->pdo, "UPDATE invoice SET Status='manual_review' WHERE BINARY id_invoice=?
            AND BINARY id_user=? AND BINARY Service_location=? AND BINARY username=? AND Status='processing'",
            [$order, $actor, $this->panel['name_panel'], $name]);
        return ['status' => 'Unsuccessful', 'code' => 'uncertain', 'msg' => 'Rebecca account requires review'];
    }

    private function invoiceRow(array $invoice): array
    {
        $row = self::query($this->pdo, 'SELECT * FROM invoice WHERE BINARY id_invoice=? AND BINARY id_user=?
            AND BINARY username=? AND BINARY Service_location=?',
            [(string) $invoice['id_invoice'], (string) $invoice['id_user'], (string) $invoice['username'], $this->panel['name_panel']])
            ->fetch(PDO::FETCH_ASSOC);
        if ($row === false || (isset($invoice['Service_location']) && $invoice['Service_location'] !== $row['Service_location'])) {
            throw new InvalidArgumentException('rebecca_claim_invoice_changed');
        }
        return $row;
    }

    private function invoiceIdentity(array $invoice, array $states = ['confirmed']): array
    {
        $row = $this->invoiceRow($invoice);
        $order = (string) $row['id_invoice'];
        $name = $row['username'];
        self::validate(self::INVOICE, $order, $name);
        $cache = json_decode((string) $row['user_info'], true);
        $id = Rebecca::canonicalUserId($cache['panel_user_id'] ?? null);
        $claim = $this->find(self::INVOICE, $order, $name);
        if ($id === null || ($cache['username'] ?? $name) !== $name || ($claim['provider_id'] ?? null) !== $id
            || !in_array($claim['state'], $states, true)) {
            throw new InvalidArgumentException('rebecca_claim_unverified');
        }
        $this->requireLocalAlias(self::INVOICE, $order, $name);
        return [$order, $name, $id, $claim['state']];
    }

    /** Read exclusively on the verified ID and the bound panel. */
    public function invoiceUser(array $invoice, bool $checkRemoval = false): array
    {
        [$order, $name, $id, $state] = $this->invoiceIdentity($invoice, $checkRemoval ? ['confirmed','retiring','retired'] : ['confirmed']);
        if ($state !== 'confirmed' && self::isAbsence($this->request('GET', '/api/users/by-id/' . $id))) {
            return ['status' => 'Unsuccessful', 'http_code' => 404, 'panel_user_id' => $id];
        }
        $data = $this->readId($id, $name);
        if ($data === null) {
            throw new InvalidArgumentException('rebecca_claim_unverified');
        }
        $data['panel_user_id'] = $id;
        $data['subscription_url'] = Rebecca::rebeccaSubscriptionUrl($data, $this->panel['url_panel']);
        $data['rebecca_refund_evidence'] = [
            'username' => $name, 'status' => $data['status'],
            'usage_bytes' => is_int($data['used_traffic'] ?? null) && $data['used_traffic'] >= 0 ? $data['used_traffic'] : null,
            'data_limit' => array_key_exists('data_limit', $data) ? $data['data_limit'] ?? 0 : null,
            'expire' => array_key_exists('expire', $data) ? $data['expire'] ?? 0 : null,
        ];
        return $data;
    }

    /** A public feed may render a confirmed account but never discover one by username. */
    public function subscriptionFeedLinks(array $invoice): array
    {
        $name = $invoice['username'];
        $live = $this->invoiceUser($invoice);
        if (($live['paused_by'] ?? '') === 'credit') {
            return [];
        }
        $links = Rebecca::rebeccaBuildDisplayLinks($this->panel['name_panel'], $live, $name,
            function (string $credential) use ($name): array {
                if (!preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $credential)) {
                    return ['status' => false];
                }
                $reply = $this->request('GET', '/sub/' . rawurlencode($name) . '/' . rawurlencode($credential) . '/info', timeout: 4);
                return $reply['code'] === 200 && $reply['body'] instanceof stdClass
                    ? ['status' => true, 'data' => json_decode($reply['json'], true)] : ['status' => false];
            });
        if ($links === [] && $live['subscription_url'] !== '') {
            $links = [$live['subscription_url']];
        }
        $current = $this->invoiceRow($invoice);
        if ($current['Status'] !== $invoice['Status'] || ($current['subscription_token'] ?? null) !== ($invoice['subscription_token'] ?? null)
            || $this->invoiceEvidence($current)['id'] !== $live['panel_user_id']) {
            return [];
        }
        return $links;
    }

    public function needsOwnershipReview(array $invoice): bool
    {
        $claim = $this->find(self::INVOICE, (string) $invoice['id_invoice'], $invoice['username']);
        return ($claim['state'] ?? null) !== 'confirmed';
    }

    /** Local evidence for an operation journal. The actor is part of the proof. */
    public function invoiceEvidence(array $invoice, bool $removal = false): array
    {
        [$order, , $id] = $this->invoiceIdentity($invoice, $removal ? ['confirmed','retiring','retired'] : ['confirmed']);
        return ['invoice' => $order, 'actor' => (string) $invoice['id_user'], 'binding' => $this->binding, 'id' => $id];
    }

    public function requireInvoiceEvidence(array $invoice, mixed $evidence): void
    {
        if ($this->invoiceEvidence($invoice) !== $evidence) {
            throw new InvalidArgumentException('rebecca_operation_identity_changed');
        }
    }

    public function requireInvoiceWriter(array $invoice, string $lease, array $evidence): void
    {
        $this->requireInvoiceEvidence($invoice, $evidence);
        $this->requireWriterLease([self::INVOICE, $evidence['invoice'], $invoice['username'], $evidence['id']], $lease);
    }

    public static function exactTerms(array $live, array $fields): bool
    {
        foreach ($fields as $field => $expected) {
            $value = in_array($field, ['expire', 'data_limit'], true) && $expected === 0 ? null : $expected;
            if (!array_key_exists($field, $live) || $live[$field] !== $value) {
                return false;
            }
        }
        return $fields !== [];
    }

    /** Lease acquisition must precede SQL row locks and any provider mutation. */
    public function acquireInvoiceWriter(array $invoice, ?string $heldLease = null): array
    {
        $order = (string) $invoice['id_invoice'];
        self::validate(self::INVOICE, $order, (string) $invoice['username']);
        $key = ReservationStore::serviceKey($order, '', '');
        $lease = $heldLease ?? bin2hex(random_bytes(16));
        if ($this->pdo->inTransaction() || (int) self::query($this->pdo, 'SELECT @@autocommit')->fetchColumn() !== 1
            || ($heldLease === null && !ReservationStore::lockAcquireExisting($this->pdo, $key, $lease, self::LEASE_SECONDS))) {
            throw new RuntimeException('rebecca_claim_service_busy');
        }
        try {
            $current = self::forPanel($this->pdo, $this->panel);
            if ($current === null || $current->binding !== $this->binding || $current->panel['api_key'] !== $this->panel['api_key']
                || !ReservationStore::lockOwned($this->pdo, $key, $lease, self::REMAINING_SECONDS)) {
                throw new RuntimeException('rebecca_claim_service_busy');
            }
            $row = $this->invoiceRow($invoice);
            if (array_key_exists('user_info', $invoice)
                && ServiceSearch::cachedPanelUserId($invoice) !== ServiceSearch::cachedPanelUserId($row)) {
                throw new InvalidArgumentException('rebecca_claim_invoice_changed');
            }
            return [$row, $lease];
        } catch (Throwable $e) {
            if ($heldLease === null) {
                $this->releaseInvoiceWriter($invoice, $lease);
            }
            throw $e;
        }
    }

    public function releaseInvoiceWriter(array $invoice, string $lease): void
    {
        ReservationStore::lockRelease($this->pdo, ReservationStore::serviceKey($invoice['id_invoice'], '', ''), $lease);
    }

    public function withInvoiceWriter(array $invoice, callable $action, ?string $heldLease = null): mixed
    {
        [$current, $lease] = $this->acquireInvoiceWriter($invoice, $heldLease);
        try {
            return $action($current, $lease);
        } finally {
            if ($heldLease === null) {
                $this->releaseInvoiceWriter($current, $lease);
            }
        }
    }

    /** Invoke inside withInvoiceWriter. Retrying a removal can only verify absence. */
    public function removeInvoice(array $invoice, array $owned = []): bool
    {
        [$order, $name, $id] = $this->invoiceIdentity($invoice, ['confirmed','retiring','retired']);
        if (SubscriptionInvoice::stagedPending($this->pdo, $invoice, $owned) !== null) {
            return false;
        }
        $this->startRemoval(self::INVOICE, $order, $name, $id);
        return $this->confirmRemoval(self::INVOICE, $order, $name, $id);
    }

    /** An unverified renewal can still change this account after its worker exits. */
    public function unresolvedRenewal(string $localId, ?string $currentOperation = null): bool
    {
        return self::query($this->pdo, "SELECT 1 FROM renewal_operation WHERE service_key=?
            AND (state IN ('applying','uncertain','reconciling','manual_review') OR (state='verified' AND finalize_state='pending'))
            AND (? IS NULL OR BINARY op_id<>?) LIMIT 1",
            [ReservationStore::serviceKey($localId, '', ''), $currentOperation, $currentOperation])->fetchColumn() !== false;
    }

    /** Remove and archive an explicit invoice under the same change lock. */
    public function archiveInvoice(array $invoice, string $status, ?int $refund = null): bool
    {
        $id = (string) $invoice['id_invoice'];
        if (!SubscriptionInvoice::holdChange($this->pdo, $id)) {
            return false;
        }
        try {
            return $this->withInvoiceWriter($invoice, function (array $current) use ($id, $status, $refund): bool {
                if (in_array($current['Status'], ['removebyadmin','removedbyadmin','removebyuser','refunded'], true)) {
                    return false;
                }
                $prior = SubscriptionInvoice::archiveAttempt($current);
                $attempt = ['identity' => $this->invoiceEvidence($current, removal: $prior !== null), 'status' => $status, 'refund' => $refund];
                $owned = ['archive' => $attempt];
                if (($prior !== null && $prior !== $attempt) || SubscriptionInvoice::stagedPending($this->pdo, $current, $owned) !== null) {
                    return false;
                }
                $where = 'BINARY id_invoice=? AND BINARY id_user=? AND BINARY username=? AND BINARY Service_location=? AND Status=?
                    AND BINARY notifctions <=> ?';
                $scope = [$id, $current['id_user'], $current['username'], $current['Service_location'], $current['Status']];
                if ($prior === null) {
                    $notifications = json_decode((string) $current['notifctions']);
                    if ($notifications === null && in_array($current['notifctions'], [null, ''], true)) {
                        $notifications = new stdClass();
                    }
                    if (!$notifications instanceof stdClass) {
                        return false;
                    }
                    $notifications->rebecca_archive = $attempt;
                    $recorded = json_encode($notifications, JSON_THROW_ON_ERROR);
                    if (self::query($this->pdo, 'UPDATE invoice SET notifctions=? WHERE ' . $where,
                        [$recorded, ...$scope, $current['notifctions']])->rowCount() !== 1) {
                        return false;
                    }
                    $current['notifctions'] = $recorded;
                }
                if (!$this->removeInvoice($current, $owned)) {
                    return false;
                }
                $sql = "UPDATE invoice SET Status=?,notifctions=JSON_REMOVE(notifctions,'$.rebecca_archive') WHERE " . $where;
                $params = [$status, ...$scope, $current['notifctions']];
                $saved = $refund === null ? self::query($this->pdo, $sql, $params)->rowCount() === 1
                    : \Faoxima\Payments\Settlement\Refunds::invoiceOnce($this->pdo, $id, $sql, $params,
                        $current['id_user'], $refund, 'بازگشت وجه لغو سرویس') === 'refunded';
                if ($saved) {
                    \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
                    SubscriptionStatus::invalidate($current['Service_location'], $current['username'], $id);
                }
                return $saved;
            });
        } finally {
            SubscriptionInvoice::releaseChange($this->pdo, $id);
        }
    }

    /** Unsettled upstream attempts retain ownership until their existing journals resolve. */
    public function panelCode(): string
    {
        return $this->panel['code_panel'];
    }

    /** Reuse the service history journal for an explicit status change or credential rotation. */
    public function pendingControl(array $invoice, string $kind): ?array
    {
        $rows = self::query($this->pdo, "SELECT id, id_user, username, type, value FROM service_other WHERE type IN ('subscription_status','subscription_rotate')
            AND status IN ('pending','review')
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value),value,NULL), '$.invoice'))=? LIMIT 2",
            [(string) $invoice['id_invoice']])->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }
        $entry = count($rows) === 1 ? $rows[0] : [];
        $meta = json_decode((string) ($entry['value'] ?? ''), true);
        if (($entry['type'] ?? null) !== $kind || (string) $entry['id_user'] !== (string) $invoice['id_user']
            || $entry['username'] !== $invoice['username'] || ($meta['identity'] ?? null) !== $this->invoiceEvidence($invoice)) {
            throw new InvalidArgumentException('rebecca_control_pending');
        }
        return $entry + ['meta' => $meta];
    }

    /** Must be committed under the invoice service lease before calling the provider. */
    public function startControl(array $invoice, string $lease, string $kind, string $target, array $context = []): int
    {
        if (!in_array($kind, ['subscription_status','subscription_rotate'], true) || $this->pdo->inTransaction()) {
            throw new RuntimeException('rebecca_control_unavailable');
        }
        $this->requireWriterLease($this->renewalOwner($invoice), $lease);
        if ($this->unresolvedRenewal((string) $invoice['id_invoice']) || $this->pendingControl($invoice, $kind) !== null) {
            throw new RuntimeException('rebecca_control_pending');
        }
        self::query($this->pdo, "INSERT INTO service_other (id_user,username,value,type,time,price,output,status)
            VALUES (?,?,?,?,?,'0','sent','pending')", [$invoice['id_user'], $invoice['username'],
            json_encode(['invoice' => (string) $invoice['id_invoice'], 'identity' => $this->invoiceEvidence($invoice),
                'target' => $target] + $context, JSON_THROW_ON_ERROR), $kind, date('Y/m/d H:i:s')]);
        return (int) $this->pdo->lastInsertId();
    }

    public function finishControl(int $operation, string $status): void
    {
        if (!in_array($status, ['done','review','failed'], true) || self::query($this->pdo,
            "UPDATE service_other SET status=?,output=? WHERE id=? AND status IN ('pending','review')",
            [$status, $status, $operation])->rowCount() !== 1) {
            throw new RuntimeException('rebecca_control_changed');
        }
    }

    /** The transfer journal must mark this attempt before calling. */
    public function rotateInvoice(array $invoice, string $previous, int $operation): ?string
    {
        [$order, $name, $id] = $this->invoiceIdentity($invoice);
        if (SubscriptionInvoice::stagedPending($this->pdo, $invoice, ['service' => $operation]) !== null) {
            return null;
        }
        $before = $this->invoiceUser($invoice);
        $beforeLink = $before['subscription_url'];
        if ($beforeLink === '' || !hash_equals($previous, hash('sha256', $beforeLink))) {
            return null;
        }
        $reply = $this->request('POST', '/api/users/by-id/' . $id . '/revoke_sub');
        $ack = Rebecca::canonicalUserId($reply['body']->id ?? null);
        $data = $this->requireConfirmed(self::INVOICE, $order, $name, $id);
        $link = Rebecca::rebeccaSubscriptionUrl($data, $this->panel['url_panel']);
        return $reply['code'] === 200 && $ack === $id && ($reply['body']->username ?? null) === $name
            && $link !== '' && $link !== $beforeLink ? hash('sha256', $link) : null;
    }

    /** Resolve manual renewal only from the committed manual-sale journal. */
    public function manualRenewalOwner(string $operation, string $name, string $key): array
    {
        $row = self::query($this->pdo, "SELECT s.id,s.provider_id FROM admin_manual_sale o
            JOIN admin_manual_subscription s ON s.id=o.subscription_id
            WHERE BINARY o.id=? AND o.order_kind='renew' AND o.state IN ('provisioning','review')
            AND BINARY o.panel_code=? AND BINARY o.panel_name=? AND BINARY o.username=? AND s.source_invoice IS NULL",
            [$operation, $this->panel['code_panel'], $this->panel['name_panel'], $name])->fetch(PDO::FETCH_ASSOC);
        $id = Rebecca::canonicalUserId($row['provider_id'] ?? null);
        if ($id === null || ReservationStore::serviceKey($row['id'], '', '') !== $key) {
            throw new InvalidArgumentException('rebecca_claim_unverified');
        }
        $this->requireLocalAlias(self::MANUAL, $row['id'], $name);
        return [self::MANUAL, $row['id'], $name, $id];
    }

    /** The caller holds the shared lease and an operation journal for any mutation. */
    public function renewalOwner(array $invoice): array
    {
        [$owner, $name, $id] = $this->invoiceIdentity($invoice);
        return [self::INVOICE, $owner, $name, $id];
    }

    public function manualOwner(array $subscription): array
    {
        [$owner, $name, $id] = [$subscription['id'], $subscription['username'], $subscription['provider_id']];
        $claim = $this->find(self::MANUAL, $owner, $name);
        if ($subscription['source_invoice'] !== null || $subscription['panel_code'] !== $this->panel['code_panel']
            || $subscription['panel_name'] !== $this->panel['name_panel'] || $id === null
            || ($claim['provider_id'] ?? null) !== $id || ($claim['state'] ?? null) !== 'confirmed') {
            throw new InvalidArgumentException('rebecca_claim_unverified');
        }
        $this->requireLocalAlias(self::MANUAL, $owner, $name);
        return [self::MANUAL, $owner, $name, $id];
    }

    public function manualEvidence(array $subscription): array
    {
        [, $owner, , $id] = $this->manualOwner($subscription);
        return ['manual' => $owner, 'binding' => $this->binding, 'id' => $id];
    }

    /** A local draft is eligible only after an exact, typed provider absence response. */
    public function legacyDraftAbsenceProof(array $invoice): string
    {
        $order = (string) $invoice['id_invoice'];
        $name = (string) $invoice['username'];
        self::validate(self::INVOICE, $order, $name);
        $this->requireLocalAlias(self::INVOICE, $order, $name);
        $reply = $this->request('GET', '/api/user/' . rawurlencode($name), timeout: 4);
        if (!self::isAbsence($reply)) {
            throw new InvalidArgumentException(self::legacyReadFailure($reply) ?? 'unpaid_provider_absence_unverified');
        }
        return $this->legacyProof(self::INVOICE, $invoice, '', null);
    }

    /** Diagnostic only. Neither provider observations nor alternate links can create a claim here. */
    public function legacyAuditOwnership(string $kind, array $row, string $reason, int $deadline, bool $observeUnboundAlias = false): array
    {
        $invoice = $kind === self::INVOICE;
        $owner = (string) $row[$invoice ? 'id_invoice' : 'id'];
        $name = (string) $row['username'];
        self::validate($kind, $owner, $name);
        $this->requireLocalAlias($kind, $owner, $name);
        $cache = $invoice ? json_decode((string) $row['user_info'], true) : null;
        $id = Rebecca::canonicalUserId($invoice ? ($cache['panel_user_id'] ?? null) : $row['provider_id']);
        $evidence = [$id === null ? 'local_provider_id_unavailable' : 'local_provider_id_present'];
        if ($reason === 'historical_credential_missing') {
            $link = $invoice ? ($cache['subscription_url'] ?? (is_array($cache) ? null : $row['user_info'])) : $row['link'];
            $evidence[] = match (true) {
                isset($cache['_rebecca_invoice_binding']) => 'staged_binding_needs_recovery',
                !is_string($link) || trim($link) === '' => 'historical_link_absent',
                self::legacyCredential($link) === null => 'historical_link_not_supported',
                default => 'historical_link_requires_review',
            };
            if ($invoice) {
                $linked = self::query($this->pdo, 'SELECT link FROM admin_manual_subscription
                    WHERE BINARY source_invoice=? AND BINARY panel_code=? AND BINARY panel_name=? AND BINARY username=? LIMIT 1',
                    [$owner, $this->panel['code_panel'], $this->panel['name_panel'], $name])->fetchColumn();
                if (self::legacyCredential($linked) !== null) {
                    $evidence[] = 'linked_manual_credential_available_for_review';
                }
            }
            if ($id === null && !$observeUnboundAlias) {
                return $evidence;
            }
        }
        if (hrtime(true) > $deadline) {
            return [...$evidence, 'provider_diagnostic_budget_exceeded'];
        }
        if ($id !== null) {
            $reply = $this->request('GET', '/api/users/by-id/' . $id, timeout: 4);
            $outcome = self::legacyAuditRead($reply, $name, $id);
            $evidence[] = 'by_id_' . $outcome;
            if ($reason === 'historical_credential_missing' || $outcome !== 'absent') {
                return $evidence;
            }
        }
        if (hrtime(true) > $deadline) {
            return [...$evidence, 'provider_diagnostic_budget_exceeded'];
        }
        $reply = $this->request('GET', '/api/user/' . rawurlencode($name), timeout: 4);
        $outcome = self::legacyAuditRead($reply, $name, $id);
        $evidence[] = 'by_alias_' . $outcome;
        // An optional diagnostic observation is not a provider identity proof.
        if ($observeUnboundAlias && $outcome === 'identity_visible') {
            $evidence[] = 'provider_status_' . $reply['body']->status;
        }
        return $evidence;
    }

    private static function legacyAuditRead(array $reply, string $name, ?string $expectedId): string
    {
        $body = $reply['body'];
        $id = Rebecca::canonicalUserId($body->id ?? null);
        return match (true) {
            self::isAbsence($reply) => 'absent',
            ($reply['errno'] ?? 0) === CURLE_OPERATION_TIMEDOUT => 'timeout',
            !empty($reply['errno']) => 'transport_failed',
            in_array($reply['http_status'], [401, 403], true) => 'denied',
            $reply['http_status'] === 429 => 'rate_limited',
            $reply['http_status'] >= 500 => 'upstream_failed',
            $reply['code'] !== 200 => 'unexpected_response',
            $id === null || ($body->username ?? null) !== $name => 'identity_unverified',
            $expectedId !== null && $id !== $expectedId => 'different_id',
            !in_array($body->status ?? null, ['active', 'disabled', 'expired', 'limited', 'on_hold'], true) => 'status_unverified',
            default => 'identity_visible',
        };
    }

    /**
     * Inspect an existing local owner during CLI maintenance. Nothing is written here.
     * A legacy username lookup locates a candidate only when independent credential evidence exists.
     */
    public function legacyMigrationRecord(string $kind, array $row): array
    {
        $invoice = $kind === self::INVOICE;
        $owner = $row[$invoice ? 'id_invoice' : 'id'];
        $name = $row['username'];
        self::validate($kind, (string) $owner, (string) $name);
        $this->requireLocalAlias($kind, $owner, $name);
        if ($invoice) {
            if (empty($row['id_user']) || !empty($row['source_panel_code'])
                || SubscriptionInvoice::hasOpenTransfer($this->pdo, $owner)
                || SubscriptionInvoice::stagedPending($this->pdo, $row) !== null
                || SubscriptionInvoice::pendingMutation($this->pdo, $row) !== null) {
                throw new InvalidArgumentException('pending_operation');
            }
        } else {
            ManualSubscriptionRename::assertIdle($this->pdo, $owner);
            ManualSubscriptionRename::assertNoManualEffects($this->pdo, $owner);
        }

        $cache = $invoice ? json_decode((string) $row['user_info'], true) : null;
        if ($invoice && !is_array($cache) && self::legacyCredential($row['user_info']) !== null) {
            $cache = ['subscription_url' => $row['user_info']];
        }
        $rawId = $invoice ? ($cache['panel_user_id'] ?? null) : $row['provider_id'];
        $id = Rebecca::canonicalUserId($rawId);
        if (($rawId !== null && $id === null)
            || ($cache['username'] ?? $name) !== $name
            || ($cache['_rebecca_invoice_binding'] ?? $this->binding) !== $this->binding) {
            throw new InvalidArgumentException('historical_identity_conflict');
        }

        $claim = self::query($this->pdo, 'SELECT * FROM ' . self::TABLE . ' WHERE owner_kind=? AND owner_id=?',
            [$kind, $owner])->fetch(PDO::FETCH_ASSOC);
        if ($claim !== false) {
            if ($id === null || $claim['state'] !== 'confirmed' || $claim['provider_id'] !== $id
                || $claim['username'] !== $name || $claim['alias'] !== strtolower($name)
                || $claim['binding'] !== $this->binding || $claim['panel_id'] !== (string) $this->panel['id']) {
                throw new InvalidArgumentException('existing_claim_conflict');
            }
            $this->legacyLiveAccount($id, $name, $invoice);
            return ['state' => 'confirmed', 'id' => $id,
                'proof' => $this->legacyProof($kind, $row, $id, null)];
        }

        $link = $invoice ? ($cache['subscription_url'] ?? null) : $row['link'];
        $credential = self::legacyCredential($link);
        if ($credential === null || isset($cache['_rebecca_invoice_binding'])) {
            throw new InvalidArgumentException('historical_credential_missing');
        }
        $needsCreationProof = $id === null;
        $delivery = null;
        if ($needsCreationProof) {
            $lookup = $this->request('GET', '/api/user/' . rawurlencode($name), timeout: 4);
            if ($invoice && Rebecca::isUsernameReassigned($lookup['code'], $lookup['body'])) {
                $delivery = $this->legacyLinkedDelivery($owner, $name);
                $id = $delivery['provider_id'];
            } else {
                if (($failure = self::legacyReadFailure($lookup)) !== null) {
                    throw new InvalidArgumentException($failure);
                }
                $body = $lookup['body'];
                if (($body->username ?? null) !== $name) {
                    throw new InvalidArgumentException('provider_account_name_mismatch');
                }
                $id = Rebecca::canonicalUserId($body->id ?? null);
                if ($id === null) {
                    throw new InvalidArgumentException('provider_identity_unverified');
                }
            }
        }
        $live = $this->legacyLiveAccount($id, $name, $invoice);
        $created = $live['created_at'] ?? null;
        if ($needsCreationProof) {
            $localTime = (string) $row[$invoice ? 'time_sell' : 'created_at'];
            $remoteTime = is_string($created) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,9})?(?:Z|[+-][0-9]{2}:[0-9]{2})?\z/', $created)
                ? strtotime($created . (preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})\z/', $created) ? '' : ' UTC')) : false;
            if (!preg_match('/\A[1-9][0-9]{8,10}\z/', $localTime) || $remoteTime === false
                || $remoteTime <= 0 || $remoteTime > (int) $localTime + 300) {
                throw new InvalidArgumentException('historical_creation_unverified');
            }
        }
        $remoteLink = Rebecca::rebeccaSubscriptionUrl(['subscription_url' => $live['subscription_urls']['username-key'] ?? null],
            $this->panel['url_panel']);
        $remoteKey = $live['credential_key'] ?? self::legacyCredential($remoteLink);
        $remoteAddress = $live['subadress'] ?? null;
        if ((!is_string($remoteKey) || !hash_equals($credential, $remoteKey))
            && (!is_string($remoteAddress) || !hash_equals($credential, $remoteAddress))) {
            throw new InvalidArgumentException('historical_credential_conflict');
        }
        ManualSubscriptionRename::assertAliasIdle($this->pdo, $this->panel, $name, $id);
        if (self::query($this->pdo, 'SELECT 1 FROM ' . self::TABLE . ' WHERE panel_id=? AND (alias=? OR provider_id=?)',
            [(string) $this->panel['id'], strtolower($name), $id])->fetchColumn() !== false) {
            throw new InvalidArgumentException('existing_claim_conflict');
        }
        return ['state' => 'ready', 'id' => $id, 'proof' => $this->legacyProof($kind, $row, $id, $credential,
            $needsCreationProof ? $created : null, $delivery),
            'cache' => $cache];
    }

    private function legacyLinkedDelivery(string $invoice, string $name): array
    {
        $rows = self::query($this->pdo, "SELECT s.id AS subscription_id,s.provider_id,
            (SELECT d.id FROM admin_manual_sale d WHERE d.subscription_id=s.id AND d.state='delivered'
                ORDER BY d.id LIMIT 1) AS delivery_id
            FROM admin_manual_subscription s
            WHERE s.source_invoice=? AND BINARY s.source_invoice=? AND BINARY s.panel_code=?
                AND BINARY s.panel_name=? AND BINARY s.username=? LIMIT 2",
            [$invoice, $invoice, $this->panel['code_panel'], $this->panel['name_panel'], $name])->fetchAll(PDO::FETCH_ASSOC);
        $row = $rows[0] ?? [];
        $id = Rebecca::canonicalUserId($row['provider_id'] ?? null);
        if (count($rows) !== 1 || $id === null || empty($row['delivery_id'])) {
            throw new InvalidArgumentException('provider_read_failed');
        }
        ManualSubscriptionRename::assertIdle($this->pdo, $row['subscription_id']);
        ManualSubscriptionRename::assertNoManualEffects($this->pdo, $row['subscription_id']);
        return array_replace($row, ['provider_id' => $id]);
    }

    private function legacyLiveAccount(string $id, string $name, bool $invoice): array
    {
        $live = $this->readId($id, $name, timeout: 4, failure: $failure);
        if ($live === null) {
            throw new InvalidArgumentException($failure ?? 'provider_identity_unverified');
        }
        if ($invoice && (!array_key_exists('expire', $live) || !array_key_exists('data_limit', $live)
            || !is_int($live['used_traffic'] ?? null) || $live['used_traffic'] < 0
            || ($live['expire'] !== null && (!is_int($live['expire']) || $live['expire'] < 0))
            || ($live['data_limit'] !== null && (!is_int($live['data_limit']) || $live['data_limit'] < 0)))) {
            throw new InvalidArgumentException('provider_snapshot_incomplete');
        }
        return $live;
    }

    private static function legacyCredential(mixed $link): ?string
    {
        if (!\Faoxima\Services\Delivery\ServiceDelivery::rxValidSubscriptionUrl($link)) {
            return null;
        }
        $path = parse_url($link, PHP_URL_PATH) ?? '';
        // Rebecca permits configurable prefixes and both key-only and username/key URLs.
        // Short keys and generated signed links without matching stable provider evidence remain unverified.
        return preg_match('~/([A-Za-z0-9_-]{16,128})/?\z~D', $path, $parts) ? $parts[1] : null;
    }

    private function legacyProof(string $kind, array $row, string $id, ?string $credential, ?string $created = null,
        ?array $delivery = null): string
    {
        $owner = $kind === self::INVOICE
            ? [$row['id_invoice'], $row['id_user'], $row['Status'], $row['time_sell']] : [$row['id'], $row['created_at']];
        $evidence = [$this->binding, $kind, $owner, $row['username'], $id, $credential, $created];
        if ($delivery !== null) {
            $evidence[] = $delivery;
        }
        return hash_hmac('sha256', serialize($evidence), $this->panel['api_key']);
    }

    /** CLI only, inside the batch transaction after a fresh reviewed observation and a writer pause. */
    public function migrateLegacyRecord(string $kind, array $row, array $record): void
    {
        if (PHP_SAPI !== 'cli' || !$this->pdo->inTransaction() || $record['state'] !== 'ready') {
            throw new RuntimeException('rebecca_migration_transaction_required');
        }
        $invoice = $kind === self::INVOICE;
        $owner = $row[$invoice ? 'id_invoice' : 'id'];
        $name = $row['username'];
        $id = $record['id'];
        $now = time();
        self::query($this->pdo, 'INSERT INTO ' . self::TABLE . ' (owner_kind,owner_id,panel_id,binding,alias,username,
            provider_id,state,created_at,updated_at) VALUES (?,?,?,?,?,?,?,\'confirmed\',?,?)',
            [$kind, $owner, (string) $this->panel['id'], $this->binding, strtolower($name), $name, $id, $now, $now]);
        if ($invoice) {
            $cache = $record['cache'];
            $cache['panel_user_id'] = $id;
            $cache['_rebecca_invoice_binding'] = $this->binding;
            $encoded = json_encode($cache, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($encoded) > 65535 || self::query($this->pdo, 'UPDATE invoice SET user_info=? WHERE BINARY id_invoice=?
                AND BINARY id_user=? AND BINARY username=? AND BINARY Service_location=? AND BINARY Status=?
                AND BINARY user_info <=> ?', [$encoded, $owner, $row['id_user'], $name, $this->panel['name_panel'],
                $row['Status'], $row['user_info']])->rowCount() !== 1) {
                throw new RuntimeException('rebecca_migration_invoice_changed');
            }
            $this->invoiceEvidence($row);
        } else {
            if ($row['provider_id'] === null && self::query($this->pdo, 'UPDATE admin_manual_subscription SET provider_id=?
                WHERE BINARY id=? AND BINARY panel_code=? AND BINARY panel_name=? AND BINARY username=?
                AND source_invoice IS NULL AND provider_id IS NULL AND BINARY link <=> ?',
                [$id, $owner, $this->panel['code_panel'], $this->panel['name_panel'], $name, $row['link']])->rowCount() !== 1) {
                throw new RuntimeException('rebecca_migration_manual_changed');
            }
            $this->manualEvidence(array_replace($row, ['provider_id' => $id]));
        }
    }

    public function renewalUser(array $owner): array
    {
        $account = $this->requireConfirmed(...$owner);
        $account['panel_user_id'] = $owner[3];
        $account['subscription_url'] = Rebecca::rebeccaSubscriptionUrl($account, $this->panel['url_panel']);
        return $account;
    }

    public function updateOwner(array $owner, string $lease, array $changes): array
    {
        $this->requireWriterLease($owner, $lease);
        return Rebecca::rebeccaUpdateUserById($this->panel['name_panel'], $owner[3], $owner[2], $changes, $this->panel);
    }

    public function resetOwner(array $owner, string $lease): array
    {
        $this->requireWriterLease($owner, $lease);
        return Rebecca::rebeccaResetUsageById($this->panel['name_panel'], $owner[3], $owner[2], $this->panel);
    }

    private function requireWriterLease(array $owner, string $lease): void
    {
        [$kind, $localId, $name, $providerId] = $owner;
        self::validate($kind, $localId, $name);
        $claim = $this->find($kind, $localId, $name);
        $current = self::forPanel($this->pdo, $this->panel);
        if ($current === null || $current->binding !== $this->binding || $current->panel['api_key'] !== $this->panel['api_key']
            || ($claim['provider_id'] ?? null) !== $providerId || ($claim['state'] ?? null) !== 'confirmed'
            || !ReservationStore::lockOwned($this->pdo, ReservationStore::serviceKey($localId, '', ''), $lease, self::REMAINING_SECONDS)) {
            throw new InvalidArgumentException('rebecca_claim_unverified');
        }
        $this->requireLocalAlias($kind, $localId, $name);
    }

    /** Reserve within the same local transaction as the invoice funding or manual intent. */
    public function reserve(string $kind, string $owner, string $name): void
    {
        self::validate($kind, $owner, $name);
        ManualSubscriptionRename::assertAliasIdle($this->pdo, $this->panel, $name);
        $this->requireLocalAlias($kind, $owner, $name);
        $now = time();
        self::query($this->pdo, 'INSERT INTO ' . self::TABLE . ' (owner_kind,owner_id,panel_id,binding,alias,username,state,created_at,updated_at)
            VALUES (?,?,?,?,?,?,\'reserved\',?,?) ON DUPLICATE KEY UPDATE owner_id=owner_id',
            [$kind, $owner, (string) $this->panel['id'], $this->binding, strtolower($name), $name, $now, $now]);
        $row = $this->find($kind, $owner, $name);
        if ($row === null || $row['state'] !== 'reserved') {
            throw new InvalidArgumentException('rebecca_claim_conflict');
        }
    }

    public function assertAliasAvailable(string $kind, string $owner, string $newName): void
    {
        self::validate($kind, $owner, $newName);
        if (self::query($this->pdo, 'SELECT 1 FROM ' . self::TABLE . ' WHERE panel_id=? AND alias=? AND NOT (owner_kind=? AND owner_id=?)',
            [(string) $this->panel['id'], strtolower($newName), $kind, $owner])->fetchColumn() !== false) {
            throw new InvalidArgumentException('rebecca_claim_conflict');
        }
    }

    /** Verify an existing local owner by canonical ID, then an authenticated read on the exact binding. */
    public function requireConfirmed(string $kind, string $owner, string $name, string $id): array
    {
        self::validate($kind, $owner, $name);
        $row = $this->find($kind, $owner, $name);
        if ($row === null || $row['state'] !== 'confirmed' || $row['provider_id'] !== $id || ($data = $this->readId($id, $name)) === null) {
            throw new InvalidArgumentException('rebecca_claim_unverified');
        }
        return $data;
    }

    public function projectRename(string $owner, string $oldName, string $newName, string $id): void
    {
        if (!$this->pdo->inTransaction() || ($this->find(self::MANUAL, $owner, $oldName)['provider_id'] ?? null) !== $id
            || self::query($this->pdo, 'UPDATE ' . self::TABLE . ' SET alias=?,username=?,updated_at=?
                WHERE owner_kind=\'manual\' AND owner_id=? AND binding=? AND username=? AND provider_id=? AND state=\'confirmed\'',
                [strtolower($newName), $newName, time(), $owner, $this->binding, $oldName, $id])->rowCount() !== 1) {
            throw new RuntimeException('rebecca_claim_projection_conflict');
        }
    }

    /** A replay can only check whether the original ID is absent. */
    public function startRemoval(string $kind, string $owner, string $name, string $id): bool
    {
        if ($this->pdo->inTransaction() || (int) self::query($this->pdo, 'SELECT @@autocommit')->fetchColumn() !== 1) {
            throw new RuntimeException('rebecca_claim_runtime_unavailable');
        }
        $row = $this->find($kind, $owner, $name);
        if (($row['provider_id'] ?? null) === $id && in_array($row['state'], ['retiring','retired'], true)) {
            return false;
        }
        $this->requireConfirmed($kind, $owner, $name, $id);
        $changed = self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state='retiring',updated_at=?
            WHERE owner_kind=? AND owner_id=? AND binding=? AND username=? AND provider_id=? AND state='confirmed'",
            [time(), $kind, $owner, $this->binding, $name, $id])->rowCount() === 1;
        if ($changed) {
            $this->request('DELETE', '/api/users/by-id/' . $id);
        }
        return $changed;
    }

    /** Keep the provider ID and alias reserved after retirement. */
    public function confirmRemoval(string $kind, string $owner, string $name, string $id): bool
    {
        $row = $this->find($kind, $owner, $name);
        if (($row['provider_id'] ?? null) !== $id || !in_array($row['state'], ['retiring','retired'], true)
            || !self::isAbsence($this->request('GET', '/api/users/by-id/' . $id))) {
            return false;
        }
        self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state='retired',updated_at=?
            WHERE owner_kind=? AND owner_id=? AND binding=? AND username=? AND provider_id=? AND state='retiring'",
            [time(), $kind, $owner, $this->binding, $name, $id]);
        return true;
    }

    /**
     * A creation can recover only an ID obtained from the typed create response.
     * A crash before that evidence was persisted leaves the alias in review.
     */
    public function provision(string $kind, string $owner, string $name, array $product, array $payload, bool $readOnly = false): ?array
    {
        self::validate($kind, $owner, $name);
        if ($this->pdo->inTransaction() || Db::getDatabaseConnection() !== $this->pdo || ($GLOBALS['pdo'] ?? null) !== $this->pdo
            || (int) self::query($this->pdo, 'SELECT @@autocommit')->fetchColumn() !== 1) {
            throw new RuntimeException('rebecca_claim_runtime_unavailable');
        }
        $panelLock = PanelLimits::panel_limit_lock_acquire($this->panel['name_panel']);
        if ($panelLock === null) {
            return null;
        }
        $key = ReservationStore::serviceKey($owner, '', '');
        $lease = bin2hex(random_bytes(16));
        $locked = false;
        try {
            $locked = ReservationStore::lockAcquireExisting($this->pdo, $key, $lease, self::LEASE_SECONDS);
            $current = $locked ? self::forPanel($this->pdo, $this->panel) : null;
            if ($current === null || $current->binding !== $this->binding || $current->panel['api_key'] !== $this->panel['api_key']) {
                return null;
            }
            $row = $this->find($kind, $owner, $name);
            if ($row === null || $row['state'] === 'retired') {
                return null;
            }
            ManualSubscriptionRename::assertAliasIdle($this->pdo, $this->panel, $name, $row['provider_id']);
            $this->requireLocalAlias($kind, $owner, $name);
            if (!$readOnly && $row['state'] === 'reserved') {
                $request = $this->createPayload($name, $product, $payload);
                $alias = $this->request('GET', '/api/user/' . rawurlencode($name));
                if ($request === null || !self::isAbsence($alias)
                    || !ReservationStore::lockOwned($this->pdo, $key, $lease, self::REMAINING_SECONDS)) {
                    $this->reviewReserved($kind, $owner);
                    return null;
                }
                $expected = array_intersect_key($request, array_flip(['data_limit','expire','status','on_hold_expire_duration']));
                $now = time();
                if (self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state='attempted',expected=?,attempted_at=?,updated_at=?
                    WHERE owner_kind=? AND owner_id=? AND binding=? AND state='reserved'",
                    [json_encode($expected, JSON_THROW_ON_ERROR), $now, $now, $kind, $owner, $this->binding])->rowCount() !== 1) {
                    return null;
                }
                $ack = $this->request('POST', '/api/v2/users', $request);
                $id = ($ack['code'] === 201 && ($ack['body']->username ?? null) === $name)
                    ? Rebecca::canonicalUserId($ack['body']->id ?? null) : null;
                if ($id === null) {
                    $state = self::isCreateRejected($ack) ? 'rejected' : 'review';
                    self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state=?,updated_at=?
                        WHERE owner_kind=? AND owner_id=? AND binding=? AND state='attempted'", [$state, time(), $kind, $owner, $this->binding]);
                    return $state === 'rejected' ? ['status' => 'Unsuccessful', 'no_mutation' => true, 'msg' => 'Rebecca rejected the creation request'] : null;
                }
                self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state='observed',provider_id=?,updated_at=?
                    WHERE owner_kind=? AND owner_id=? AND binding=? AND state='attempted'",
                    [$id, time(), $kind, $owner, $this->binding]);
                $row = $this->find($kind, $owner, $name);
            }

            $id = $row['provider_id'] ?? null;
            if (!is_string($id) || !in_array($row['state'], ['observed','confirmed'], true) || !ReservationStore::lockOwned($this->pdo, $key, $lease, 35)) {
                return null;
            }
            $data = $this->readId($id, $name);
            $expected = json_decode((string) $row['expected'], true);
            $current = self::forPanel($this->pdo, $this->panel);
            if ($data === null || !is_array($expected) || !$this->matchesTerms($data, $expected) || $current === null
                || $current->binding !== $this->binding || $current->panel['api_key'] !== $this->panel['api_key']) {
                return null;
            }
            if ($row['state'] === 'observed' && self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state='confirmed',updated_at=?
                WHERE owner_kind=? AND owner_id=? AND binding=? AND provider_id=? AND state='observed'",
                [time(), $kind, $owner, $this->binding, $id])->rowCount() !== 1) {
                return null;
            }
            return $this->delivery($data, $id, $kind, $owner);
        } finally {
            if ($locked) {
                ReservationStore::lockRelease($this->pdo, $key, $lease);
            }
            PanelLimits::panel_limit_lock_release($panelLock);
        }
    }

    private function reviewReserved(string $kind, string $owner): void
    {
        self::query($this->pdo, 'UPDATE ' . self::TABLE . " SET state='review',updated_at=?
            WHERE owner_kind=? AND owner_id=? AND binding=? AND state='reserved'", [time(), $kind, $owner, $this->binding]);
    }

    private function requireLocalAlias(string $kind, string $owner, string $name): void
    {
        $invoice = self::query($this->pdo, 'SELECT id_invoice,username,Service_location FROM invoice
            WHERE Service_location=? AND username=? LIMIT 2', [$this->panel['name_panel'], $name])->fetchAll(PDO::FETCH_ASSOC);
        $ledger = self::query($this->pdo, 'SELECT id,username,panel_code,panel_name,source_invoice FROM admin_manual_subscription
            WHERE (panel_code=? OR panel_name=?) AND username=? LIMIT 2', [$this->panel['code_panel'], $this->panel['name_panel'], $name])
            ->fetchAll(PDO::FETCH_ASSOC);
        if ($kind === self::INVOICE) {
            if (count($invoice) !== 1 || $invoice[0]['id_invoice'] !== $owner || $invoice[0]['username'] !== $name
                || $invoice[0]['Service_location'] !== $this->panel['name_panel']
                || count($ledger) > 1 || ($ledger !== [] && ($ledger[0]['source_invoice'] !== $owner
                    || $ledger[0]['panel_code'] !== $this->panel['code_panel'] || $ledger[0]['panel_name'] !== $this->panel['name_panel']
                    || $ledger[0]['username'] !== $name))) {
                throw new InvalidArgumentException('rebecca_claim_local_conflict');
            }
        } elseif ($invoice !== [] || count($ledger) !== 1 ||
            $ledger[0]['id'] !== $owner || $ledger[0]['source_invoice'] !== null || $ledger[0]['username'] !== $name
            || $ledger[0]['panel_code'] !== $this->panel['code_panel'] || $ledger[0]['panel_name'] !== $this->panel['name_panel']
        ) {
            throw new InvalidArgumentException('rebecca_claim_local_conflict');
        }
    }

    private function find(string $kind, string $owner, string $name): ?array
    {
        $row = self::query($this->pdo, 'SELECT * FROM ' . self::TABLE . ' WHERE owner_kind=? AND owner_id=?', [$kind, $owner])
            ->fetch(PDO::FETCH_ASSOC);
        return $row !== false && $row['panel_id'] === (string) $this->panel['id'] && $row['binding'] === $this->binding
            && $row['username'] === $name && $row['alias'] === strtolower($name) ? $row : null;
    }

    private function createPayload(string $name, array $product, array $payload): ?array
    {
        $service = ($product['inbounds'] ?? null) ?: ($this->panel['rebecca_service_id'] ?? null);
        $service = Rebecca::canonicalUserId(is_string($service) ? trim($service) : $service);
        if ($service === null) {
            $response = $this->request('GET', '/api/v2/services');
            $rows = $response['body']->services ?? $response['body']->items ?? $response['body'];
            $service = $response['code'] === 200 && is_array($rows) ? Rebecca::canonicalUserId($rows[0]->id ?? null) : null;
        }
        $limit = $payload['data_limit'] ?? null;
        $expire = $payload['expire'] ?? null;
        if ($service === null || !is_int($limit) || $limit < 0 || !is_int($expire) || $expire < 0) {
            return null;
        }
        $request = ['username' => $name, 'data_limit' => $limit, 'service_id' => (int) $service,
            'note' => $payload['from_id'] . ' | ' . $payload['username'] . ' | ' . $payload['type'],
            'ip_limit' => max(0, (int) ($payload['ip_limit'] ?? $product['ip_limit'] ?? 0))];
        $holdEnabled = ($product['code_product'] ?? '') === 'usertest'
            ? ($this->panel['on_hold_test'] ?? '0') !== '0'
            : ($this->panel['conecton'] ?? '') === 'onconecton';
        $now = time();
        $onHold = $holdEnabled && ($payload['type'] ?? '') !== 'relocation' && $expire > $now;
        return $request + ($onHold ? ['status' => 'on_hold', 'on_hold_expire_duration' => $expire - $now]
            : ['expire' => Rebecca::rebeccaNormalizeExpire($expire)]);
    }

    private function matchesTerms(array $data, array $requested): bool
    {
        foreach ($requested as $field => $value) {
            $expected = $field === 'data_limit' && $value === 0 ? null : $value;
            if (!array_key_exists($field, $data) || $data[$field] !== $expected) {
                return false;
            }
        }
        return true;
    }

    private function delivery(array $data, string $id, string $kind, string $owner): array
    {
        $link = Rebecca::rebeccaSubscriptionUrl($data, $this->panel['url_panel']);
        $links = array_values(array_filter(is_array($data['links'] ?? null) ? $data['links'] : [],
            static fn ($value): bool => is_string($value) && trim($value) !== ''));
        if ($links === [] && $link !== '') {
            $links[] = $link;
        }
        if ($kind === self::INVOICE && ($this->panel['subvip'] ?? '') === 'onsubvip' && !empty($GLOBALS['domainhosts'])) {
            $link = 'https://' . $GLOBALS['domainhosts'] . '/sub/' . $owner;
        }
        $remote = ['status' => 'successful', 'username' => $data['username'], 'panel_user_id' => $id,
            'subscription_url' => $link, 'configs' => $links];
        if ($kind === self::MANUAL) {
            $remote['provider_state'] = array_intersect_key($data, array_flip(['status','data_limit','used_traffic','expire','on_hold_expire_duration']));
        }
        return $remote;
    }

    private function readId(string $id, string $name, ?int $timeout = null, ?string &$failure = null): ?array
    {
        if (Rebecca::canonicalUserId($id) !== $id) {
            return null;
        }
        $response = $this->request('GET', '/api/users/by-id/' . $id, timeout: $timeout);
        $body = $response['body'];
        $failure = self::legacyReadFailure($response) ?? match (true) {
            Rebecca::canonicalUserId($body->id ?? null) !== $id => 'provider_account_id_mismatch',
            ($body->username ?? null) !== $name => 'provider_account_name_mismatch',
            !in_array($body->status ?? null, ['active','disabled','expired','limited','on_hold'], true) => 'provider_account_status_unverified',
            default => null,
        };
        if ($failure !== null) {
            return null;
        }
        return json_decode($response['json'], true);
    }

    private static function legacyReadFailure(array $reply): ?string
    {
        return match (true) {
            $reply['code'] === 200 => null,
            self::isAbsence($reply) => 'provider_account_not_found',
            in_array($reply['code'], [401, 403], true) => 'provider_read_denied',
            default => 'provider_read_failed',
        };
    }

    private function request(string $method, string $path, ?array $payload = null, ?int $timeout = null): array
    {
        $reply = Rebecca::rebeccaApiRequest(['status' => true, 'panel' => $this->panel, 'api_key' => $this->panel['api_key']],
            $method, $path, $payload, redactUrl: true, timeout: $timeout ?? PanelHttp::faoxima_panel_timeout());
        $json = empty($reply['error']) && empty($reply['errno']) && is_string($reply['body'] ?? null) ? $reply['body'] : '';
        return ['code' => $json !== '' ? $reply['status'] : null, 'body' => json_decode($json), 'json' => $json,
            'errno' => $reply['errno'] ?? 0, 'http_status' => (int) ($reply['status'] ?? 0)];
    }

    private static function isAbsence(array $reply): bool
    {
        return $reply['code'] === 404 && $reply['body'] instanceof stdClass
            && get_object_vars($reply['body']) === ['detail' => 'User not found'];
    }

    private static function isCreateRejected(array $reply): bool
    {
        return $reply['body'] instanceof stdClass && match ($reply['code']) {
            400 => get_object_vars($reply['body']) === ['detail' => 'invalid request body'],
            401 => get_object_vars($reply['body']) === ['detail' => 'missing admin context'],
            403 => get_object_vars($reply['body']) === ['detail' => "You're not allowed"],
            default => false,
        };
    }

    private static function validate(string $kind, string $owner, string $name): void
    {
        if (!in_array($kind, [self::INVOICE,self::MANUAL], true) || !preg_match('/\A[\x21-\x7e]{1,200}\z/', $owner)
            || ($kind === self::MANUAL && !preg_match('/\A[a-f0-9]{16}\z/', $owner))
            || !preg_match('/\A[a-zA-Z0-9._@-]{3,32}\z/', $name)) {
            throw new InvalidArgumentException('rebecca_claim_invalid_intent');
        }
    }

    private static function query(PDO $pdo, string $sql, array $params = []): PDOStatement
    {
        $query = $pdo->prepare($sql);
        if ($query === false || !$query->execute($params)) {
            throw new RuntimeException('rebecca_claim_database_error');
        }
        return $query;
    }
}
