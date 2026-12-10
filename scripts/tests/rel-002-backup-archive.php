<?php

declare(strict_types=1);

namespace Faoxima\Cron\Backup {
    function fopen(string $filename, string $mode)
    {
        if ($filename === ($GLOBALS['rel002Fault']['readFail'] ?? null)) {
            return false;
        }
        return \fopen($filename, $mode);
    }

    function fwrite($stream, string $data): int|false
    {
        if (!empty($GLOBALS['rel002Fault']['shortWrite'])) {
            return \fwrite($stream, substr($data, 0, 3));
        }
        return \fwrite($stream, $data);
    }

    function lstat(string $filename): array|false
    {
        $fault = $GLOBALS['rel002Fault'] ?? [];
        if ($filename === ($fault['vanishAt'] ?? null)) {
            \unlink($fault['vanishFile']);
            unset($GLOBALS['rel002Fault']['vanishAt']);
        }
        if ($filename === ($fault['unstatable'] ?? null)) {
            return false;
        }
        return \lstat($filename);
    }

    function rename(string $from, string $to): bool
    {
        $fault = $GLOBALS['rel002Fault'] ?? [];
        if ($from === ($fault['forceCopy'] ?? null) || $to === ($fault['publishFail'] ?? null)) {
            return false;
        }

        $moved = \rename($from, $to);
        if ($moved && $to === ($fault['corruptSqlAt'] ?? null)) {
            $zip = new \ZipArchive();
            if ($zip->open($to) !== true || !$zip->addFromString('backup.sql', 'SELECT 2;') || !$zip->close()) {
                throw new \LogicException('Failed to inject an equal-length SQL change');
            }
        }
        return $moved;
    }

    function copy(string $from, string $to): bool
    {
        $fault = $GLOBALS['rel002Fault'] ?? [];
        if ($from === ($fault['forceCopy'] ?? null) && isset($fault['copyResult'])) {
            \file_put_contents($to, substr(\file_get_contents($from), 0, 8));
            return $fault['copyResult'];
        }
        return \copy($from, $to);
    }
}

namespace {
    use Faoxima\Core\Bootstrap\Autoloader;
    use Faoxima\Cron\Backup\BackupRun;
    use Faoxima\Cron\Backup\BackupRuntime;

    require_once __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
    Autoloader::register();
    require_once __DIR__ . '/../../src/Core/Bootstrap/constants.php';

    if (!extension_loaded('zip')) {
        throw new RuntimeException('REL-002 regression requires the ZIP extension');
    }

    final class BackupFixtureStatement extends PDOStatement
    {
        public function __construct(private ?Closure $executeFixture = null)
        {
        }

        public function execute(?array $params = null): bool
        {
            if ($this->executeFixture !== null) {
                ($this->executeFixture)($params ?? []);
            }
            return true;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            return false;
        }

        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
        {
            return [];
        }

        public function rowCount(): int
        {
            return 1;
        }
    }

    final class BackupFixtureDb extends PDO
    {
        public array $registrations = [];
        public array $deliveryErrors = [];

        public function __construct()
        {
        }

        public function exec(string $statement): int|false
        {
            return 0;
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            return new BackupFixtureStatement();
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return new BackupFixtureStatement(function (array $params) use ($query): void {
                if (str_starts_with($query, 'INSERT INTO cron_backup_delivery')) {
                    $this->registrations[] = $params[2];
                }
                if (str_contains($query, 'last_error = \'backup_file_invalid\'')) {
                    $this->deliveryErrors[] = $params[0];
                }
            });
        }

        public function lastInsertId(?string $name = null): string|false
        {
            return '1';
        }
    }

    function telegram(string $method, array $payload): array
    {
        $GLOBALS['rel002Sends'][] = $method;
        return ['ok' => true];
    }

    function checkBackup(bool $ok, string $message): void
    {
        if (!$ok) {
            throw new LogicException($message);
        }
    }

    function expectBackupFailure(callable $work, string $expected): void
    {
        try {
            $work();
        } catch (RuntimeException $error) {
            checkBackup(str_contains($error->getMessage(), $expected), 'Unexpected backup failure: ' . $error->getMessage());
            return;
        }
        throw new LogicException('Expected backup failure: ' . $expected);
    }

