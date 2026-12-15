<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\PanelHttp;
use Faoxima\Services\Panels\PanelLimits;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

final class ManualSubscriptionRename
{
    private const TABLE = 'admin_manual_subscription_rename';
    private const PENDING = "state IN ('attempted','review')";
    private const BUSY_MESSAGE = 'ابتدا وضعیت تغییر نام این اشتراک را تعیین تکلیف کنید.';
    private const LOCK_SECONDS = 300;
    private const MAX_HTTP_SECONDS = 30;
    private const MIN_WRITE_LEASE_SECONDS = 120;
    private const REFERENCE_LIMIT = 2000;
    private const CONTRACTS = ['9a12b9fa143fb753ca1a2fb15c32606c396c2c9f', '8e9113affbfe1768a917c2371812b455727c08b1'];

    /** Explicit maintenance entry point. The page never calls this method. */
    public static function install(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('rename_schema_requires_no_transaction');
        }
        if ($pdo->exec("CREATE TABLE IF NOT EXISTS " . self::TABLE . " (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            panel_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            panel_code VARCHAR(64) NOT NULL,
            panel_name VARCHAR(300) NOT NULL,
            binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            provider_id VARCHAR(19) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            old_name VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            new_name VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            state ENUM('attempted','review','rejected','confirmed') NOT NULL,
            outcome VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            updated_by VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            updated_at BIGINT UNSIGNED NOT NULL,
            KEY idx_amsr_subscription (subscription_id,state,created_at),
            KEY idx_amsr_panel (panel_id,state)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci") === false || !self::available($pdo)) {
            throw new RuntimeException('rename_schema_unavailable');
        }
    }

