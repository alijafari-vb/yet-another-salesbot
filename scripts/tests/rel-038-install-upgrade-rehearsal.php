<?php

declare(strict_types=1);

const REL038_ANCHOR = 'faoxima_rel_038_install_upgrade_rehearsal';
const REL038_CONFIG_SHA256 = '6793240cc90a38636aeaaab84007640d2a3cea80a40ae6d89dc9d26e6d787994';
const REL038_INDEXES = [
    ['checkout_order', 'idx_ck_user_res', ['id_user', 'reservation_state'], '1'],
    ['checkout_order', 'uniq_ck_checkout_id', ['checkout_id'], '0'],
    ['Payment_report', 'idx_paymentreport_source', ['source'], '1'],
    ['wallet_ledger', 'uniq_wl_fulfillment_key', ['fulfillment_key'], '0'],
    ['card_whitelist', 'unique_card_user', ['card_id', 'user_id'], '0'],
];

function requireFixture(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function copyFixture(string $from, string $to): void
{
    requireFixture(!is_link($from), 'Fixture source must be a regular file or directory.');
    if (is_dir($from)) {
        requireFixture(mkdir($to, 0700), 'Could not create fixture directory.');
        foreach (new FilesystemIterator($from) as $entry) {
            copyFixture($entry->getPathname(), $to . '/' . $entry->getFilename());
        }
    } else {
        requireFixture(is_file($from) && copy($from, $to), 'Could not stage installer source.');
    }
}

function stageInstaller(string $root, string $stage): void
{
    foreach (['installer', 'installer/includes'] as $directory) {
        requireFixture(mkdir($stage . '/' . $directory, 0700), 'Could not stage runner directory.');
    }
    foreach (['config.php', 'function.php', 'botapi.php', 'table.php', 'text.json',
        'installer/includes/migration_runner.php', 'src', 'lib'] as $path) {
        copyFixture($root . '/' . $path, $stage . '/' . $path);
    }
    requireFixture(hash_file('sha256', $stage . '/config.php') === REL038_CONFIG_SHA256, 'Staged config is not the tracked fixture.');
    // PHP permits replacements for disabled built-ins. Let the real transport handle a local failure.
    $offline = <<<'OFFLINE'
<?php
function curl_exec(CurlHandle $handle): false
{
    return false;
}
function curl_multi_exec(CurlMultiHandle $handle, mixed &$running): int
{
    $running = 0;
    return CURLM_INTERNAL_ERROR;
}
OFFLINE;
    requireFixture(file_put_contents($stage . '/offline.php', $offline) !== false, 'Could not stage offline guard.');
}

function migrate(string $stage, array $db): array
{
    $env = [
        'RX_INSTALL_ROOT' => $stage,
        'RX_INSTALL_RUNNER_KEY' => bin2hex(random_bytes(24)),
        'DB_HOST' => $db['host'], 'DB_NAME' => $db['name'], 'DB_USER' => $db['username'], 'DB_PASS' => $db['password'],
    ];
    // Pass the PHP CLI's loader settings for unpacked local runtimes, not application settings.
    foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $setting) {
        $value = getenv($setting);
        if ($value !== false) {
            $env[$setting] = $value;
        }
    }
    $disabled = 'curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect,socket_sendto,'
        . 'dns_get_record,gethostbyname,gethostbynamel,gethostbyaddr,checkdnsrr,ftp_connect,ftp_ssl_connect,'
        . 'exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec,dl';
    $command = [
        PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'sys_temp_dir=' . $stage,
        '-d', 'auto_prepend_file=' . $stage . '/offline.php', '-d', 'auto_append_file=',
        '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0', '-d', 'disable_functions=' . $disabled,
        '-d', 'mysqli.default_port=3306', '-d', 'mysqli.allow_local_infile=0',
        '-d', 'pdo_mysql.default_socket=', '-d', 'ffi.enable=0',
        $stage . '/installer/includes/migration_runner.php',
    ];
    $log = tmpfile();
    requireFixture(is_resource($log), 'Could not allocate runner output.');
    $runner = null;
    $started = hrtime(true);
    try {
        $runner = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, $stage, $env);
        requireFixture(is_resource($runner), 'Could not start migration runner.');
        do {
            $status = proc_get_status($runner);
            if (!$status['running']) {
                break;
            }
            if (hrtime(true) - $started > 30_000_000_000) {
                proc_terminate($runner, 9);
                throw new RuntimeException('Migration runner exceeded 30 seconds.');
            }
            usleep(10_000);
        } while (true);
        rewind($log);
        $output = stream_get_contents($log, 262145);
        requireFixture(is_string($output) && strlen($output) <= 262144, 'Invalid runner output size.');
        requireFixture(preg_match_all('/^RX_INSTALL_RESULT:([A-Za-z0-9+\/=]+)$/m', $output, $matches) === 1,
            'Expected one structured migration result.');
        $payload = base64_decode($matches[1][0], true);
        $result = $payload === false ? null : json_decode($payload, true);
        requireFixture(is_array($result) && is_bool($result['ok'] ?? null) && is_string($result['message'] ?? null),
            'Invalid migration response payload.');
        return $result + ['exit' => $status['exitcode'], 'ms' => round((hrtime(true) - $started) / 1e6, 1)];
    } finally {
        if (is_resource($runner)) {
            proc_close($runner);
        }
        fclose($log);
    }
}

