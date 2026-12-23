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
$policy['offers'] = json_decode(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'), true, flags: JSON_THROW_ON_ERROR)['alpha']['offers'];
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
// A04.05: resume a brand saved by the old client, then retry from a second connection.
$reader = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
$read = static fn () => SellerEnrollment::transact($reader, $account, $policy, 'seller', []);
$live = static function () use ($reader): array {
    $rows = [];
    foreach (['checkout_draft', 'checkout_seller_invoice', 'checkout_seller_payment', 'checkout_seller_delivery',
        'checkout_seller_delivery_intent', 'checkout_seller_credit', 'checkout_seller_credit_hold',
        'checkout_loyalty_entry', 'seller_application_credit', 'seller_review_entry'] as $table) {
        $rows[$table] = $reader->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $rows;
};
$before = $live();
$slug = $result['setup']['slug'] ?? '';
if ($slug === '' || $read()['brand'] !== $save['brand']) throw new RuntimeException('Legacy draft lost');
$trial = ['revision' => '2', 'slug' => $slug];
$reject(fn () => $run('seller-trial', $trial));
$product = ['revision' => '2', 'brand' => $save['brand'], 'step' => 'product',
    'offer' => 'standard', 'price' => '', 'renewal' => ''];
$partial = $run('seller-setup', $product);
if ($partial['setup']['step'] !== 'product' || $partial['setup']['price'] !== ''
    || $partial !== $read() || $partial !== $run('seller-setup', $product)) {
    throw new RuntimeException('Incomplete product did not resume idempotently');
}
$preview = ['revision' => $partial['revision'], 'step' => 'preview', 'price' => '91000', 'renewal' => '47000'] + $product;
$preview += ['theme' => 'forest', 'guide' => 'راهنمای خرید', 'headline' => 'خوش آمدید'];
foreach ([['theme' => 'unknown'], ['headline' => str_repeat('آ', 65)], ['guide' => '<em>'], ['revision' => '2'], ['offer' => 'missing'], ['price' => ''], ['price' => '53999'],
    ['renewal' => '27999'], ['price' => '1000000001'], ['renewal' => '1000000001']] as $invalid) {
    $reject(fn () => $run('seller-setup', $invalid + $preview));
}
if ($read() !== $partial) throw new RuntimeException('Invalid preview changed saved progress');
$ready = $run('seller-setup', $preview);
$trial['revision'] = $ready['revision'];
$reject(fn () => $run('seller-trial', ['slug' => $slug . 'x'] + $trial));
$reject(fn () => $run('seller-trial', ['revision' => $partial['revision']] + $trial));
$reject(fn () => SellerEnrollment::transact($db, $account, ['source' => 22] + $policy, 'seller-trial', $trial));
$changed = $policy;
$changed['offers']['standard']['wholesalePrice']++;
$reject(fn () => SellerEnrollment::transact($db, $account, $changed, 'seller-trial', $trial));
$tested = $run('seller-trial', $trial);
$receipt = $tested['setup']['receipt'];
if (!$receipt || $receipt['appearance']['theme'] !== 'forest' || (int) $receipt['price'] !== 91000 || (int) $receipt['renewal'] !== 47000
    || $receipt['cost'] !== 54000 || $receipt['renewalCost'] !== 28000 || $tested['setup']['slug'] !== $slug
    || $tested !== $run('seller-trial', $trial) || (int) $reader->query('SELECT COUNT(*) FROM seller_trial')->fetchColumn() !== 1) {
    throw new RuntimeException('Repeated trial changed its receipt or charges');
}
// The destination is still closed to web logins. A failed publish cannot reserve it.
$reject(fn () => $run('seller-publish', $trial + ['receipt' => $receipt['id']]));
if ((int) $reader->query('SELECT COUNT(*) FROM seller_publication')->fetchColumn() !== 0
    || (int) $reader->query('SELECT COUNT(*) FROM seller_membership WHERE tenant_id=23')->fetchColumn() !== 0) {
    throw new RuntimeException('An unavailable destination was bound');
}
foreach (SellerEnrollment::schema() as $sql) $db->exec($sql);
if ($tested !== $read() || $before !== $live()) throw new RuntimeException('Trial or migration affected live checkout');
$renamed = $run('seller-save', ['revision' => $tested['revision'], 'brand' => 'نام جدید']);
if ($read()['setup']['receipt'] !== null || $renamed['setup']['slug'] !== $slug) {
    throw new RuntimeException('Legacy rename left a stale receipt or changed the address');
}
$resumed = $run('seller-setup', ['revision' => $renamed['revision'], 'brand' => $renamed['brand']] + $preview);
$trial['revision'] = $resumed['revision'];
$edit = ['revision' => $resumed['revision'], 'brand' => 'تغییر غیرمجاز'] + $preview;
$db->prepare('INSERT INTO seller_membership (application_id, suspended) VALUES (UNHEX(?),1)
    ON DUPLICATE KEY UPDATE suspended=1')->execute([$resumed['reference']]);
if ($read()['membership']['status'] !== 'suspended') throw new RuntimeException('Suspension lost');
$reject(fn () => $run('seller-trial', $trial));
$db->prepare('UPDATE seller_membership SET suspended=0, expires_at=? WHERE application_id=UNHEX(?)')
    ->execute([time() - 1, $resumed['reference']]);
if ($read()['membership']['status'] !== 'expired') throw new RuntimeException('Expiry lost');
$reject(fn () => $run('seller-trial', $trial));
$db->prepare('UPDATE seller_membership SET expires_at=NULL WHERE application_id=UNHEX(?)')->execute([$resumed['reference']]);
if ($read() !== $resumed) throw new RuntimeException('Suspension changed draft or allowed a write');
$db->prepare('UPDATE seller_draft_member SET revoked_at=UTC_TIMESTAMP(6) WHERE account_id=UNHEX(?)')->execute([$account['id']]);
foreach (['seller', 'seller-apply', 'seller-save'] as $action) {
    $reject(fn () => $run($action, $save));
}
$reject(fn () => $run('seller-setup', $edit));
$reject(fn () => $run('seller-trial', $trial));
