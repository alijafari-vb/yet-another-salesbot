<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\SellerEnrollment;

if (PHP_SAPI !== 'cli' || !preg_match('/^mysql:host=127\.0\.0\.1;dbname=yasb_seller_[a-z0-9_]+;charset=utf8mb4$/D', getenv('FAOXIMA_TEST_DSN') ?: '')) {
    exit(1);
}
require dirname(__DIR__, 3) . '/src/bootstrap.php';
$db = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
$account = ['id' => $argv[2], 'revision' => 1];
$policy = SellerEnrollment::policy(getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN'), 'alpha', 21);
$run = static fn ($action, $data = []) => SellerEnrollment::transact($db, $account, $policy, $action, $data);
if ($argv[1] === 'setup') {
    $db->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),?,'disabled')")
        ->execute([$account['id'], $account['id']]);
    // Reapplying additive migrations must keep existing data.
    foreach (SellerEnrollment::schema() as $sql) $db->exec($sql);
    exit;
}
if ($argv[1] === 'apply') {
    echo $run('seller-apply')['reference'];
    exit;
}
$reject = static function (callable $attempt): void {
    try {
        $attempt();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Unexpected draft access');
};
foreach (['seller_application', 'seller_shop_draft', 'seller_draft_member'] as $table) {
    if ((int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn() !== 1) {
        throw new RuntimeException('Expected exactly one row in ' . $table);
    }
}
$save = ['brand' => 'نمونه', 'revision' => '1'];
$result = $run('seller-save', $save);
if ($result['revision'] !== '2' || $run('seller-save', $save) !== $result) {
    throw new RuntimeException('Lost retry');
}
$reject(fn () => $run('seller-save', ['brand' => 'قدیمی', 'revision' => '1']));
$reject(fn () => SellerEnrollment::transact($db, array_replace($account, ['revision' => 2]), $policy, 'seller', []));
$db->prepare('UPDATE seller_draft_member SET revoked_at=UTC_TIMESTAMP(6) WHERE account_id=UNHEX(?)')->execute([$account['id']]);
foreach (['seller', 'seller-apply', 'seller-save'] as $action) {
    $reject(fn () => $run($action, $save));
}