function schemaSnapshot(PDO $pdo): array
{
    return [
        'tables' => $pdo->query("SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY BINARY TABLE_NAME")->fetchAll(PDO::FETCH_UNIQUE),
        // Ignore ordinal position for additive ALTERs. Preserve definitions and ordered index parts.
        'columns' => $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, EXTRA
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            ORDER BY BINARY TABLE_NAME, BINARY COLUMN_NAME')->fetchAll(),
        'indexes' => $pdo->query('SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, INDEX_TYPE, SUB_PART
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
            ORDER BY BINARY TABLE_NAME, BINARY INDEX_NAME, SEQ_IN_INDEX')->fetchAll(),
    ];
}

function keyParts(array $schema, string $table, string $key): array
{
    return array_values(array_filter($schema['indexes'], static fn (array $part): bool =>
        $part['TABLE_NAME'] === $table && $part['INDEX_NAME'] === $key));
}

function verifySchema(PDO $pdo, array $db, string $phase): array
{
    $diagnostics = [];
    $ready = rx_table_migrations_verify_ready($db, $diagnostics);
    $diagnostics['database_error'] = !empty($diagnostics['database_error']);
    requireFixture($ready, $phase . ' failed the installer readiness check: ' . json_encode($diagnostics));
    $schema = schemaSnapshot($pdo);
    foreach (['user', 'invoice', 'checkout_order', 'Payment_report', 'wallet_ledger', 'payment_fulfillment', 'card_whitelist'] as $table) {
        requireFixture(($schema['tables'][$table] ?? null) === ['ENGINE' => 'InnoDB', 'TABLE_COLLATION' => 'utf8mb4_unicode_ci'],
            "$phase has an unexpected engine or collation for $table.");
    }
    $cardReference = $pdo->query("SELECT REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'card_whitelist' AND COLUMN_NAME = 'card_id'
        AND REFERENCED_TABLE_SCHEMA = DATABASE()")->fetchAll();
    requireFixture($cardReference === [['REFERENCED_TABLE_NAME' => 'card_number', 'REFERENCED_COLUMN_NAME' => 'id']],
        "$phase is missing the card whitelist foreign key.");
    $pricing = array_values(array_filter($schema['columns'], static fn (array $column): bool =>
        $column['TABLE_NAME'] === 'invoice' && $column['COLUMN_NAME'] === 'pricing_snapshot'));
    requireFixture(count($pricing) === 1 && $pricing[0]['COLUMN_TYPE'] === 'text' && $pricing[0]['IS_NULLABLE'] === 'YES',
        "$phase has an invalid invoice.pricing_snapshot definition.");
    foreach (REL038_INDEXES as [$table, $index, $columns, $nonUnique]) {
        $parts = keyParts($schema, $table, $index);
        requireFixture(array_column($parts, 'COLUMN_NAME') === $columns, "$phase has the wrong columns for $table.$index.");
        foreach ($parts as $part) {
            requireFixture($part['NON_UNIQUE'] === $nonUnique && $part['INDEX_TYPE'] === 'BTREE' && $part['SUB_PART'] === null,
                "$phase has an invalid index part for $table.$index.");
        }
    }
    return $schema;
}

function readFixtureRows(PDO $pdo): array
{
    $rows = [];
    foreach ([
        'user' => "id LIKE '3800000%' ORDER BY id",
        'invoice' => "id_invoice LIKE 'rel038-%' ORDER BY id_invoice",
        'checkout_order' => "checkout_id LIKE 'rel038-%' ORDER BY checkout_id",
        'Payment_report' => "id_order LIKE 'rel038-%' ORDER BY id_order",
        'wallet_ledger' => "fulfillment_key LIKE 'rel038-%' ORDER BY fulfillment_key",
    ] as $table => $predicate) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` WHERE $predicate")->fetchAll();
        foreach ($rows[$table] as &$row) {
            ksort($row);
        }
        unset($row);
    }
    return $rows;
}

function seedFixtures(PDO $pdo): void
{
    $pdo->exec("INSERT INTO `user` (id, username, Balance) VALUES ('38000001', 'rel038-fixture', 170),
        ('38000002', 'rel038-zero', 0)");
    $pdo->exec("INSERT INTO invoice (id_invoice, id_user, name_product, price_product, notifctions)
        VALUES ('rel038-invoice', '38000001', 'fixture plan', '000170', '{}')");
    $pdo->exec("INSERT INTO checkout_order (checkout_id, id_user, operation, op_key, final_price,
        wallet_choice, wallet_amount, external_amount, status, reservation_state, reservation_expires_at,
        payment_order_id, source, expires_at, created_at, updated_at) VALUES
        ('rel038-active', '38000001', 'purchase', 'rel038-active', 170, 'split', 70, 100,
            'awaiting_payment', 'reserved', 2100000000, 'rel038-payment', 'miniapp', 2100000000, 1700000000, 1700000001),
        ('rel038-expired', '38000001', 'renew', 'rel038-expired', 30, 'wallet', 30, 0,
            'awaiting_payment', 'reserved', 1700000002, NULL, 'bot', 1700000002, 1700000000, 1700000001)");
    $pdo->exec("INSERT INTO Payment_report (id_user, id_order, id_invoice, price, Payment_Method, payment_Status, source)
        VALUES ('38000001', 'rel038-payment', 'rel038-invoice', '000100', 'fixture', 'pending', 'miniapp')");
    $pdo->exec("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, id_order, fulfillment_key, created_at)
        VALUES ('38000001', 'debit', 70, 170, 'fixture', 'rel038-payment', 'rel038-debit', '2023-11-14 22:13:20'),
               ('38000002', 'credit', 9007199254740993, NULL, 'fixture', NULL, 'rel038-exact', '2023-11-14 22:13:21')");
}

function compareRows(array $expected, array $actual, string $phase): void
{
    foreach ($expected as $table => $rows) {
        requireFixture($rows === $actual[$table], "$phase changed selected rows in $table.");
    }
}

function schemaChanges(array $before, array $after): array
{
    $changes = [];
    foreach (['tables' => ['TABLE_NAME'], 'columns' => ['TABLE_NAME', 'COLUMN_NAME'],
        'indexes' => ['TABLE_NAME', 'INDEX_NAME', 'SEQ_IN_INDEX']] as $group => $fields) {
        $byKey = static function (array $rows) use ($group, $fields): array {
            if ($group === 'tables') {
                return $rows;
            }
            $result = [];
            foreach ($rows as $row) {
                $key = implode('.', array_map(static fn (string $field): string => $row[$field], $fields));
                $result[$key] = $row;
            }
            return $result;
        };
        $old = $byKey($before[$group]);
        $new = $byKey($after[$group]);
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                $changes[$group][$key] = ['before' => $old[$key] ?? null, 'after' => $new[$key] ?? null];
            }
        }
    }
    return $changes;
}

function expectDuplicate(PDO $pdo, string $sql): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $error) {
        requireFixture((int) ($error->errorInfo[1] ?? 0) === 1062, 'Expected a duplicate key rejection.');
        return;
    }
    throw new RuntimeException('An exact duplicate was accepted.');
}

function seedIdentityFixtures(PDO $pdo): array
{
    $pdo->exec("INSERT INTO admin_manual_subscription
        (id, panel_code, panel_name, username, source_invoice, created_at) VALUES
        ('a000000000000001', 'fixture', 'نمونه', 'one', 'rel039-café', 1),
        ('A000000000000001', 'fixture', 'نمونه', 'two', 'rel039-CAFÉ', 2)");
    expectDuplicate($pdo, "INSERT INTO admin_manual_subscription
        (id, panel_code, panel_name, username, source_invoice, created_at)
        VALUES ('b000000000000001', 'fixture', 'نمونه', 'three', 'rel039-café', 3)");
    return $pdo->query('SELECT * FROM admin_manual_subscription ORDER BY BINARY id')->fetchAll();
}

function checkIdentityFixtures(PDO $pdo, array $original): void
{
    requireFixture($original === $pdo->query('SELECT * FROM admin_manual_subscription ORDER BY BINARY id')->fetchAll(),
        'Migration changed the exact administrative identity rows.');
    requireFixture($pdo->query("SELECT username FROM admin_manual_subscription WHERE id = 'a000000000000001'")->fetchAll(PDO::FETCH_COLUMN) === ['one']
        && $pdo->query("SELECT username FROM admin_manual_subscription WHERE source_invoice = 'rel039-CAFÉ'")->fetchAll(PDO::FETCH_COLUMN) === ['two'],
        'Identity comparison lost its explicit case-sensitive semantics.');
    expectDuplicate($pdo, "INSERT INTO admin_manual_subscription
        (id, panel_code, panel_name, username, source_invoice, created_at)
        VALUES ('b000000000000001', 'fixture', 'نمونه', 'three', 'rel039-café', 3)");
}

function expectReadinessProblems(array $db, string $category, array $expected): void
{
    $diagnostics = [];
    requireFixture(!rx_table_migrations_verify_ready($db, $diagnostics) && empty($diagnostics['database_error']),
        "$category should fail the installer readiness check with schema diagnostics.");
    $actual = $diagnostics[$category] ?? [];
    requireFixture($actual !== [] && count($actual) === count($expected), "$category has unexpected readiness diagnostics.");
    foreach ($expected as $index => $message) {
        requireFixture(str_contains($actual[$index], $message), "$category readiness did not report $message.");
    }
}

function checkCardCascade(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO card_number (cardnumber, namecard) VALUES ('rel039-fixture', 'fixture')");
        $id = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO card_whitelist (card_id, user_id) VALUES ($id, 'rel039-user')");
        expectDuplicate($pdo, "INSERT INTO card_whitelist (card_id, user_id) VALUES ($id, 'rel039-user')");
        $pdo->exec("DELETE FROM card_number WHERE id = $id");
        requireFixture($pdo->query("SELECT COUNT(*) FROM card_whitelist WHERE card_id = $id")->fetchColumn() === '0',
            'Deleting a fixture card did not cascade to its whitelist row.');
    } finally {
        $pdo->rollBack();
    }
}

function withCardCreateDenied(PDO $admin, PDO $pdo, string $grantName, string $principal, callable $probe): void
{
    $schema = $pdo->query('SELECT DATABASE()')->fetchColumn();
    $existingTables = array_keys(schemaSnapshot($pdo)['tables']);
    $admin->exec("REVOKE CREATE ON `$grantName`.* FROM $principal");
    $granted = [];
    try {
        // Keep CREATE IF NOT EXISTS permitted elsewhere without granting CREATE on the missing card table.
        foreach ($existingTables as $table) {
            $identifier = str_replace('`', '``', $table);
            $admin->exec("GRANT CREATE ON `$schema`.`$identifier` TO $principal");
            $granted[] = $identifier;
        }
        $probe();
    } finally {
        foreach ($granted as $identifier) {
            $admin->exec("REVOKE CREATE ON `$schema`.`$identifier` FROM $principal");
        }
        $admin->exec("GRANT CREATE ON `$grantName`.* TO $principal");
    }
}

