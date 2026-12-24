<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\SellerEnrollment;
use Faoxima\Api\Runtime\SellerReview;

if (PHP_SAPI !== 'cli' || !preg_match('/^mysql:host=127\.0\.0\.1;dbname=yasb_seller_[a-z0-9_]+;charset=utf8mb4$/D', getenv('FAOXIMA_TEST_DSN') ?: '')) {
    exit(1);
}
require dirname(__DIR__, 3) . '/src/bootstrap.php';
$db = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'));
[, $action, $owner, $ref, $arg, $barrier] = array_pad($argv, 6, '');
$reviewers = json_decode(getenv('YASB_SELLER_REVIEWERS'), true, flags: JSON_THROW_ON_ERROR);
if ($action === 'setup') {
    $db->prepare('INSERT INTO admin (id_admin, username) VALUES (?, ?), (?, ?)')
        ->execute(['9101', $reviewers[0], '9102', $reviewers[1]]);
    exit;
}
if ($action === 'fund') {
    $db->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),?,'disabled')")
        ->execute([$owner, $owner]);
    $db->prepare('INSERT INTO seller_application_credit (account_id,source_id,balance_toman) VALUES (UNHEX(?),21,?)')
        ->execute([$owner, $ref]);
    exit;
}
if ($action === 'unauthorized') {
    foreach ([[21, 'fixture-admin'], [22, $reviewers[0]]] as [$source, $admin]) {
        try {
            SellerReview::decide($db, $source, $ref, 'approve', 'آزمایشی', $admin);
            throw new RuntimeException('Unexpected review permission');
        } catch (DomainException) {
        }
    }
    exit;
}
if ($action === 'verify') {
    // Read committed effects through an independent connection, including absent effects on failure.
    $empty = $arg === 'empty';
    $granted = (int) ($arg === 'approved');
    $returned = in_array($arg, ['rejected', 'withdrawn'], true);
    $expect = static function (string $sql, array $expected) use ($db, $owner): void {
        $q = $db->prepare($sql);
        $q->execute([$owner]);
        if ($q->fetchAll(PDO::FETCH_NUM) !== $expected) {
            throw new RuntimeException("Unexpected review effects: $sql");
        }
    };
    $db->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    $expect('SELECT balance_toman FROM seller_application_credit WHERE source_id=21 AND account_id=UNHEX(?)',
        [[$empty ? '1199' : ($returned ? '2500' : '1300')]]);
    $expect('SELECT HEX(id), state, fee_toman FROM seller_review WHERE account_id=UNHEX(?)',
        $empty ? [] : [[$ref, $arg, '1200']]);
    $entries = $empty ? [] : [['debit', '1200']];
    if ($returned) $entries[] = ['refund', '1200'];
    $expect('SELECT e.kind,e.amount_toman FROM seller_review_entry e JOIN seller_review r ON r.id=e.review_id
        WHERE r.account_id=UNHEX(?) ORDER BY CAST(e.kind AS CHAR)', $entries);
    $expect('SELECT HEX(a.id), HEX(d.application_id), HEX(m.account_id) FROM seller_application a
        LEFT JOIN seller_shop_draft d ON d.application_id=a.id LEFT JOIN seller_draft_member m ON m.application_id=a.id
        WHERE a.account_id=UNHEX(?)', $granted ? [[$ref, $ref, strtoupper($owner)]] : []);
    exit;
}
if ($barrier !== '') {
    // Neither writer may start before both have independent SQL connections.
    $gate = getenv('YASB_SELLER_FIXTURE_PATH') . '/race-' . $barrier;
    touch($gate . $arg);
    $deadline = microtime(true) + 10;
    while (!is_file($gate . (1 - (int) $arg))) {
        if (microtime(true) > $deadline) throw new RuntimeException('Missing second writer');
        usleep(1000);
    }
}
$account = ['id' => $owner, 'revision' => 1];
$policy = ['source' => 21, 'terms' => 'manual-v1', 'sample' => 54000, 'manual' => true, 'fee' => 1200];
try {
    if ($action === 'apply') {
        echo SellerEnrollment::transact($db, $account, $policy, 'seller-apply', [])['reference'];
        exit;
    }
    if ($action === 'withdraw') {
        $result = SellerEnrollment::transact($db, $account, $policy, 'seller-withdraw', ['reference' => $ref]);
        if ($result['state'] !== 'withdrawn') throw new RuntimeException('Wrong withdrawal state');
    } else {
        SellerReview::decide($db, 21, $ref, $action, 'بررسی آزمایشی', $reviewers[(int) $arg]);
    }
    echo 'ok';
} catch (DomainException) {
    echo 'conflict';
}