    /** Absent is optional. A present incompatible table is an error. */
    public static function available(PDO $pdo): bool
    {
        $columns = self::query($pdo, 'SELECT c.COLUMN_NAME, c.DATA_TYPE, c.CHARACTER_MAXIMUM_LENGTH, c.COLLATION_NAME,
            c.IS_NULLABLE, c.COLUMN_KEY, c.COLUMN_TYPE, t.ENGINE FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME=?', [self::TABLE])->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        if ($columns === []) {
            // A temporary table or view with the same name must not count as absent.
            try {
                self::query($pdo, 'SELECT 1 FROM ' . self::TABLE . ' LIMIT 0');
            } catch (\PDOException $error) {
                if (($error->errorInfo[0] ?? null) === '42S02' && (int) ($error->errorInfo[1] ?? 0) === 1146) {
                    return false;
                }
                throw $error;
            }
            throw new RuntimeException('rename_schema_incompatible');
        }
        $expected = [
            'id' => ['char', 32, 'ascii_bin'], 'subscription_id' => ['char', 16, 'ascii_bin'],
            'actor_id' => ['varchar', 32, 'ascii_bin'], 'panel_id' => ['varchar', 20, 'ascii_bin'],
            'panel_code' => ['varchar', 64, 'utf8mb4_unicode_ci'], 'panel_name' => ['varchar', 300, 'utf8mb4_unicode_ci'],
            'binding' => ['char', 64, 'ascii_bin'], 'provider_id' => ['varchar', 19, 'ascii_bin'],
            'old_name' => ['varchar', 32, 'ascii_bin'], 'new_name' => ['varchar', 32, 'ascii_bin'],
            'state' => ['enum', 9, 'utf8mb4_unicode_ci'], 'outcome' => ['varchar', 32, 'ascii_bin'],
            'updated_by' => ['varchar', 32, 'ascii_bin'],
            'created_at' => ['bigint', 0, null], 'updated_at' => ['bigint', 0, null],
        ];
        foreach ($expected as $name => $definition) {
            $column = $columns[$name] ?? [];
            if ([$column['DATA_TYPE'] ?? null, (int) ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 0), $column['COLLATION_NAME'] ?? null] !== $definition
                || ($column['ENGINE'] ?? null) !== 'InnoDB' || ($column['IS_NULLABLE'] ?? null) !== 'NO'
                || (($column['COLUMN_KEY'] === 'PRI') !== ($name === 'id'))) {
                throw new RuntimeException('rename_schema_incompatible');
            }
        }
        if (count($columns) !== count($expected) || $columns['state']['COLUMN_TYPE'] !== "enum('attempted','review','rejected','confirmed')"
            || !str_ends_with($columns['created_at']['COLUMN_TYPE'], ' unsigned') || !str_ends_with($columns['updated_at']['COLUMN_TYPE'], ' unsigned')) {
            throw new RuntimeException('rename_schema_incompatible');
        }
        return true;
    }

    public static function assertIdle(PDO $pdo, string $subscription): void
    {
        if (self::available($pdo)) {
            self::requireNoRows($pdo, 'SELECT 1 FROM ' . self::TABLE . ' WHERE subscription_id=? AND ' . self::PENDING . ' LIMIT 1',
                [$subscription], self::BUSY_MESSAGE);
        }
    }

    /** Existing manual writers call this under the subscription's service lease. */
    public static function assertNoManualEffects(PDO $pdo, string $subscription, string $ownedOrder = '', string $ownedRenewal = ''): void
    {
        self::requireNoRows($pdo, "SELECT 1 FROM admin_manual_sale WHERE subscription_id=? AND BINARY id<>?
            AND state IN ('provisioning','review') LIMIT 1", [$subscription, $ownedOrder]);
        self::requireNoRows($pdo, "SELECT 1 FROM renewal_operation WHERE service_key=? AND BINARY op_id<>?
            AND (state IN ('applying','uncertain','reconciling','manual_review') OR (state='verified' AND finalize_state='pending')) LIMIT 1",
            [ReservationStore::serviceKey($subscription, '', ''), $ownedRenewal]);
    }

    /** Existing panel-lock holders use this before matching or creating a local subscription. */
    public static function assertAliasIdle(PDO $pdo, array $panel, string $username, ?string $providerId = null): void
    {
        if ($panel['type'] === 'rebecca' && self::available($pdo)) {
            self::requireNoRows($pdo, 'SELECT 1 FROM ' . self::TABLE . ' WHERE (panel_id=? OR panel_code=? OR panel_name=?) AND ' . self::PENDING
                . ' AND (LOWER(old_name)=LOWER(?) OR LOWER(new_name)=LOWER(?) OR provider_id=?) LIMIT 1',
                [(string) $panel['id'], $panel['code_panel'], $panel['name_panel'], $username, $username, $providerId], self::BUSY_MESSAGE);
        }
    }

    /** Server-side evidence must be scoped to the exact binding and credential. */
    public static function attestationKey(array $panel): string
    {
        return hash('sha256', self::binding($panel) . "\0" . (string) $panel['api_key']);
    }

    public static function validName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[a-zA-Z0-9._@-]{3,32}\z/', $name) === 1;
    }

    public static function workspace(PDO $pdo, string $subscription): array
    {
        self::requireSchema($pdo);
        [$sub, $panel] = self::target($pdo, $subscription);
        self::requireCapability($pdo, $panel);
        $operation = self::query($pdo, 'SELECT id,old_name,new_name,state FROM ' . self::TABLE . ' WHERE subscription_id=?
            ORDER BY ' . self::PENDING . ' DESC, created_at DESC, id DESC LIMIT 1', [$subscription])->fetch(PDO::FETCH_ASSOC);
        return ['username' => $sub['username'], 'operation' => $operation ?: null];
    }

    /** Build the immutable intent on the server after checking the exact local and remote identity. */
    public static function preview(PDO $pdo, string $subscription, string $actor, string $newName): array
    {
        self::requireSchema($pdo);
        [$sub, $panel] = self::target($pdo, $subscription);
        $intent = [
            'id' => bin2hex(random_bytes(16)), 'subscription_id' => $subscription, 'actor_id' => $actor,
            'panel_id' => (string) $panel['id'], 'panel_code' => $panel['code_panel'], 'panel_name' => $panel['name_panel'],
            'binding' => self::binding($panel), 'provider_id' => $sub['provider_id'], 'old_name' => $sub['username'], 'new_name' => $newName,
        ];
        self::validate($intent);
        self::assertIdle($pdo, $subscription);
        self::requireCleanReferences($pdo, $sub, $panel, $intent);
        self::requireCapability($pdo, $panel);
        $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
        $identity?->assertAliasAvailable(RebeccaAccountClaims::MANUAL, $subscription, $newName);
        $identity?->requireConfirmed(RebeccaAccountClaims::MANUAL, $subscription, $sub['username'], $sub['provider_id']);
        if (self::observe($panel, $intent['provider_id'], $intent['old_name']) === null) {
            throw new InvalidArgumentException('rename_account_unverified');
        }
        return $intent;
    }

    public static function apply(PDO $pdo, array $intent): string
    {
        self::validate($intent);
        self::requireSchema($pdo);
        self::requireRuntime($pdo);
        $state = self::replayState($pdo, $intent);
        if ($state === 'confirmed' || $state === 'rejected') {
            return $state;
        }
        return self::underLocks($pdo, $intent, static function (string $serviceKey, string $owner) use ($pdo, $intent): string {
            $state = self::replayState($pdo, $intent);
            if ($state !== null) {
                return $state;
            }
            [$sub, $panel] = self::exactTarget($pdo, $intent);
            self::assertIdle($pdo, $sub['id']);
            self::requireCleanReferences($pdo, $sub, $panel, $intent);
            self::requireCapability($pdo, $panel);
            $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
            $identity?->assertAliasAvailable(RebeccaAccountClaims::MANUAL, $sub['id'], $intent['new_name']);
            $identity?->requireConfirmed(RebeccaAccountClaims::MANUAL, $sub['id'], $intent['old_name'], $intent['provider_id']);
            if (self::observe($panel, $intent['provider_id'], $intent['old_name']) === null) {
                throw new InvalidArgumentException('rename_account_unverified');
            }
            self::requireLease($pdo, $serviceKey, $owner);
            // This is an autocommit write. A crash or failure beyond this point may never resend.
            $now = time();
            self::query($pdo, 'INSERT INTO ' . self::TABLE . ' (id,subscription_id,actor_id,panel_id,panel_code,panel_name,
                binding,provider_id,old_name,new_name,state,outcome,updated_by,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,\'attempted\',?,?,?,?)',
                [...array_values($intent), $identity === null ? 'pending' : 'staged_pending', $intent['actor_id'], $now, $now]);
            return self::verifyOrWrite($pdo, $intent, $intent['actor_id'], $serviceKey, $owner, true);
        });
    }

    private static function replayState(PDO $pdo, array $intent): ?string
    {
        $prior = self::operation($pdo, $intent['id']);
        if ($prior !== null && array_intersect_key($prior, $intent) !== $intent) {
            throw new InvalidArgumentException('rename_intent_conflict');
        }
        return $prior['state'] ?? null;
    }

    /** Recovery makes authenticated reads only. A matching observed postcondition can update the local ledger. */
    public static function recover(PDO $pdo, string $subscription, string $id, string $actor): string
    {
        self::requireSchema($pdo);
        if (!ManualSales::validId($subscription) || !preg_match('/\A[a-f0-9]{32}\z/', $id) || !self::validActor($actor)) {
            throw new InvalidArgumentException('rename_invalid_operation');
        }
        self::requireRuntime($pdo);
        $intent = self::operation($pdo, $id);
        if ($intent === null || $intent['subscription_id'] !== $subscription) {
            throw new InvalidArgumentException('rename_invalid_operation');
        }
        if (!in_array($intent['state'], ['attempted', 'review'], true)) {
            return $intent['state'];
        }
        return self::underLocks($pdo, $intent, static function (string $serviceKey, string $owner) use ($pdo, $intent, $actor): string {
            $row = self::operation($pdo, $intent['id']);
            if ($row === null) {
                throw new InvalidArgumentException('rename_invalid_operation');
            }
            return in_array($row['state'], ['attempted', 'review'], true)
                ? self::verifyOrWrite($pdo, $intent, $actor, $serviceKey, $owner, false) : $row['state'];
        });
    }

    private static function verifyOrWrite(PDO $pdo, array $intent, string $actor, string $serviceKey, string $owner, bool $write): string
    {
        $staged = str_starts_with(self::operation($pdo, $intent['id'])['outcome'] ?? '', 'staged_');
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('rename_transaction_unavailable');
        }
        try {
            [$sub, $panel] = self::exactTarget($pdo, $intent, lock: true);
            self::requireCleanReferences($pdo, $sub, $panel, $intent);
            self::requireCapability($pdo, $panel);
            $identity = RebeccaAccountClaims::forPanel($pdo, $panel);
            if ($staged && $identity === null) {
                throw new RuntimeException('rename_claim_schema_withdrawn');
            }
            $identity?->manualOwner($sub);
            $identity?->assertAliasAvailable(RebeccaAccountClaims::MANUAL, $sub['id'], $intent['new_name']);
            self::requireLease($pdo, $serviceKey, $owner);
            $result = $write ? Rebecca::rebeccaRenameUserById($panel['name_panel'], $intent['provider_id'], $intent['old_name'], $intent['new_name'])
                : ['account' => self::observe($panel, $intent['provider_id'], $intent['new_name'])];
            $account = $result['account'];
            if (($result['state'] ?? null) === 'rejected' && in_array($result['reason'], ['invalid_request', 'permission_denied', 'account_absent', 'username_conflict'], true)) {
                $state = 'rejected';
                self::finish($pdo, $intent['id'], $actor, $state, $result['reason']);
            } elseif ($account !== null && $account['id'] === $intent['provider_id'] && $account['username'] === $intent['new_name']) {
                $identity?->projectRename($sub['id'], $intent['old_name'], $intent['new_name'], $intent['provider_id']);
                $link = ManualSales::remoteLink($account);
                $changed = self::query($pdo, 'UPDATE admin_manual_subscription SET username=?, link=?, link_hash=?, identity_hash=?
                    WHERE id=? AND BINARY username=? AND source_invoice IS NULL AND BINARY provider_id=?
                    AND BINARY panel_code=? AND BINARY panel_name=?', [
                    $intent['new_name'], $link, ManualSales::linkHash($link), self::identity($intent['provider_id']),
                    $sub['id'], $intent['old_name'], $intent['provider_id'], $panel['code_panel'], $panel['name_panel'],
                ])->rowCount();
                if ($changed !== 1) {
                    throw new RuntimeException('rename_projection_conflict');
                }
                $state = 'confirmed';
                self::finish($pdo, $intent['id'], $actor, $state, $write ? 'observed' : 'recovered');
            } else {
                $state = 'review';
                self::finish($pdo, $intent['id'], $actor, $state, $staged ? 'staged_unverified' : 'unverified');
            }
            if (!$pdo->commit()) {
                throw new RuntimeException('rename_commit_unverified');
            }
            return $state;
        } catch (Throwable) {
            // Attempted remains a durable unresolved state if the connection itself has failed.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            self::finish($pdo, $intent['id'], $actor, 'review', $staged ? 'staged_verification_failed' : 'verification_failed');
            return 'review';
        }
    }

    private static function finish(PDO $pdo, string $id, string $actor, string $state, string $outcome): void
    {
        $changed = self::query($pdo, 'UPDATE ' . self::TABLE . ' SET state=?, outcome=?, updated_by=?, updated_at=? WHERE id=? AND ' . self::PENDING,
            [$state, $outcome, $actor, time(), $id])->rowCount();
        // A repeat observation within the same second can leave a review row byte-identical.
        if ($changed !== 1 && ($state !== 'review' || (self::operation($pdo, $id)['state'] ?? null) !== 'review')) {
            throw new RuntimeException('rename_outcome_conflict');
        }
    }

    private static function requireRuntime(PDO $pdo): void
    {
        if ($pdo->inTransaction() || (int) self::query($pdo, 'SELECT @@autocommit')->fetchColumn() !== 1 || Db::getDatabaseConnection() !== $pdo
            || ($GLOBALS['pdo'] ?? null) !== $pdo) {
            throw new RuntimeException('rename_runtime_unavailable');
        }
    }

    private static function underLocks(PDO $pdo, array $intent, callable $work): string
    {
        $panelLock = PanelLimits::panel_limit_lock_acquire($intent['panel_name']);
        if ($panelLock === null) {
            throw new InvalidArgumentException('rename_busy');
        }
        $serviceKey = ReservationStore::serviceKey($intent['subscription_id'], '', '');
        $owner = bin2hex(random_bytes(16));
        $acquired = false;
        try {
            $acquired = ReservationStore::lockAcquireExisting($pdo, $serviceKey, $owner, self::LOCK_SECONDS);
            if (!$acquired) {
                throw new InvalidArgumentException('rename_busy');
            }
            return $work($serviceKey, $owner);
        } finally {
            if ($acquired) {
                ReservationStore::lockRelease($pdo, $serviceKey, $owner);
            }
            PanelLimits::panel_limit_lock_release($panelLock);
        }
    }

    private static function requireLease(PDO $pdo, string $key, string $owner): void
    {
        if (!ReservationStore::lockOwned($pdo, $key, $owner, self::MIN_WRITE_LEASE_SECONDS)) {
            throw new InvalidArgumentException('rename_busy');
        }
    }

    private static function target(PDO $pdo, string $subscription, bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $sub = ManualSales::validId($subscription) ? self::query($pdo, 'SELECT * FROM admin_manual_subscription WHERE id=?' . $suffix,
            [$subscription])->fetch(PDO::FETCH_ASSOC) : false;
        if ($sub === false || $sub['id'] !== $subscription || $sub['source_invoice'] !== null || !self::validName($sub['username'])
            || !is_string($sub['provider_id']) || Rebecca::canonicalUserId($sub['provider_id']) !== $sub['provider_id']
            || ($sub['identity_hash'] !== null && $sub['identity_hash'] !== self::identity($sub['provider_id']))) {
            throw new InvalidArgumentException('rename_binding_unverified');
        }
        $columns = 'id,code_panel,name_panel,type,status,url_panel,api_key,national_net_status';
        $panels = self::query($pdo, "SELECT $columns FROM marzban_panel WHERE code_panel=? OR name_panel=? LIMIT 2",
            [$sub['panel_code'], $sub['panel_name']])->fetchAll(PDO::FETCH_ASSOC);
        $panel = $panels[0] ?? [];
        if (count($panels) !== 1 || $panel['code_panel'] !== $sub['panel_code'] || $panel['name_panel'] !== $sub['panel_name']
            || $panel['type'] !== 'rebecca' || $panel['status'] !== 'active' || $panel['national_net_status'] === 'on_national_net'
            || $panel['code_panel'] === '' || $panel['name_panel'] === '') {
            throw new InvalidArgumentException('rename_binding_unverified');
        }
        if ($lock && self::query($pdo, "SELECT $columns FROM marzban_panel WHERE id=? FOR UPDATE", [$panel['id']])->fetch(PDO::FETCH_ASSOC) !== $panel) {
            throw new InvalidArgumentException('rename_binding_changed');
        }
        return [$sub, $panel];
    }

    private static function exactTarget(PDO $pdo, array $intent, bool $lock = false): array
    {
        [$sub, $panel] = self::target($pdo, $intent['subscription_id'], $lock);
        if ($intent['old_name'] !== $sub['username'] || $intent['provider_id'] !== $sub['provider_id']
            || $intent['panel_id'] !== (string) $panel['id'] || $intent['panel_name'] !== $panel['name_panel']
            || $intent['panel_code'] !== $panel['code_panel'] || $intent['binding'] !== self::binding($panel)) {
            throw new InvalidArgumentException('rename_binding_changed');
        }
        return [$sub, $panel];
    }

    private static function requireCleanReferences(PDO $pdo, array $sub, array $panel, array $intent): void
    {
        $names = [$intent['old_name'], $intent['new_name']];
        self::assertNoManualEffects($pdo, $sub['id']);
        self::requireNoRows($pdo, "SELECT 1 FROM renewal_operation WHERE service_key IN (?,?) AND state IN
            ('applying','uncertain','reconciling','manual_review') LIMIT 1", [
            ReservationStore::serviceKey(null, $panel['code_panel'], $names[0]),
            ReservationStore::serviceKey(null, $panel['code_panel'], $names[1]),
        ]);
        self::requireNoRows($pdo, "SELECT 1 FROM queued_renewal WHERE (code_panel=? OR name_panel=?) AND username IN (?,?)
            AND status IN ('pending','processing','uncertain','reconciling','manual_review') LIMIT 1",
            [$panel['code_panel'], $panel['name_panel'], ...$names]);
        $locals = self::query($pdo, 'SELECT panel_code,panel_name,provider_id,username,identity_hash,link_hash FROM admin_manual_subscription
            WHERE (panel_code=? OR panel_name=?) AND id<>? LIMIT ' . (self::REFERENCE_LIMIT + 1),
            [$panel['code_panel'], $panel['name_panel'], $sub['id']])->fetchAll(PDO::FETCH_ASSOC);
        $invoices = self::query($pdo, 'SELECT Service_location, username,
            CASE WHEN OCTET_LENGTH(user_info)<=8192 THEN user_info ELSE NULL END AS user_info,
            CASE WHEN OCTET_LENGTH(uuid)<=19 THEN uuid ELSE NULL END AS uuid FROM invoice
            WHERE Service_location=? OR Service_location IS NULL OR Service_location=\'\'
            OR username IN (?,?) LIMIT ' . (self::REFERENCE_LIMIT + 1), [$panel['name_panel'], ...$names])->fetchAll(PDO::FETCH_ASSOC);
        if (count($locals) > self::REFERENCE_LIMIT || count($invoices) > self::REFERENCE_LIMIT) {
            throw new InvalidArgumentException('rename_reference_limit');
        }
        $aliases = array_map('strtolower', $names);
        foreach ($locals as $other) {
            if ($other['panel_code'] !== $sub['panel_code'] || $other['panel_name'] !== $sub['panel_name']
                || $other['provider_id'] === null || Rebecca::canonicalUserId($other['provider_id']) !== $other['provider_id']
                || $other['provider_id'] === $sub['provider_id'] || in_array(strtolower($other['username']), $aliases, true)
                || ($other['identity_hash'] !== null && $other['identity_hash'] !== self::identity($other['provider_id']))
                || ($sub['link_hash'] !== null && $sub['link_hash'] === $other['link_hash'])) {
                throw new InvalidArgumentException('rename_reference_conflict');
            }
        }
        foreach ($invoices as $invoice) {
            $cached = json_decode((string) $invoice['user_info'], true);
            $id = ServiceSearch::cachedPanelUserId($invoice);
            $canonical = Rebecca::canonicalUserId($cached['panel_user_id'] ?? null);
            $link = is_string($cached['subscription_url'] ?? null) ? ManualSales::linkHash($cached['subscription_url']) : null;
            if ($invoice['Service_location'] !== $panel['name_panel'] || in_array(strtolower((string) $invoice['username']), $aliases, true)
                || $id === null || $id !== $canonical || ($cached['username'] ?? null) !== $invoice['username']
                || $id === $sub['provider_id'] || Rebecca::canonicalUserId($invoice['uuid']) === $sub['provider_id']
                || ($sub['link_hash'] !== null && $sub['link_hash'] === $link)) {
                throw new InvalidArgumentException('rename_reference_conflict');
            }
        }
        // Add-on records are keyed by alias and lack a reliable panel discriminator.
        self::requireNoRows($pdo, 'SELECT 1 FROM service_other WHERE username IN (?,?) LIMIT 1', $names);
        self::requireNoRows($pdo, 'SELECT 1 FROM ' . self::TABLE . ' WHERE (panel_id=? OR panel_code=? OR panel_name=?) AND id<>? AND ' . self::PENDING
            . ' AND (provider_id=? OR LOWER(old_name) IN (LOWER(?),LOWER(?)) OR LOWER(new_name) IN (LOWER(?),LOWER(?))) LIMIT 1',
            [$intent['panel_id'], $panel['code_panel'], $panel['name_panel'], $intent['id'], $intent['provider_id'], ...$names, ...$names]);
    }

    private static function requireCapability(PDO $pdo, array $panel): void
    {
        $url = Rebecca::rebeccaGetBaseUrl($panel['url_panel']);
        $manifest = getenv('FAOXIMA_REBECCA_RENAME_ATTESTATIONS');
        $attestations = is_string($manifest) && strlen($manifest) <= 8192 ? json_decode($manifest, true) : null;
        $evidence = $attestations[self::attestationKey($panel)] ?? null;
        $principal = $evidence['principal'] ?? null;
        $expires = $evidence['expires'] ?? null;
        // This staged route is limited to disposable local providers. Trust is established out of band for each binding.
        if (Db::getDatabaseConnection() !== $pdo || preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $url) !== 1
            || !is_string($panel['api_key']) || !preg_match('/\A[\x21-\x7e]+\z/', $panel['api_key'])
            || !in_array($evidence['contract'] ?? null, self::CONTRACTS, true) || !is_int($expires) || $expires <= time()
            || !is_string($principal) || Rebecca::canonicalUserId($principal) !== $principal
            || PanelHttp::faoxima_panel_timeout() > self::MAX_HTTP_SECONDS) {
            throw new InvalidArgumentException('rename_capability_unavailable');
        }
        $config = ['status' => true, 'panel' => $panel, 'api_key' => $panel['api_key']];
        $response = Rebecca::rebeccaApiRequest($config, 'GET', '/api/admin', redactUrl: true);
        $admin = empty($response['error']) && empty($response['errno']) && $response['status'] === 200 && is_string($response['body'])
            ? json_decode($response['body']) : null;
        if (!$admin instanceof \stdClass || Rebecca::canonicalUserId($admin->id ?? null) !== $principal
            || ($admin->role ?? null) !== 'full_access' || ($admin->status ?? null) !== 'active') {
            throw new InvalidArgumentException('rename_permission_unverified');
        }
    }

    private static function observe(array $panel, string $id, string $name): ?array
    {
        $data = Rebecca::rebeccaObserveBoundUser($panel['name_panel'], $id, $name);
        if ($data === null) {
            return null;
        }
        return ['id' => $id, 'username' => $name, 'subscription_url' => Rebecca::rebeccaSubscriptionUrl($data, $panel['url_panel']) ?: null];
    }

    private static function binding(array $panel): string
    {
        return hash('sha256', json_encode([(string) $panel['id'], $panel['code_panel'], $panel['name_panel'],
            Rebecca::rebeccaGetBaseUrl($panel['url_panel'])], JSON_THROW_ON_ERROR));
    }

    private static function identity(string $id): string
    {
        return hash('sha256', 'provider:' . $id);
    }

    private static function validate(array $intent): void
    {
        if (array_keys($intent) !== ['id','subscription_id','actor_id','panel_id','panel_code','panel_name','binding','provider_id','old_name','new_name']
            || array_filter($intent, 'is_string') !== $intent || !preg_match('/\A[a-f0-9]{32}\z/', $intent['id'])
            || !ManualSales::validId($intent['subscription_id']) || !self::validActor($intent['actor_id'])
            || Rebecca::canonicalUserId($intent['panel_id']) !== $intent['panel_id']
            || !preg_match('/\A[a-f0-9]{64}\z/', $intent['binding'])
            || Rebecca::canonicalUserId($intent['provider_id']) !== $intent['provider_id'] || !self::validName($intent['old_name'])
            || !self::validName($intent['new_name']) || $intent['old_name'] === $intent['new_name']) {
            throw new InvalidArgumentException('rename_invalid_intent');
        }
    }

    private static function validActor(string $actor): bool
    {
        return preg_match('/\A[1-9][0-9]{0,31}\z/', $actor) === 1;
    }

    private static function requireSchema(PDO $pdo): void
    {
        if (!self::available($pdo)) {
            throw new InvalidArgumentException('rename_schema_unavailable');
        }
        $installed = self::query($pdo, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND ENGINE='InnoDB' AND TABLE_NAME IN ('admin_manual_subscription','admin_manual_sale','marzban_panel',
                'invoice','service_other','renewal_lock','renewal_operation','queued_renewal')")->fetchColumn();
        if ((int) $installed !== 8) {
            throw new InvalidArgumentException('rename_schema_unavailable');
        }
    }

    private static function operation(PDO $pdo, string $id): ?array
    {
        return self::query($pdo, 'SELECT * FROM ' . self::TABLE . ' WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function requireNoRows(PDO $pdo, string $sql, array $values, string $reason = 'rename_conflict'): void
    {
        if (self::query($pdo, $sql, $values)->fetchColumn() !== false) {
            throw new InvalidArgumentException($reason);
        }
    }

    private static function query(PDO $pdo, string $sql, array $values = []): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        if ($statement === false || !$statement->execute($values)) {
            throw new RuntimeException('rename_query_failed');
        }
        return $statement;
    }
}