    function createFixtureArchive(string $path, array $entries): void
    {
        $zip = new ZipArchive();
        checkBackup($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Open ZIP fixture');
        foreach ($entries as $name => $data) {
            checkBackup($zip->addFromString($name, $data), 'Write ZIP fixture');
        }
        checkBackup($zip->close(), 'Close ZIP fixture');
    }

    function prepareBackupFixture(string $root, string $sql, string $work, string $final, BackupFixtureDb $db): int
    {
        $run = new BackupRun();
        foreach ([
            'root' => $root, 'runtimeDir' => dirname($final), 'pdo' => $db, 'setting' => [],
            'reportThread' => null, 'occurrence' => time(),
        ] as $key => $value) {
            (new ReflectionProperty($run, $key))->setValue($run, $value);
        }
        return (new ReflectionMethod($run, 'prepareDelivery'))->invoke($run, $sql, $work, $final);
    }

    $sandbox = sys_get_temp_dir() . '/rel-002-' . bin2hex(random_bytes(6));
    mkdir($sandbox, 0700);
    $logFilePath = $sandbox . '/backup.log';
    ini_set('error_log', $sandbox . '/php-error.log');
    set_error_handler([BackupRuntime::class, 'errorHandler']);
    $GLOBALS['rel002Sends'] = [];
    $sqlText = 'SELECT 1;';

    try {
        $cases = [
            'valid-tree', 'absent-tree', 'copy-fallback', 'missing-sql', 'empty-sql', 'read-failure', 'close-failure',
            'unreadable-tree', 'wrong-tree-type', 'symlink-file', 'symlink-tree', 'archive-open',
            'copy-failure', 'truncated-copy', 'published-name-unavailable', 'same-length-sql-change',
        ];
        foreach ($cases as $case) {
            $root = $sandbox . '/' . $case;
            mkdir($root, 0700);
            $sql = $root . '/backup.sql';
            $work = $root . '/work.zip';
            $final = $root . '/backup-1-abcdef123456.zip';
            $tree = $root . '/vpnbot';
            file_put_contents($sql, $sqlText);
            if (!in_array($case, ['absent-tree', 'wrong-tree-type', 'symlink-tree'], true)) {
                mkdir($tree);
                mkdir($tree . '/empty');
                file_put_contents($tree . '/synthetic.txt', "آزمون\x00\xff");
                file_put_contents($tree . '/zero.txt', '');
            }
            $db = new BackupFixtureDb();
            $fault = [];
            $expected = match ($case) {
                'missing-sql' => 'source is missing',
                'empty-sql' => 'SQL source is empty',
                'read-failure' => 'source cannot be read',
                'close-failure' => 'could not be closed',
                'unreadable-tree' => 'directory cannot be inspected',
                'wrong-tree-type', 'symlink-tree' => 'directory is invalid',
                'symlink-file' => 'path is invalid or changed',
                'archive-open' => 'opened for writing',
                'copy-failure' => 'could not be staged',
                'truncated-copy' => 'could not be reopened',
                'published-name-unavailable' => 'could not be published',
                'same-length-sql-change' => 'failed its integrity check',
                default => null,
            };
            switch ($case) {
                case 'missing-sql':
                    unlink($sql);
                    break;
                case 'empty-sql':
                    file_put_contents($sql, '');
                    break;
                case 'read-failure':
                    $fault['readFail'] = $tree . '/synthetic.txt';
                    break;
                case 'close-failure':
                    $fault = ['vanishAt' => $tree, 'vanishFile' => $sql];
                    break;
                case 'unreadable-tree':
                    $fault['unstatable'] = $tree;
                    break;
                case 'wrong-tree-type':
                    file_put_contents($tree, '');
                    break;
                case 'symlink-file':
                    symlink($sql, $tree . '/link.sql');
                    break;
                case 'symlink-tree':
                    symlink($root . '/missing-target', $tree);
                    break;
                case 'archive-open':
                    file_put_contents($work, 'existing fixture');
                    break;
                case 'copy-fallback':
                    $fault['forceCopy'] = $work;
                    break;
                case 'copy-failure':
                case 'truncated-copy':
                    $fault = ['forceCopy' => $work, 'copyResult' => $case === 'truncated-copy'];
                    break;
                case 'published-name-unavailable':
                    $fault['publishFail'] = $final;
                    break;
                case 'same-length-sql-change':
                    $fault['corruptSqlAt'] = $final . '.part';
                    break;
            }
            $GLOBALS['rel002Fault'] = $fault;
            $GLOBALS['rxCronTaskOutcome'] = null;
            $prepare = static fn () => prepareBackupFixture($root, $sql, $work, $final, $db);
            if ($expected !== null) {
                expectBackupFailure($prepare, $expected);
                checkBackup($db->registrations === [], "$case must not register a delivery");
                checkBackup($GLOBALS['rxCronTaskOutcome']['outcome'] === 'failed', "$case must fail the cron task");
                checkBackup(!file_exists($final) && !file_exists($final . '.part'), "$case must discard the archive");
                if ($case === 'archive-open') {
                    checkBackup(file_get_contents($work) === 'existing fixture', 'Failed open must preserve an existing file');
                } else {
                    checkBackup(!file_exists($work), "$case must clean the temporary ZIP");
                }
            } else {
                checkBackup($prepare() === 1 && $db->registrations === [$final], "$case registers the verified ZIP");
                checkBackup(!file_exists($work) && !file_exists($final . '.part'), "$case leaves only the published ZIP");
                $zip = new ZipArchive();
                checkBackup($zip->open($final, ZipArchive::CHECKCONS) === true, "$case ZIP reopens");
                checkBackup($zip->getFromName('backup.sql') === $sqlText, "$case preserves SQL bytes");
                if ($case === 'absent-tree') {
                    checkBackup($zip->numFiles === 1, 'An absent vpnbot directory is optional');
                } else {
                    checkBackup($zip->numFiles === 4 && $zip->locateName('vpnbot/empty/') !== false, "$case preserves directory entries");
                    checkBackup($zip->getFromName('vpnbot/synthetic.txt') === "آزمون\x00\xff", "$case preserves file bytes");
                    checkBackup($zip->getFromName('vpnbot/zero.txt') === '', "$case preserves empty files");
                }
                $zip->close();
            }
        }

        $GLOBALS['rel002Fault'] = [];
        $artifactWork = $sandbox . '/artifact-work.zip';
        $artifactFinal = $sandbox . '/artifact-final.zip';
        createFixtureArchive($artifactWork, ['backup.sql' => $sqlText]);
        $artifactEntries = ['backup.sql' => ['size' => strlen($sqlText), 'sha256' => hash('sha256', $sqlText)]];
        $GLOBALS['rel002Fault'] = ['forceCopy' => $artifactWork, 'copyResult' => true];
        expectBackupFailure(static fn () => BackupRuntime::persistArtifact($artifactWork, $artifactFinal, $artifactEntries), 'could not be reopened');
        checkBackup(!file_exists($artifactFinal) && !file_exists($artifactFinal . '.part'), 'An interrupted artifact staging copy must not publish');
        checkBackup(is_file($artifactWork), 'An interrupted artifact copy must leave its source intact');
        $GLOBALS['rel002Fault'] = ['forceCopy' => $artifactWork];
        $artifactManifest = BackupRuntime::persistArtifact($artifactWork, $artifactFinal, $artifactEntries);
        BackupRuntime::verifyArtifact($artifactFinal, $artifactManifest);
        checkBackup(!file_exists($artifactFinal . '.part'), 'An artifact copy publishes without leaving a staging file');
        $GLOBALS['rel002Fault'] = [];

        $readonly = $sandbox . '/readonly.zip';
        createFixtureArchive($readonly, ['backup.sql' => $sqlText]);
        $zip = new ZipArchive();
        checkBackup($zip->open($readonly, ZipArchive::RDONLY) === true, 'Open read-only ZIP for add failure injection');
        expectBackupFailure(static fn () => BackupRuntime::addFileToZip($zip, $sandbox . '/valid-tree/backup.sql', 'data.sql'), 'could not add a file');
        mkdir($sandbox . '/directory-only/empty', 0700, true);
        expectBackupFailure(static fn () => BackupRuntime::addPathToZip($zip, $sandbox . '/directory-only', $sandbox), 'could not add a directory');
        $zip->close();

        $broken = $sandbox . '/queued-missing-sql.zip';
        createFixtureArchive($broken, ['vpnbot/item.txt' => 'synthetic']);
        $db = new BackupFixtureDb();
        $row = ['id' => 101, 'occurrence' => time(), 'file_path' => $broken];
        checkBackup(BackupRuntime::rxBackupDeliverySend($db, $row, [], null) === 'failed', 'A legacy queued ZIP without SQL must fail');
        $damaged = $sandbox . '/queued-damaged-tree.zip';
        createFixtureArchive($damaged, ['backup.sql' => $sqlText, 'vpnbot/item.txt' => 'original-fixture']);
        checkBackup($zip->open($damaged) === true && $zip->setCompressionName('vpnbot/item.txt', ZipArchive::CM_STORE) && $zip->close(), 'Store a fixture entry uncompressed');
        $changed = str_replace('original-fixture', 'modified-fixture', file_get_contents($damaged), $changes);
        checkBackup($changes === 1 && file_put_contents($damaged, $changed) === strlen($changed), 'Change one stored entry without updating its CRC');
        $row = ['id' => 102, 'occurrence' => time(), 'file_path' => $damaged];
        checkBackup(BackupRuntime::rxBackupDeliverySend($db, $row, [], null) === 'failed', 'A queued ZIP with a corrupt tree entry must fail');
        checkBackup($db->deliveryErrors === [101, 102] && $GLOBALS['rel002Sends'] === [], 'Invalid queued ZIPs must not be sent');
        $row['file_path'] = $readonly;
        checkBackup(BackupRuntime::rxBackupDeliverySend($db, $row, [], null) === 'sent', 'A valid queued ZIP still sends');
        checkBackup($GLOBALS['rel002Sends'] === ['sendDocument'], 'Only the valid ZIP is handed to Telegram');

        $GLOBALS['rel002Fault'] = ['shortWrite' => true];
        $partialDump = $sandbox . '/partial.sql';
        checkBackup(!BackupRuntime::createSqlDump($db, 'synthetic', $partialDump) && !file_exists($partialDump), 'A partial dump write fails and removes its file');
        checkBackup(!str_contains((string) file_get_contents($logFilePath), $sandbox), 'Backup warnings must omit local source paths');
        echo "REL-002 backup integrity passed (" . count($cases) . " build cases, artifact staging, ZIP entry failures, queued delivery and dump short write).\n";
    } finally {
        restore_error_handler();
        unset($GLOBALS['rel002Fault'], $GLOBALS['rel002Sends']);
        $paths = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sandbox, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($paths as $path) {
            if ($path->isDir() && !$path->isLink()) {
                rmdir($path->getPathname());
            } else {
                unlink($path->getPathname());
            }
        }
        rmdir($sandbox);
    }
}