function seedRenameJournal(PDO $pdo): array
{
    $insert = $pdo->prepare("INSERT INTO admin_manual_subscription_rename
        (id,subscription_id,actor_id,panel_id,panel_code,panel_name,binding,provider_id,old_name,new_name,state,outcome,updated_by,created_at,updated_at)
        VALUES (?, 'a000000000000001',?, '1','fixture-panel','نمونه | café 🧪',?,'9223372036854775807',
            'legacy-name','changed-name',?,?, 'fixture:reviewer',1700000100,1700000200)");
    foreach (['attempted' => 'pending', 'review' => 'verification_failed', 'confirmed' => 'updated'] as $state => $outcome) {
        $insert->execute([substr(hash('sha256', $state), 0, 32), str_repeat('a', 32), str_repeat('b', 64), $state, $outcome]);
    }
    return $pdo->query('SELECT * FROM admin_manual_subscription_rename ORDER BY id')->fetchAll();
}

function claimLeaseRows(PDO $pdo): array
{
    return [
        'claim' => $pdo->query('SELECT * FROM rebecca_account_claim ORDER BY owner_kind, owner_id')->fetchAll(),
        'lease' => $pdo->query('SELECT * FROM renewal_lock ORDER BY service_key')->fetchAll(),
    ];
}

function installedPendingOperationRows(PDO $pdo): array
{
    return claimLeaseRows($pdo) + [
        'rename' => $pdo->query('SELECT * FROM admin_manual_subscription_rename ORDER BY id')->fetchAll(),
    ];
}

function seedClaimLeaseRows(PDO $pdo): array
{
    $claims = $pdo->prepare("INSERT INTO rebecca_account_claim
        (owner_kind,owner_id,panel_id,binding,alias,username,provider_id,state,expected,attempted_at,created_at,updated_at)
        VALUES (?, ?, '1', ?, ?, ?, ?, ?, ?, ?, 1700000100, 1700000200)");
    foreach ([
        ['invoice', "fixture\x00\xff", 'first', 'First', null, 'attempted', 'terms-fixture', 1700000150],
        ['invoice', "Fixture\x00\xff", 'second', 'Second', null, 'review', null, 1700000150],
        ['manual', 'a000000000000001', 'third', 'Third', '9223372036854775807', 'observed', 'terms-fixture', 1700000150],
        ['manual', 'a000000000000002', 'fourth', 'Fourth', null, 'reserved', null, null],
        ['manual', 'a000000000000003', 'last', 'Last', '9223372036854775806', 'retiring', 'terms-fixture', 1700000150],
        ['manual', 'a000000000000004', 'done', 'Done', '9223372036854775805', 'confirmed', 'terms-fixture', 1700000150],
    ] as [$kind, $id, $alias, $name, $providerId, $state, $expected, $attempt]) {
        $claims->execute([$kind, $id, str_repeat('b', 64), $alias, $name, $providerId, $state, $expected, $attempt]);
    }
    $lease = $pdo->prepare('INSERT INTO renewal_lock (service_key,owner,lease_expires_at,updated_at) VALUES (?,?,?,?)');
    $lease->execute(['inv:rel044-active', str_repeat('a', 32), 2100000000, 1700000100]);
    $lease->execute(['inv:rel044-expired', str_repeat('b', 32), 1700000100, 1700000000]);
    return claimLeaseRows($pdo);
}

function rehearsal(PDO $pdo, string $stage, array $db, callable $withoutCardCreate): array
{
    $started = hrtime(true);
    $steps = [];
    $success = static function (string $phase) use ($stage, $db, &$steps): void {
        $result = migrate($stage, $db);
        requireFixture($result['exit'] === 0 && $result['ok'] === true && $result['message'] === '',
            "$phase migration did not report success.");
        $steps[$phase] = $result;
    };
    $failure = static function (string $phase, string $message) use ($stage, $db, &$steps): void {
        $result = migrate($stage, $db);
        requireFixture($result['exit'] === 1 && $result['ok'] === false && str_contains($result['message'], $message),
            "$phase migration did not report $message.");
        $steps[$phase] = $result;
    };
    requireFixture(schemaSnapshot($pdo) === ['tables' => [], 'columns' => [], 'indexes' => []], 'Scratch schema must start empty.');
    $success('fresh');
    $fresh = verifySchema($pdo, $db, 'fresh');
    requireFixture(count($fresh['tables']) === 89, 'Fresh installer must create exactly 89 tables.');

    seedFixtures($pdo);
    $identityRows = seedIdentityFixtures($pdo);
    $rows = readFixtureRows($pdo);
    requireFixture(array_map('count', $rows) === ['user' => 2, 'invoice' => 1, 'checkout_order' => 2, 'Payment_report' => 1, 'wallet_ledger' => 2]
        && array_column($rows['user'], 'Balance') === ['170', '0']
        && $rows['invoice'][0]['pricing_snapshot'] === null && $rows['invoice'][0]['price_product'] === '000170'
        && array_column($rows['checkout_order'], 'reservation_state') === ['reserved', 'reserved']
        && array_column($rows['checkout_order'], 'reservation_expires_at') === ['2100000000', '1700000002']
        && $rows['Payment_report'][0]['price'] === '000100'
        && $rows['wallet_ledger'][1]['amount'] === '9007199254740993' && $rows['wallet_ledger'][1]['balance_after'] === null,
        'Synthetic fixture rows were not seeded exactly.');

    $success('populated_repeat');
    $populated = verifySchema($pdo, $db, 'populated repeat');
    compareRows($rows, readFixtureRows($pdo), 'Populated repeat migration');
    $drift = schemaChanges($fresh, $populated);
    requireFixture($drift === [], 'First populated repeat changed schema definitions: ' . json_encode($drift));
    checkIdentityFixtures($pdo, $identityRows);

    $pdo->exec('ALTER TABLE invoice DROP COLUMN pricing_snapshot');
    $pdo->exec('ALTER TABLE checkout_order DROP INDEX idx_ck_user_res');
    $pdo->exec('ALTER TABLE wallet_ledger DROP INDEX uniq_wl_fulfillment_key');
    $degraded = schemaSnapshot($pdo);
    $changes = schemaChanges($populated, $degraded);
    requireFixture(array_keys($changes['columns'] ?? []) === ['invoice.pricing_snapshot']
        && array_keys($changes['indexes'] ?? []) === ['checkout_order.idx_ck_user_res.1', 'checkout_order.idx_ck_user_res.2',
            'wallet_ledger.uniq_wl_fulfillment_key.1']
        && !isset($changes['tables']), 'Synthetic downgrade must remove exactly the target column and indexes.');
    $pdo->exec("CREATE TABLE rel039_mixed_text (id INT PRIMARY KEY,
        legacy VARCHAR(32) CHARACTER SET latin1, native VARCHAR(32) CHARACTER SET utf8mb4)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO rel039_mixed_text VALUES (1, 'café', 'فارسی 🧪')");
    $success('additive');
    $charsets = $pdo->query("SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'rel039_mixed_text' AND COLUMN_NAME IN ('legacy', 'native') ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_COLUMN);
    requireFixture($charsets === ['utf8mb4', 'utf8mb4'] && $pdo->query('SELECT legacy, native FROM rel039_mixed_text')->fetch() ===
        ['legacy' => 'café', 'native' => 'فارسی 🧪'], 'Ordinary mixed-charset conversion did not preserve the synthetic text.');
    $pdo->exec('DROP TABLE rel039_mixed_text');
    $upgraded = verifySchema($pdo, $db, 'additive');
    requireFixture($upgraded === $populated, 'Additive migration did not restore the populated schema definitions.');
    compareRows($rows, readFixtureRows($pdo), 'Additive migration');

    $snapshot = '{"version":1,"price":"000170","currency":"IRR"}';
    $pdo->prepare("UPDATE invoice SET pricing_snapshot = ? WHERE id_invoice = 'rel038-invoice'")->execute([$snapshot]);
    $rows['invoice'][0]['pricing_snapshot'] = $snapshot;
    compareRows($rows, readFixtureRows($pdo), 'Snapshot fixture');
    $success('repeat');
    $stable = verifySchema($pdo, $db, 'repeat');
    compareRows($rows, readFixtureRows($pdo), 'Repeat migration');
    requireFixture($upgraded === $stable, 'Populated schema definitions drifted on repeat.');

    $pdo->exec('ALTER TABLE invoice MODIFY pricing_snapshot VARCHAR(100) NULL');
    $bad = migrate($stage, $db);
    requireFixture($bad['exit'] === 1 && $bad['ok'] === false
        && $bad['message'] === 'invoice.pricing_snapshot is missing or has an incompatible definition',
        'Runner did not report the expected incompatible pricing_snapshot failure.');
    $steps['incompatible'] = $bad;
    compareRows($rows, readFixtureRows($pdo), 'Failed migration');

    $pdo->exec('ALTER TABLE invoice MODIFY pricing_snapshot TEXT NULL');
    $success('repeat_after_fixture_repair');
    requireFixture(verifySchema($pdo, $db, 'repeat after repair') === $stable, 'Schema definitions drifted after fixture repair.');
    compareRows($rows, readFixtureRows($pdo), 'Repeat after fixture repair');

    $pdo->exec('ALTER TABLE admin_subscription_notes MODIFY request_id CHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
    $legacy = schemaSnapshot($pdo);
    $failure('identity_drift', 'Identity schema requires explicit remediation: admin_subscription_notes.request_id');
    expectReadinessProblems($db, 'identity_schema', ['admin_subscription_notes.request_id expected char/32/ascii_bin/NO']);
    requireFixture(schemaSnapshot($pdo) === $legacy, 'Runner modified a historically drifted schema.');
    $pdo->exec('ALTER TABLE admin_subscription_notes MODIFY request_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');

    $pdo->exec('DROP TABLE card_whitelist');
    expectReadinessProblems($db, 'card_whitelist_schema', ['card_whitelist is missing']);
    $withoutCardCreate(static function () use ($failure, $db): void {
        $failure('card_create_denied', 'card_whitelist creation failed (database error 1142)');
        expectReadinessProblems($db, 'card_whitelist_schema', ['card_whitelist is missing']);
    });

    $pdo->exec("CREATE TABLE card_whitelist (id INT AUTO_INCREMENT PRIMARY KEY, card_id INT NOT NULL,
        user_id VARCHAR(40) CHARACTER SET latin1 NOT NULL, UNIQUE KEY unique_card_user (user_id, card_id),
        FOREIGN KEY (card_id) REFERENCES card_number(id) ON DELETE RESTRICT)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $malformed = schemaSnapshot($pdo);
    $cardProblems = ['card_whitelist.user_id', 'card_whitelist.created_at', 'card_whitelist.unique_card_user', 'ON DELETE CASCADE'];
    expectReadinessProblems($db, 'card_whitelist_schema', $cardProblems);
    $failure('card_malformed', 'card_whitelist.user_id');
    requireFixture(schemaSnapshot($pdo) === $malformed, 'Runner changed a malformed card whitelist.');
    $pdo->exec('DROP TABLE card_whitelist');

    $pdo->exec('CREATE TABLE card_whitelist (id INT PRIMARY KEY) ENGINE=MyISAM');
    $failure('card_wrong_engine', 'card_whitelist must be an InnoDB base table');
    expectReadinessProblems($db, 'card_whitelist_schema', ['card_whitelist must be an InnoDB base table']);
    $pdo->exec('DROP TABLE card_whitelist');
    $success('card_missing_additive');
    requireFixture(verifySchema($pdo, $db, 'card missing additive') === $stable, 'Card creation did not restore the expected schema.');
    checkCardCascade($pdo);
    checkIdentityFixtures($pdo, $identityRows);
    compareRows($rows, readFixtureRows($pdo), 'Final rehearsal');
    requireFixture(count($stable['tables']) === 89, 'Repeated legacy installer must retain exactly 89 tables.');

    $migration = \Faoxima\Admin\Reporting\ManualSalesPeopleMigration::run($pdo, true);
    requireFixture($migration['status'] === 'applied', 'Could not stage the optional person ledger.');
    $person = \Faoxima\Admin\Reporting\ManualSalesPeople::createPerson($pdo, 'نمونه | café');
    requireFixture(\Faoxima\Admin\Reporting\ManualSalesPeople::linkSubscription(
        $pdo, 'a000000000000001', $person, 'rel038:installer'
    ), 'Could not stage a real optional binding.');
    $optional = verifySchema($pdo, $db, 'optional person ledger');
    requireFixture(count($optional['tables']) === 92, 'Explicit migration must add exactly three tables.');
    $people = $pdo->query('SELECT * FROM admin_manual_person')->fetchAll();
    $bindings = $pdo->query('SELECT * FROM admin_manual_subscription_person')->fetchAll();
    $success('optional_person_ledger_repeat');
    requireFixture(verifySchema($pdo, $db, 'optional person ledger repeat') === $optional
        && $pdo->query('SELECT * FROM admin_manual_person')->fetchAll() === $people
        && $pdo->query('SELECT * FROM admin_manual_subscription_person')->fetchAll() === $bindings,
        'Installer rewrote the optional person schema or rows.');
    checkIdentityFixtures($pdo, $identityRows);
    compareRows($rows, readFixtureRows($pdo), 'Optional person ledger repeat');

    \Faoxima\Admin\Reporting\ManualSubscriptionRename::install($pdo);
    $journal = seedRenameJournal($pdo);
    $withRename = verifySchema($pdo, $db, 'both optional schemas');
    requireFixture(count($withRename['tables']) === 93 && count($journal) === 3, 'Explicit rename installation adds one table.');
    $success('optional_rename_and_people_repeat');
    requireFixture(verifySchema($pdo, $db, 'both optional schemas repeat') === $withRename
        && $pdo->query('SELECT * FROM admin_manual_subscription_rename ORDER BY id')->fetchAll() === $journal
        && $pdo->query('SELECT * FROM admin_manual_person')->fetchAll() === $people
        && $pdo->query('SELECT * FROM admin_manual_subscription_person')->fetchAll() === $bindings,
        'Installer rewrote the binary identity schema or optional journal and ledger data.');
    checkIdentityFixtures($pdo, $identityRows);
    compareRows($rows, readFixtureRows($pdo), 'Both optional schemas repeat');

    \Faoxima\Services\Subscriptions\RebeccaAccountClaims::install($pdo);
    $claimLease = seedClaimLeaseRows($pdo);
    $withClaims = verifySchema($pdo, $db, 'all optional schemas');
    requireFixture(count($withClaims['tables']) === 94 && count($claimLease['claim']) === 6 && count($claimLease['lease']) === 2,
        'Explicit claim installation must add exactly one table and preserve the existing lease table.');
    $success('optional_all_repeat');
    requireFixture(verifySchema($pdo, $db, 'all optional schemas repeat') === $withClaims
        && installedPendingOperationRows($pdo) === $claimLease + ['rename' => $journal]
        && $pdo->query('SELECT * FROM admin_manual_person')->fetchAll() === $people
        && $pdo->query('SELECT * FROM admin_manual_subscription_person')->fetchAll() === $bindings,
        'Installer rewrote claim, lease, journal or person evidence.');
    checkIdentityFixtures($pdo, $identityRows);
    compareRows($rows, readFixtureRows($pdo), 'All optional schemas repeat');

    return [
        'stages' => $steps,
        'schema_counts' => ['fresh' => array_map('count', $fresh), 'populated' => array_map('count', $stable),
            'optional_person_ledger' => array_map('count', $optional), 'optional_people_and_rename' => array_map('count', $withRename),
            'optional_all' => array_map('count', $withClaims)],
        'fresh_to_populated_drift' => $drift,
        'tables' => array_keys($stable['tables']),
        'checked_index_parts' => array_map(static fn (array $index): array => keyParts($stable, $index[0], $index[1]), REL038_INDEXES),
        'rows_compared' => array_map('count', $rows) + ['admin_manual_subscription' => count($identityRows)],
        'rehearsal_ms' => round((hrtime(true) - $started) / 1e6, 1),
    ];
}

function runFixture(string $root): array
{
    requireFixture(!is_link($root . '/config.php') && hash_file('sha256', $root . '/config.php') === REL038_CONFIG_SHA256,
        'Use the unconfigured tracked config.php reviewed for this rehearsal.');
    requireFixture(array_diff(glob($root . '/.env*') ?: [], [$root . '/.env.example']) === [],
        'Remove local .env configuration from the rehearsal checkout.');
    foreach (array_keys(getenv()) as $key) {
        requireFixture(!preg_match('/\A(?:DB_|DATABASE_URL\z|MYSQL_(?:HOST|TCP_PORT|DATABASE|USER|PASSWORD)\z|'
            . 'MARIADB_(?:HOST|DATABASE|USER|PASSWORD)\z|RX_INSTALL_|FAOXIMA_PDO_|TELEGRAM_BOT_TOKEN\z|BOT_TOKEN\z)/', $key),
            'Unset application database, token and installer overrides before running this rehearsal.');
    }
    $contract = 'mysql:host=127.0.0.1;dbname=' . REL038_ANCHOR . ';charset=utf8mb4';
    requireFixture(getenv('FAOXIMA_TEST_DSN') === $contract, 'Use the exact empty REL-038 fixture database on loopback port 3306.');
    $dsn = 'mysql:host=127.0.0.1;port=3306;dbname=' . REL038_ANCHOR . ';charset=utf8mb4';
    $controller = getenv('FAOXIMA_TEST_DB_USER');
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    requireFixture(is_string($controller) && $controller !== '' && is_string($password) && $password !== '',
        'Supply credentials for a disposable database service controller.');
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true, PDO::ATTR_TIMEOUT => 5];
    $admin = new PDO($dsn, $controller, $password, $options);
    requireFixture($admin->query('SHOW FULL TABLES')->fetchColumn() === false, 'The fixture anchor database must be empty.');
    // The hosted service sees the Docker bridge peer even though PHP connects to loopback.
    $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    requireFixture(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false),
        'Expected a literal fixture database peer address.');

    $suffix = bin2hex(random_bytes(8));
    $name = REL038_ANCHOR . '_' . $suffix;
    $account = 'rel038_' . $suffix;
    $secret = bin2hex(random_bytes(24));
    $principal = "'$account'@" . $admin->quote($peer);
    $stage = sys_get_temp_dir() . '/rel038-' . $suffix;
    $db = ['host' => '127.0.0.1', 'name' => $name, 'username' => $account, 'password' => $secret];
    $createdDb = $createdUser = false;
    requireFixture(mkdir($stage, 0700), 'Could not allocate a private installer staging directory.');
    try {
        stageInstaller($root, $stage);
        $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $createdDb = true;
        $admin->exec("CREATE USER $principal IDENTIFIED BY '$secret'");
        $createdUser = true;
        // A database-level GRANT treats underscores as wildcards unless escaped.
        $grantName = str_replace('_', '\\_', $name);
        $admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES ON `$grantName`.* TO $principal");
        $pdo = new PDO(str_replace(REL038_ANCHOR, $name, $dsn), $account, $secret, $options);
        $pdo->exec("SET time_zone = '+00:00'");
        requireFixture($pdo->query('SELECT DATABASE()')->fetchColumn() === $name, 'Unexpected fixture connection.');
        requireFixture(rx_database_connect($db)->query('SELECT DATABASE()')->fetchColumn() === $name,
            'Installer helper connected to a different schema.');
        return ['php' => PHP_VERSION, 'database' => $pdo->query('SELECT VERSION()')->fetchColumn()]
            + rehearsal($pdo, $stage, $db, static function (callable $probe) use ($admin, $pdo, $grantName, $principal): void {
                withCardCreateDenied($admin, $pdo, $grantName, $principal, $probe);
            });
    } finally {
        // Only drop resources after successful creation in this invocation. The named anchor stays empty.
        try {
            if ($createdUser) {
                $admin->exec("DROP USER $principal");
            }
        } finally {
            try {
                if ($createdDb) {
                    $admin->exec("DROP DATABASE `$name`");
                }
            } finally {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                    $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                }
                rmdir($stage);
            }
        }
    }
}

// REL-042 reuses the isolated installer stage and read-only schema snapshots.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

try {
    $root = dirname(__DIR__, 2);
    require_once $root . '/installer/includes/helpers.php';
    $result = runFixture($root);
    echo 'REL-039 ', json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (PDOException $error) {
    // SQL errors may contain account or credential details. Keep hosted logs synthetic.
    fwrite(STDERR, 'REL-039 database failure (SQLSTATE ' . $error->getCode() . '). Check the disposable fixture setup.' . PHP_EOL);
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, 'REL-039 ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
