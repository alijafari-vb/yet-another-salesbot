<?php

namespace Faoxima\Cron\Backup;

use PDO;
use CURLFile;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

final class BackupRuntime
{
    public static function logMessage($level, $message, $context = [])
    {
        global $logFilePath;
        $levels = ['DEBUG' => 0, 'INFO' => 1, 'WARNING' => 2, 'ERROR' => 3, 'CRITICAL' => 4];
        $currentLevel = defined('LOG_LEVEL') ? LOG_LEVEL : 'INFO';
        if ($levels[$level] < $levels[$currentLevel]) {
            return;
        }
        $timestamp = date('Y-m-d H:i:s');
        $contextString = !empty($context) ? ' | Context: ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) : '';
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
        $caller = isset($backtrace[1]) ? $backtrace[1] : $backtrace[0];
        $file = isset($caller['file']) ? basename($caller['file']) : 'unknown';
        $line = isset($caller['line']) ? $caller['line'] : 0;
        $logEntry = sprintf(
            "[%s] [%s] [%s:%d] %s%s\n",
            $timestamp,
            strtoupper($level),
            $file,
            $line,
            $message,
            $contextString
        );
        @file_put_contents($logFilePath, $logEntry, FILE_APPEND | LOCK_EX);
        error_log(strip_tags($logEntry));
    }

    public static function logException(Throwable $e, $additionalContext = [])
    {
        $context = array_merge([
            'exception_class' => get_class($e),
            'message' => $e->getMessage(),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ], $additionalContext);
        self::logMessage('ERROR', 'Exception occurred: ' . $e->getMessage(), $context);
    }

