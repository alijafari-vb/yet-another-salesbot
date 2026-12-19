<?php
/** Synthetic-only integration check: a restricted DB account cannot set another definer. */
declare(strict_types=1);

$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (!preg_match('/^mysql:host=127\.0\.0\.1;dbname=faoxima_staging_definer_normalization;charset=utf8mb4$/D', $dsn)) {
    throw new RuntimeException('Run this test only against its disposable CI schema');
}
$root = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$user = 'yasb_fixture_' . bin2hex(random_bytes(6));
$password = bin2hex(random_bytes(16));
$account = "'{$user}'@'%'";
$created = false;
$work = sys_get_temp_dir() . '/yasb-definer-fixture-' . bin2hex(random_bytes(8));
if (!mkdir($work, 0700)) {
    throw new RuntimeException('Unable to allocate fixture workspace');
}
try {
    $operator = file_get_contents(__DIR__ . '/../staging/operator-task.sh');
    if (!is_string($operator) || !preg_match("/<<'YASB_NORMALIZER'\\n(.*?)\\nYASB_NORMALIZER\\n/s", $operator, $match)) {
        throw new RuntimeException('Pinned normalizer missing');
    }
    file_put_contents($work . '/normalizer.py', $match[1] . "\n");
    $root->exec("CREATE USER {$account} IDENTIFIED BY '{$password}'");
    $created = true;
    $root->exec("GRANT ALL PRIVILEGES ON `faoxima_staging_definer_normalization`.* TO {$account}");
    $db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $ddl = "CREATE DEFINER='fictional_account'@'localhost' SQL SECURITY DEFINER VIEW fixture_definer_view AS SELECT 73 AS marker;\n";
    try {
        $db->exec($ddl);
        throw new RuntimeException('Restricted account unexpectedly created foreign definer');
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1227) {
            throw $e;
        }
    }
    $input = str_repeat("-- synthetic\n", 54) . $ddl;
    file_put_contents($work . '/fixture.sql.gz', gzencode($input));
    $proc = proc_open(['python3', '-I', $work . '/normalizer.py', $work . '/fixture.sql.gz'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start normalizer');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    $expected = str_replace("'fictional_account'@'localhost'", 'CURRENT_USER', $input);
    if ($rc !== 0 || $errors !== '' || $output !== $expected) {
        throw new RuntimeException('Normalized view fixture mismatch');
    }
    $db->exec($output);
    $owner = $db->query("SELECT DEFINER FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='fixture_definer_view'")->fetchColumn();
    if ($owner !== $db->query('SELECT CURRENT_USER()')->fetchColumn() || (int)$db->query('SELECT marker FROM fixture_definer_view')->fetchColumn() !== 73) {
        throw new RuntimeException('Normalized stored-object ownership or behavior mismatch');
    }
    $db->exec('DROP VIEW fixture_definer_view');
    $db = null;
    echo "Synthetic definer: 1227 reproduced; normalized scoped account and view behavior verified.\n";
} finally {
    $root->exec('DROP VIEW IF EXISTS fixture_definer_view');
    if ($created) {
        $root->exec("DROP USER {$account}");
    }
    foreach (['fixture.sql.gz', 'normalizer.py'] as $name) {
        if (is_file($work . '/' . $name)) {
            unlink($work . '/' . $name);
        }
    }
    rmdir($work);
}
