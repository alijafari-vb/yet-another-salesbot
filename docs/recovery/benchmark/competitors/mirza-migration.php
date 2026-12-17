<?php
declare(strict_types=1);

$source = $argv[1];
$database = $argv[2];
if (!in_array($database, ['r059_mirza_pin', 'r059_mirza_head'], true)) {
    throw new RuntimeException('Use a disposable benchmark database.');
}
$pdo = new PDO("mysql:host=localhost;dbname=$database;charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
require $source . '/db/Schema.php';
foreach (['invoice', 'payment_report', 'service_other', 'user'] as $name) {
    $def = require $source . "/db/tables/$name.php";
    $pdo->exec("CREATE TABLE `$name` ({$def['create']}) " . ($def['options'] ?? Schema::DEFAULT_OPTIONS));
}
$pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Status,notifctions) VALUES
    ('purchase-1','42','fixture-service','unpaid','{}'), ('previous-1','42','previous-service','active','{}')");
$pdo->exec("INSERT INTO payment_report (id_user,id_order,id_invoice,payment_Status,time,price) VALUES
    ('42','p-buy','getconfigafterpay|fixture-service','Unpaid','0','25000'),
    ('42','p-volume','getextravolumeuser|fixture-service%10','waiting','0','25000'),
    ('42','p-closed','getconfigafterpay|previous-service','paid','0','25000')");
$schema = new Schema($pdo);
$link = require $source . '/db/migrations/013_id_payment_link.php';
$backfill = require $source . '/db/migrations/014_id_payment_legacy_backfill.php';
for ($run = 0; $run < 2; $run++) {
    $link($pdo, $schema);
    $backfill($pdo, $schema);
    $purchase = $pdo->query("SELECT id_payment FROM invoice WHERE id_invoice='purchase-1'")->fetchColumn();
    $previous = $pdo->query("SELECT id_payment FROM invoice WHERE id_invoice='previous-1'")->fetchColumn();
    $volume = $pdo->query("SELECT COUNT(*) FROM service_other WHERE id_payment='p-volume' AND type='extra_user'")->fetchColumn();
    if ($purchase !== 'p-buy' || $previous !== null || (int) $volume !== 1) {
        throw new RuntimeException('Backfill or replay changed the expected links.');
    }
}
$keys = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('fk_invoice_payment_report','fk_service_other_payment_report')")->fetchColumn();
if ($keys !== 2) {
    throw new RuntimeException('The two payment foreign keys were not created.');
}
echo json_encode(['purchase_linked'=>true,'active_untouched'=>true,'volume_rows_after_replay'=>1,'payment_foreign_keys'=>$keys]), "\n";