    public static function shutdownHandler()
    {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            self::logMessage('CRITICAL', 'Fatal Error: ' . $error['message'], [
                'type' => $error['type'],
                'file' => $error['file'],
                'line' => $error['line'],
            ]);
        }
    }

    public static function errorHandler($errno, $errstr, $errfile, $errline)
    {
        if (!(error_reporting() & $errno)) {
            return false;
        }
        $errorTypes = [
            E_ERROR => 'ERROR',
            E_WARNING => 'WARNING',
            E_PARSE => 'PARSE',
            E_NOTICE => 'NOTICE',
            E_CORE_ERROR => 'CORE_ERROR',
            E_CORE_WARNING => 'CORE_WARNING',
            E_COMPILE_ERROR => 'COMPILE_ERROR',
            E_COMPILE_WARNING => 'COMPILE_WARNING',
            E_USER_ERROR => 'USER_ERROR',
            E_USER_WARNING => 'USER_WARNING',
            E_USER_NOTICE => 'USER_NOTICE',
            E_STRICT => 'STRICT',
            E_RECOVERABLE_ERROR => 'RECOVERABLE_ERROR',
            E_DEPRECATED => 'DEPRECATED',
            E_USER_DEPRECATED => 'USER_DEPRECATED',
        ];
        $errorType = isset($errorTypes[$errno]) ? $errorTypes[$errno] : 'UNKNOWN';
        self::logMessage('ERROR', sprintf('[%s] %s', $errorType, $errstr), [
            'file' => $errfile,
            'line' => $errline,
            'error_code' => $errno,
        ]);
        return false;
    }

    public static function isExecAvailable()
    {
        static $canExec;
        if ($canExec !== null) {
            return $canExec;
        }
        if (!function_exists('exec')) {
            $canExec = false;
            return $canExec;
        }
        $disabledFunctions = ini_get('disable_functions');
        if (!empty($disabledFunctions)) {
            $disabledList = array_map('trim', explode(',', $disabledFunctions));
            if (in_array('exec', $disabledList, true)) {
                $canExec = false;
                return $canExec;
            }
        }
        $canExec = true;
        return $canExec;
    }

    public static function rxExecWithDeadline(string $command, float $deadline, string $stdoutFile, string $stderrFile): int
    {
        if (!function_exists('proc_open')) {
            return 1;
        }
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];
        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return 1;
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            @fclose($pipes[0]);
        }
        $exitCode = 1;
        while (true) {
            $status = proc_get_status($process);
            if (!is_array($status) || empty($status['running'])) {
                $exitCode = isset($status['exitcode']) ? (int) $status['exitcode'] : 0;
                break;
            }
            if (microtime(true) >= $deadline) {
                @proc_terminate($process, 9);
                usleep(200000);
                $status = proc_get_status($process);
                if (is_array($status) && !empty($status['running'])) {
                    @proc_terminate($process, 9);
                }
                $exitCode = 124;
                break;
            }
            usleep(100000);
        }
        $closeCode = @proc_close($process);
        if ($exitCode === 0 && $closeCode !== 0 && $closeCode !== -1) {
            $exitCode = $closeCode;
        }
        return $exitCode;
    }

    public static function runMysqldumpWithFallback($dbhost, $usernamedb, $passworddb, $dbname, $tmpDump, $tmpDumpErr, ?float $deadline = null)
    {
        $baseArgs = sprintf(
            '-h %s -u %s --no-tablespaces %s',
            escapeshellarg((string)($dbhost !== '' ? $dbhost : 'localhost')),
            escapeshellarg((string)$usernamedb),
            escapeshellarg((string)$dbname)
        );
        $envPrefix = sprintf('MYSQL_PWD=%s', escapeshellarg((string)$passworddb));

        $attempts = [
            sprintf('%s mysqldump %s', $envPrefix, $baseArgs),
            sprintf('%s mysqldump --ssl-mode=DISABLED %s', $envPrefix, $baseArgs),
            sprintf('%s mysqldump --ssl=0 %s', $envPrefix, $baseArgs),
        ];
        if ($deadline === null) {
            $deadline = microtime(true) + 240;
        }

        $lastOutput = [];
        $lastReturnVar = 1;
        $lastStderr = '';

        foreach ($attempts as $command) {
            if (microtime(true) >= $deadline) {
                break;
            }
            @unlink($tmpDump);
            @unlink($tmpDumpErr);
            $return_var = self::rxExecWithDeadline($command, $deadline, $tmpDump, $tmpDumpErr);
            $stderrOutput = is_file($tmpDumpErr) ? (string) @file_get_contents($tmpDumpErr) : '';
            $lastOutput = [];
            $lastReturnVar = $return_var;
            $lastStderr = $stderrOutput;

            if ($return_var === 0 && file_exists($tmpDump) && filesize($tmpDump) > 0) {
                return ['success' => true, 'output' => $lastOutput, 'return_var' => $return_var, 'stderr' => $stderrOutput];
            }
        }

        @unlink($tmpDump);
        return ['success' => false, 'output' => $lastOutput, 'return_var' => $lastReturnVar, 'stderr' => $lastStderr];
    }

    public static function createSqlDump(?PDO $pdo, $databaseName, $filePath, ?float $deadline = null)
    {
        if (!($pdo instanceof PDO)) {
            self::logMessage('ERROR', 'createSqlDump: PDO connection is not available');
            return false;
        }
        if ($deadline === null) {
            $deadline = microtime(true) + 240;
        }
        if (microtime(true) >= $deadline) {
            self::logMessage('ERROR', 'Backup dump deadline already expired');
            return false;
        }
        $handle = @fopen($filePath, 'w');
        if ($handle === false) {
            self::logMessage('ERROR', 'Unable to open dump file for writing');
            return false;
        }
        $complete = false;
        $ownsSnapshot = false;
        try {
            $header = sprintf("-- Database: `%s`\n-- Generated at: %s\n\nSET FOREIGN_KEY_CHECKS=0;\n\n", $databaseName, date('c'));
            self::writeDumpChunk($handle, $header);

            // START TRANSACTION would implicitly commit an existing transaction.
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Backup dump requires a connection without an active transaction');
            }
            self::checkDumpDeadline($deadline);
            // Change the next transaction only, keeping the connection's session defaults.
            if ($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false) {
                throw new RuntimeException('Unable to set backup snapshot isolation');
            }
            $ownsSnapshot = true;
            if ($pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY') === false || !$pdo->inTransaction()) {
                throw new RuntimeException('Unable to start backup snapshot');
            }

            self::checkDumpDeadline($deadline);
            $tablesStmt = $pdo->query('SHOW TABLES');
            while ($tableRow = $tablesStmt->fetch(PDO::FETCH_NUM)) {
                self::checkDumpDeadline($deadline);
                $tableName = $tableRow[0];
                $createStmt = $pdo->query("SHOW CREATE TABLE `{$tableName}`");
                $createData = $createStmt->fetch(PDO::FETCH_ASSOC);
                if (!isset($createData['Create Table'])) {
                    continue;
                }
                self::writeDumpChunk($handle, "DROP TABLE IF EXISTS `{$tableName}`;\n");
                self::writeDumpChunk($handle, $createData['Create Table'] . ";\n\n");
                self::checkDumpDeadline($deadline);
                $dataStmt = $pdo->query("SELECT * FROM `{$tableName}`");
                $rowCount = 0;
                while ($row = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
                    if (($rowCount % 100) === 0) {
                        self::checkDumpDeadline($deadline);
                    }
                    $rowCount++;
                    $columns = [];
                    $values = [];
                    foreach ($row as $column => $value) {
                        $columns[] = '`' . str_replace('`', '``', $column) . '`';
                        if ($value === null) {
                            $values[] = 'NULL';
                        } else {
                            $values[] = $pdo->quote($value);
                        }
                    }
                    $insertLine = sprintf(
                        "INSERT INTO `%s` (%s) VALUES (%s);\n",
                        $tableName,
                        implode(', ', $columns),
                        implode(', ', $values)
                    );
                    self::writeDumpChunk($handle, $insertLine);
                }
                self::writeDumpChunk($handle, "\n");
            }
            self::checkDumpDeadline($deadline);
            if (!$pdo->inTransaction()) {
                throw new RuntimeException('Backup snapshot ended before the dump was complete');
            }
            self::writeDumpChunk($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
            if (!@fflush($handle) || !@fclose($handle)) {
                throw new RuntimeException('Backup dump could not be flushed and closed');
            }
            self::checkDumpDeadline($deadline);
            $complete = true;
        } catch (Throwable $throwable) {
            self::logMessage('ERROR', 'Backup dump failed', ['exception_class' => $throwable::class]);
        } finally {
            unset($dataStmt, $createStmt, $tablesStmt);
            if ($ownsSnapshot) {
                try {
                    if ($pdo->inTransaction() && !$pdo->rollBack()) {
                        throw new RuntimeException('Unable to end backup snapshot');
                    }
                } catch (Throwable $throwable) {
                    $complete = false;
                    self::logMessage('ERROR', 'Backup snapshot cleanup failed', ['exception_class' => $throwable::class]);
                }
            }
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if ($complete && microtime(true) >= $deadline) {
                $complete = false;
                self::logMessage('ERROR', 'Backup dump deadline expired during snapshot cleanup');
            }
            if (!$complete) {
                @unlink($filePath);
            }
        }
        return $complete;
    }

    private static function checkDumpDeadline(float $deadline): void
    {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('backup_deadline_exceeded');
        }
    }

    private static function writeDumpChunk($handle, string $chunk): void
    {
        if (@fwrite($handle, $chunk) !== strlen($chunk)) {
            throw new RuntimeException('Backup dump write was incomplete');
        }
    }

    /** @return array{size: int, sha256: string} */
    public static function addFileToZip(ZipArchive $zip, string $path, string $entry): array
    {
        $expected = self::digestFile($path);
        if (!@$zip->addFile($path, $entry)) {
            throw new RuntimeException('Backup archive could not add a file');
        }
        return $expected;
    }

    /** @return array{size: int, sha256: string} */
    private static function digestFile(string $path): array
    {
        clearstatcache(true, $path);
        $source = @lstat($path);
        if ($source === false || ($source['mode'] & 0170000) !== 0100000 || @realpath($path) !== $path) {
            throw new RuntimeException('Backup source is missing or is not a regular file');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Backup source cannot be read');
        }
        try {
            $opened = fstat($stream);
            clearstatcache(true, $path);
            if ($opened === false || $opened['dev'] !== $source['dev'] || $opened['ino'] !== $source['ino']
                || @realpath($path) !== $path) {
                throw new RuntimeException('Backup source changed while opening');
            }
            $hash = hash_init('sha256');
            $bytes = @hash_update_stream($hash, $stream);
            if ($bytes !== $source['size'] || !feof($stream)) {
                throw new RuntimeException('Backup source read was incomplete');
            }
            return ['size' => $bytes, 'sha256' => hash_final($hash)];
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, array{size: int, sha256: string}|null> */
    public static function addPathToZip(ZipArchive $zip, string $path, string $basePath): array
    {
        $prefix = rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($path, $prefix) || @realpath($path) !== $path || !is_dir($path)) {
            throw new RuntimeException('Backup source directory is invalid');
        }
        $entries = [];
        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($files as $file) {
                $filePath = $file->getPathname();
                clearstatcache(true, $filePath);
                if (!str_starts_with($filePath, $path . DIRECTORY_SEPARATOR) || @realpath($filePath) !== $filePath || $file->isLink()) {
                    throw new RuntimeException('Backup source path is invalid or changed');
                }
                $relative = substr($filePath, strlen($prefix));
                if (str_contains($relative, '\\')) {
                    throw new RuntimeException('Backup archive entry name is invalid');
                }
                $entry = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
                if ($file->isDir()) {
                    if (!@$zip->addEmptyDir($entry)) {
                        throw new RuntimeException('Backup archive could not add a directory');
                    }
                    $entries[$entry . '/'] = null;
                } else {
                    $entries[$entry] = self::addFileToZip($zip, $filePath, $entry);
                }
            }
        } catch (\UnexpectedValueException) {
            throw new RuntimeException('Backup directory traversal failed');
        }
        return $entries;
    }

    public static function persistArchive(string $zipFile, string $destination, array $entries): void
    {
        self::publishArchive($zipFile, $destination, $entries, false);
    }

    /** Publish within an owned directory and return the detached manifest for the verified ZIP. */
    public static function persistArtifact(string $zipFile, string $destination, array $entries): BackupArtifactManifest
    {
        return self::publishArchive($zipFile, $destination, $entries, true);
    }

    /** Verify a stable file in an owned directory against an independently supplied manifest. */
    public static function verifyArtifact(string $path, BackupArtifactManifest $manifest): void
    {
        $actual = self::digestFile($path);
        if ($actual['size'] !== $manifest->archive['size'] || !hash_equals($manifest->archive['sha256'], $actual['sha256'])) {
            throw new RuntimeException('Backup artifact does not match the manifest archive digest');
        }
        self::verifyArchive($path, $manifest->entries);
    }

    private static function publishArchive(
        string $zipFile,
        string $destination,
        array $entries,
        bool $withManifest
    ): ?BackupArtifactManifest
    {
        $staged = $destination . '.part';
        if (@lstat($destination) !== false || @lstat($staged) !== false) {
            throw new RuntimeException('Backup archive destination is occupied');
        }
        try {
            if (!@rename($zipFile, $staged) && !@copy($zipFile, $staged)) {
                throw new RuntimeException('Backup archive could not be staged');
            }
            $manifest = $withManifest ? new BackupArtifactManifest(self::digestFile($staged), $entries) : null;
            self::verifyArchive($staged, $manifest?->entries ?? $entries);
            if (@lstat($destination) !== false || !@rename($staged, $destination)) {
                throw new RuntimeException('Backup archive could not be published');
            }
            return $manifest;
        } finally {
            if (is_file($staged) && !@unlink($staged)) {
                self::logMessage('ERROR', 'Backup archive staging file could not be removed');
            }
        }
    }

    public static function verifyArchive(string $path, ?array $entries = null): void
    {
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Backup archive is not a regular file');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Backup archive verification requires ZipArchive');
        }
        $zip = new ZipArchive();
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Backup archive could not be reopened');
        }
        try {
            $sql = $zip->statName('backup.sql');
            if ($sql === false || $sql['size'] <= 0) {
                throw new RuntimeException('Backup archive has no usable SQL entry');
            }
            if ($entries === null) {
                // Queue rows store a file path, so check the CRC of each stored entry.
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $stat = $zip->statIndex($index);
                    if ($stat === false) {
                        throw new RuntimeException('Backup archive entry cannot be inspected');
                    }
                    if (!str_ends_with($stat['name'], '/') || $stat['size'] !== 0) {
                        self::verifyEntry($zip, $stat, 'crc32b', sprintf('%08x', $stat['crc']));
                    }
                }
            } else {
                if ($zip->numFiles !== count($entries)) {
                    throw new RuntimeException('Backup archive entry count differs from the source');
                }
                foreach ($entries as $name => $expected) {
                    $stat = $zip->statName($name);
                    if ($stat === false || $stat['size'] !== ($expected['size'] ?? 0)) {
                        throw new RuntimeException('Backup archive entry is missing or has the wrong length');
                    }
                    if ($expected !== null) {
                        self::verifyEntry($zip, $stat, 'sha256', $expected['sha256']);
                    }
                }
            }
        } finally {
            $closed = @$zip->close();
        }
        if (!$closed) {
            throw new RuntimeException('Backup archive verification could not close the file');
        }
    }

    private static function verifyEntry(ZipArchive $zip, array $stat, string $algorithm, string $expected): void
    {
        $stream = @$zip->getStreamIndex($stat['index']);
        if ($stream === false) {
            throw new RuntimeException('Backup archive entry cannot be read');
        }
        try {
            $hash = hash_init($algorithm);
            $bytes = @hash_update_stream($hash, $stream);
            if ($bytes !== $stat['size'] || !feof($stream) || !hash_equals($expected, hash_final($hash))) {
                throw new RuntimeException('Backup archive entry failed its integrity check');
            }
        } finally {
            fclose($stream);
        }
    }

    public static function rxBackupDeliveryEnsure(PDO $pdo): bool
    {
        static $ready = false;
        if ($ready) {
            return true;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS cron_backup_delivery (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                occurrence BIGINT UNSIGNED NOT NULL DEFAULT 0,
                state VARCHAR(16) NOT NULL DEFAULT 'pending',
                attempts INT NOT NULL DEFAULT 0,
                next_attempt_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
                file_path VARCHAR(512) NOT NULL DEFAULT '',
                chat_id VARCHAR(64) NOT NULL DEFAULT '',
                thread_id BIGINT NULL DEFAULT NULL,
                last_error VARCHAR(255) NULL DEFAULT NULL,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_backup_state_next (state, next_attempt_at),
                KEY idx_backup_occurrence (occurrence)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $ready = true;
            return true;
        } catch (Throwable $e) {
            self::logException($e, ['function' => 'rxBackupDeliveryEnsure']);
            return false;
        }
    }

    public static function rxBackupDeliverySend(PDO $pdo, array $row, $setting, $reportbackup): string
    {
        $id = (int) ($row['id'] ?? 0);
        $now = time();
        if ($id <= 0) {
            return 'failed';
        }
        if (!\Faoxima\Cron\Runtime\TaskState::rx_cron_catchup_allowed((int) ($row['occurrence'] ?? 0), $now)) {
            $expire = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'failed', next_attempt_at = 0, last_error = 'catchup_window_elapsed', updated_at = NOW() WHERE id = ? AND state = 'pending'");
            $expire->execute([$id]);
            return 'failed';
        }
        $claim = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'sending', attempts = attempts + 1, last_error = NULL, updated_at = NOW() WHERE id = ? AND state = 'pending' AND attempts < 5 AND next_attempt_at <= ?");
        $claim->execute([$id, $now]);
        if ($claim->rowCount() !== 1) {
            return 'busy';
        }
        $filePath = (string) ($row['file_path'] ?? '');
        if ($filePath === '' || !is_file($filePath) || @filesize($filePath) <= 0) {
            $fail = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'failed', next_attempt_at = 0, last_error = 'backup_file_missing', updated_at = NOW() WHERE id = ? AND state = 'sending'");
            $fail->execute([$id]);
            return 'failed';
        }
        try {
            self::verifyArchive($filePath);
        } catch (RuntimeException $error) {
            self::logMessage('ERROR', $error->getMessage(), ['delivery_id' => $id]);
            $fail = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'failed', next_attempt_at = 0, last_error = 'backup_file_invalid', updated_at = NOW() WHERE id = ? AND state = 'sending'");
            $fail->execute([$id]);
            return 'failed';
        }
        $attempts = (int) ($row['attempts'] ?? 0) + 1;
        $sendResult = telegram('sendDocument', [
            'chat_id' => (string) ($row['chat_id'] ?? ($setting['Channel_Report'] ?? '')),
            'parse_mode' => 'HTML',
            'message_thread_id' => $row['thread_id'] ?? $reportbackup,
            'document' => new CURLFile($filePath),
            'caption' => "📦 خروجی دیتابیس ربات اصلی\n\nبرای حمایت از این پروژه، لطفاً در گیت‌هاب به آن ستاره (Star) دهید.\n⭐ https://github.com/Mmd-Amir/Faoxima",
            '_rx_curl_timeout' => 30,
            '_rx_no_network_retry' => true,
        ]);
        $ok = is_array($sendResult) && ($sendResult['ok'] ?? false) === true;
        if ($ok) {
            $done = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'sent', last_error = NULL, next_attempt_at = 0, updated_at = NOW() WHERE id = ? AND state = 'sending'");
            $done->execute([$id]);
            if (is_file($filePath)) {
                @unlink($filePath);
            }
            return 'sent';
        }
        $errorCode = is_array($sendResult) ? (int) ($sendResult['error_code'] ?? 0) : 0;
        $description = is_array($sendResult) ? substr((string) ($sendResult['description'] ?? 'no response'), 0, 200) : 'no response';
        if ($errorCode === 429) {
            $retryAfter = is_array($sendResult) ? max(60, (int) ($sendResult['parameters']['retry_after'] ?? 900)) : 900;
            $state = $attempts >= 5 ? 'failed' : 'pending';
            $next = $state === 'pending' ? $now + $retryAfter : 0;
        } elseif ($errorCode >= 400) {
            $state = $attempts >= 3 ? 'failed' : 'pending';
            $next = $state === 'pending' ? $now + 900 : 0;
        } else {
            $state = 'uncertain';
            $next = $now + 1800;
        }
        $update = $pdo->prepare("UPDATE cron_backup_delivery SET state = ?, next_attempt_at = ?, last_error = ?, updated_at = NOW() WHERE id = ? AND state = 'sending'");
        $update->execute([$state, $next, $description, $id]);
        self::logMessage('ERROR', 'Telegram sendDocument for DB backup failed', [
            'state' => $state,
            'error_code' => $errorCode,
            'description' => $description,
            'attempts' => $attempts,
        ]);
        return $state;
    }

    public static function rxBackupDeliveryProcess(PDO $pdo, $setting, $reportbackup, float $deadline): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'uncertain' => 0, 'pending' => 0];
        if (!self::rxBackupDeliveryEnsure($pdo)) {
            return $stats;
        }
        $now = time();
        try {
            $expire = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'failed', next_attempt_at = 0, last_error = 'catchup_window_elapsed', updated_at = NOW() WHERE state = 'pending' AND occurrence < ?");
            $expire->execute([$now - \Faoxima\Cron\Runtime\TaskState::rx_cron_catchup_seconds()]);
            $old = $pdo->prepare("SELECT id, file_path FROM cron_backup_delivery WHERE state IN ('sent','failed','superseded') AND updated_at < FROM_UNIXTIME(?) LIMIT 100");
            $old->execute([$now - 2592000]);
            $oldIds = [];
            foreach ($old->fetchAll(PDO::FETCH_ASSOC) as $oldRow) {
                $oldPath = (string) ($oldRow['file_path'] ?? '');
                if ($oldPath !== '' && is_file($oldPath) && preg_match('/^backup-[0-9]+-[a-f0-9]+\.zip$/', basename($oldPath))) {
                    @unlink($oldPath);
                }
                $oldIds[] = (int) $oldRow['id'];
            }
            if ($oldIds) {
                $pdo->exec('DELETE FROM cron_backup_delivery WHERE id IN (' . implode(',', $oldIds) . ')');
            }
            $stale = $pdo->prepare("UPDATE cron_backup_delivery SET state = 'uncertain', next_attempt_at = ?, last_error = 'delivery_interrupted', updated_at = NOW() WHERE state = 'sending' AND updated_at < FROM_UNIXTIME(?)");
            $stale->execute([$now + 300, $now - 600]);
            $stmt = $pdo->prepare("SELECT * FROM cron_backup_delivery WHERE state = 'pending' AND attempts < 5 AND next_attempt_at <= ? ORDER BY id ASC LIMIT 3");
            $stmt->execute([$now]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            self::logException($e, ['function' => 'rxBackupDeliveryProcess']);
            return $stats;
        }
        foreach ($rows as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }
            try {
                $state = self::rxBackupDeliverySend($pdo, $row, $setting, $reportbackup);
            } catch (Throwable $e) {
                self::logException($e, ['function' => 'rxBackupDeliverySend']);
                $state = 'uncertain';
            }
            if (isset($stats[$state])) {
                $stats[$state]++;
            }
        }
        return $stats;
    }
}
