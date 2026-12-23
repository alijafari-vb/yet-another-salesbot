<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentRequests;
use Faoxima\Telegram\Gateway\AgentNotices;
use Faoxima\Api\Runtime\MainAgentEnrollment;
use Faoxima\Api\Runtime\SellerEnrollment;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Orders\Checkout\StorefrontIdentityLink;

// Extend the existing main-bot finance fixture and exercise both entry points on one wallet.
foreach ([...StorefrontAccounts::schema(), ...StorefrontIdentityLink::schema()] as $ddl) $pdo->exec($ddl);
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS={"primary":{"sellerId":21,"botToken":"101:fixture"}}');
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["77001","77002","77003"]}');
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40) PRIMARY KEY, rule VARCHAR(40))");
$pdo->exec("INSERT INTO admin VALUES ('77001','administrator'),('77002','support'),('77003','administrator'),('77004','administrator')");
check(AgentNotices::enabled('primary', ['primaryMiniApp' => true]) &&
    !AgentNotices::enabled('seller', ['primaryMiniApp' => true]) && !AgentNotices::enabled('primary', []),
    'Agent notices require the authorized primary peer');
check(AgentNotices::pending($pdo) === [], 'Existing installations without the queue');
$pdo->exec("ALTER TABLE user ADD username VARCHAR(40)");
$pdo->exec("INSERT INTO user VALUES ('44001',300000,'active','f',NULL,'representative')");
$pdo->exec("ALTER TABLE setting ADD statusagentrequest VARCHAR(32) DEFAULT 'onrequestagent'");
$pdo->exec("UPDATE setting SET agentreqprice='50000'");
$owner = bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),?,'disabled')")
    ->execute([$owner, $owner]);
$web = StorefrontAccounts::customer($pdo, 21, $owner);
$account = ['id' => $owner, 'revision' => 1];
$policy = ['source' => 21, 'manual' => true, 'agentScope' => [21, 'primary', '101']];
$read = static fn () => SellerEnrollment::transact($pdo, $account, $policy, 'seller', []);
$apply = static fn ($offer) => SellerEnrollment::transact($pdo, $account, $policy, 'seller-apply',
    ['description' => 'آزمایش درخواست', 'terms' => $offer['terms'], 'fee' => (string) $offer['fee']]);
$balance = static fn () => (int) $pdo->query("SELECT Balance FROM user WHERE id='44001'")->fetchColumn();
$pdo->prepare("INSERT INTO checkout_identity_link VALUES (21,'primary','101',?,'44001',?)")->execute([$web, time()]);
check($read()['state'] === 'agent-link', 'History alone cannot authorize a reseller application');
$pdo->prepare("INSERT INTO storefront_auth_grant VALUES (UNHEX(?),21,'primary','101',?,'44001',UNHEX(?),NOW())")
    ->execute([bin2hex(random_bytes(16)), $web, $owner]);
$other = ['agentScope' => [21, 'primary', '102']] + $policy;
check(SellerEnrollment::transact($pdo, $account, $other, 'seller', [])['state'] === 'agent-link', 'Scope mismatch');
$offer = $read();
check($offer['fee'] === 50000 && $offer['sufficient'], 'Main wallet quote');
$pdo->exec("UPDATE setting SET statusagentrequest='off'");
check($read()['state'] === 'agent-closed', 'Closed main enrollment');
denied(fn () => $apply($offer));
$pdo->exec("UPDATE setting SET statusagentrequest='onrequestagent',agentreqprice='60000'");
denied(fn () => $apply($offer));
$offer = $read();
$pdo->exec("CREATE TRIGGER fail_agent_notice BEFORE INSERT ON agent_request_notice FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='notice fixture'");
try {
    $apply($offer);
    throw new RuntimeException('Expected notice failure');
} catch (PDOException $error) {
    check($error->getCode() === '45000', 'Only the injected insert failure is expected');
}
$pdo->exec('DROP TRIGGER fail_agent_notice');
check($balance() === 300000 && $read() === $offer && !AgentNotices::pending($pdo), 'Alert failure rolls back the debit and request');
// Reproduce a changed snapshot after the finance row was written, before the wallet debit.
$pdo->exec('SET @agent_conflict=1');
$pdo->exec("CREATE TRIGGER agent_conflict BEFORE UPDATE ON user FOR EACH ROW BEGIN
    IF @agent_conflict=1 THEN SET @agent_conflict=0;
        SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1020, MESSAGE_TEXT='changed snapshot';
    END IF; END");
check($apply($offer)['state'] === 'agent-pending' && $apply($offer)['state'] === 'agent-pending', 'Web retry');
$pdo->exec('DROP TRIGGER agent_conflict');
check(AgentRequests::submit($pdo, '44001', 'sample', 'duplicate', 'tg1') === null && $balance() === 240000,
    'Web then Telegram charges once');
$queued = AgentNotices::pending($pdo);
check(count($queued) === 2, 'One notice per approved administrator despite application retry');
$chatNotice = static fn ($chat) => $pdo->query("SELECT CONCAT('agent:',LOWER(HEX(notice_id))) FROM agent_request_notice
    WHERE chat_id=$chat AND state='pending' ORDER BY updated_at DESC LIMIT 1")->fetchColumn();
$first = $chatNotice(77001);
$second = $chatNotice(77003);
check(in_array($first, $queued, true) && in_array($second, $queued, true), 'Both approved recipients included');
$pdo->exec("UPDATE admin SET rule='support' WHERE id_admin='77003'");
check(AgentNotices::claim($pdo, $second) === null, 'Revoked admin cannot receive an old alert');
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["77002"]}');
check(AgentNotices::claim($pdo, $first) === null, 'Removed tester cannot receive an old alert');
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["77001","77003"]}');
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS={"primary":{"sellerId":21,"botToken":"102:fixture"}}');
check(AgentNotices::claim($pdo, $first) === null, 'Wrong primary bot');
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS={"primary":{"sellerId":21,"botToken":"101:fixture"}}');
$notice = AgentNotices::claim($pdo, $first);
check(array_keys($notice) === ['claim','chatId','kind'] && $notice['chatId'] === 77001 && $notice['kind'] === 'agent',
    'Only routing fields leave the core');
check(AgentNotices::claim($pdo, $first) === null, 'No second send while outcome is unknown');
check(!AgentNotices::ack($pdo, $first, str_repeat('0', 32), 'sent'), 'Only matching claim can complete');
check(AgentNotices::ack($pdo, $first, $notice['claim'], 'review') && !AgentNotices::ack($pdo, $first, $notice['claim'], 'sent'),
    'Uncertain delivery requires manual review');
$token = $pdo->query("SELECT token FROM agent_request_finance WHERE user_id='44001'")->fetchColumn();
AgentRequests::decide($pdo, '44001', $token, 'reject', 'telegram:2');
$pdo->exec("UPDATE admin SET rule='administrator' WHERE id_admin='77003'");
check(AgentNotices::pending($pdo) === [] && AgentNotices::claim($pdo, $second) === null, 'Resolved application no longer notifies');
check($balance() === 300000 && $read()['rejected'], 'Bot rejection restores main balance');
denied(fn () => $apply($offer));
$offer = $read();
$mini = static fn () => MainAgentEnrollment::miniApp($pdo, '44001', false, []);
$submitMini = static fn ($quote) => MainAgentEnrollment::miniApp($pdo, '44001', true,
    ['description' => 'آزمایش مینی‌اپ', 'terms' => $quote['terms'], 'fee' => (string) $quote['fee']]);
$quote = $mini();
check($offer['fee'] === $quote['fee'] && $offer['terms'] !== $quote['terms'], 'Shared fee with channel-specific confirmation');
denied(fn () => $submitMini($offer));
check($submitMini($quote)['state'] === 'agent-pending' && $submitMini($quote) === $read(), 'Mini App retry visible on web');
check($apply($offer)['state'] === 'agent-pending' && $balance() === 240000, 'Mini App then web charges once');
check(AgentRequests::submit($pdo, '44001', 'sample', 'duplicate', 'tg-mini') === null, 'Bot observes Mini App request');
$miniQueue = AgentNotices::pending($pdo);
check(count($miniQueue) === 2 && !array_intersect($miniQueue, $queued), 'New Mini App generation has fresh notices');
$sent = AgentNotices::claim($pdo, $miniQueue[0]);
check(AgentNotices::ack($pdo, $miniQueue[0], $sent['claim'], 'sent') && AgentNotices::claim($pdo, $miniQueue[0]) === null,
    'Delivered alert never repeats');
$miniToken = $pdo->query("SELECT token FROM agent_request_finance WHERE user_id='44001' AND outcome='waiting'")->fetchColumn();
AgentRequests::decide($pdo, '44001', $miniToken, 'reject', 'web:owner');
denied(fn () => $submitMini($quote));
check($mini()['rejected'] && $balance() === 300000, 'Web rejection invalidates old Mini App quote and refunds');
$offer = $read();
$token = AgentRequests::submit($pdo, '44001', 'sample', 'from bot', 'tg2');
check(AgentNotices::pending($pdo) === [], 'Native bot already sends its own notifications');
check($apply($offer)['state'] === 'agent-pending' && $balance() === 240000, 'Telegram then web charges once');
AgentRequests::decide($pdo, '44001', $token, 'accept', 'web:owner');
check($mini() === $read() && $read()['level'] === 'n', 'Existing main role');
denied(fn () => $apply($offer));
$pdo->exec("UPDATE user SET agent='n2',expire=1 WHERE id='44001'");
check($mini() === $read() && $read()['level'] === 'n2' && $read()['expired'], 'Expiry before cron');
$pdo->exec("UPDATE user SET expire=NULL WHERE id='44001'");
check(!$read()['expired'], 'Renewal reflects immediately');
$pdo->exec("UPDATE user SET User_Status='block' WHERE id='44001'");
denied($read);
$pdo->exec("DELETE FROM checkout_identity_link WHERE telegram_customer='44001'");
check($read()['state'] === 'agent-link', 'Disconnect removes access');
denied(fn () => $apply($offer));
foreach (['seller_review', 'seller_application', 'seller_application_credit'] as $table) {
    check(!(int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(), 'No duplicate ' . $table);
}
echo "Shared main-agent role, application, refund, retry and disconnection passed.\n";

// A previous web review must not hide an existing main role or permit a second debit.
$pdo->exec("UPDATE user SET User_Status='active',agent='f' WHERE id='44001'");
$pdo->prepare("INSERT INTO checkout_identity_link VALUES (21,'primary','101',?,'44001',?)")->execute([$web, time()]);
$pdo->prepare("INSERT INTO storefront_auth_grant VALUES (UNHEX(?),21,'primary','101',?,'44001',UNHEX(?),NOW())")
    ->execute([bin2hex(random_bytes(16)), $web, $owner]);
putenv('YASB_MANUAL_SELLER={"origin":"https://main.example.test","channel":"primary","seller":21,"wholesaleToman":54000,"feeToman":1200,"faoximaBotId":"101"}');
$oldPolicy = ['source' => 21, 'terms' => 'manual-v1', 'sample' => 54000, 'manual' => true, 'fee' => 1200];
$pdo->prepare('INSERT INTO seller_application_credit VALUES (UNHEX(?),21,2500)')->execute([$owner]);
$priorOffer = $read();
$priorMini = $mini();
$priorBalance = $balance();
$pending = SellerEnrollment::transact($pdo, $account, $oldPolicy, 'seller-apply', []);
check(($read()['legacyReview']['reference'] ?? '') === $pending['reference']
    && $read()['state'] === 'agent-review' && $mini()['state'] === 'agent-review', 'Pending web fee must block another application');
denied(fn () => $apply($priorOffer));
denied(fn () => $submitMini($priorMini));
denied(fn () => AgentRequests::submit($pdo, '44001', 'sample', 'duplicate', 'tg-legacy'));
check($balance() === $priorBalance, 'No additional debit');
$pdo->exec("UPDATE user SET agent='n2' WHERE id='44001'");
check($read()['level'] === 'n2' && $read()['legacyReview']['state'] === 'pending', 'Pending local request and live main role coexist');
$pdo->exec("UPDATE user SET User_Status='block' WHERE id='44001'");
check($read() === ['state' => 'agent-closed', 'legacyReview' => $read()['legacyReview']]
    && $read()['legacyReview']['reference'] === $pending['reference'], 'Blocked main user exposes only local review');
denied($mini);
denied(fn () => $apply($priorOffer));
$withdraw = static fn ($ref) => SellerEnrollment::transact($pdo, $account, $policy, 'seller-withdraw', ['reference' => $ref]);
denied(fn () => $withdraw(str_repeat('0', 32)));
foreach ([1, 2] as $_) check($withdraw($pending['reference'])['state'] === 'withdrawn', 'Legacy withdrawal retry');
denied($read);
$pdo->exec("UPDATE user SET User_Status='active' WHERE id='44001'");
check($read() === $mini() && $balance() === $priorBalance
    && (int) $pdo->query('SELECT balance_toman FROM seller_application_credit')->fetchColumn() === 2500
    && (int) $pdo->query("SELECT COUNT(*) FROM seller_review_entry WHERE kind='refund'")->fetchColumn() === 1,
    'Only the original local credit receives one refund');

// An existing paid approval remains a local record, even when a new main role is granted later.
foreach (\Faoxima\Orders\Checkout\SellerMembership::schema() as $sql) $pdo->exec($sql);
$second = bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),?,'disabled')")
    ->execute([$second, $second]);
$pdo->prepare("INSERT INTO seller_application_credit VALUES (UNHEX(?),21,2500)")->execute([$second]);
$pdo->exec("INSERT INTO user VALUES ('44002',300000,'active','f',NULL,'older')");
$oldWeb = StorefrontAccounts::customer($pdo, 21, $second);
$pdo->prepare("INSERT INTO checkout_identity_link VALUES (21,'primary','101',?,'44002',?)")->execute([$oldWeb, time()]);
$pdo->prepare("INSERT INTO storefront_auth_grant VALUES (UNHEX(?),21,'primary','101',?,'44002',UNHEX(?),NOW())")
    ->execute([bin2hex(random_bytes(16)), $oldWeb, $second]);
$oldAccount = ['id' => $second, 'revision' => 1];
$legacy = SellerEnrollment::transact($pdo, $oldAccount, $oldPolicy, 'seller-apply', []);
$pdo->exec("ALTER TABLE admin ADD username VARCHAR(40)");
$pdo->exec("UPDATE admin SET username='owner' WHERE id_admin='77001'");
putenv('YASB_SELLER_REVIEWERS=["owner"]');
\Faoxima\Api\Runtime\SellerReview::decide($pdo, 21, $legacy['reference'], 'approve', 'پذیرش قدیمی', 'owner');
$old = static fn ($action = 'seller', $data = []) => SellerEnrollment::transact($pdo, $oldAccount, $policy, $action, $data);
$miniOld = static fn () => MainAgentEnrollment::miniApp($pdo, '44002', false, []);
check($old()['state'] === 'agent-review' && $old()['legacyDraft'] && !isset($old()['setup'])
    && $miniOld() === ['state' => 'agent-review'], 'Paid legacy approval needs reconciliation, not a second fee or role');
check($read() === $mini(), 'Other account remains isolated');
denied(fn () => AgentRequests::submit($pdo, '44002', 'older', 'repeat', 'legacy-bot'));
denied(fn () => $old('seller-apply', $priorOffer));
foreach (['seller-save','seller-setup','seller-publish','seller-restore','seller-trial','seller-register-card'] as $action) {
    denied(fn () => $old($action));
}
$pdo->exec("UPDATE user SET agent='n',expire=1 WHERE id='44002'");
check($old()['level'] === 'n' && $old()['expired'] && $miniOld()['expired'], 'Live role supersedes the old draft');
$pdo->exec("UPDATE seller_draft_member SET revoked_at=NOW() WHERE application_id=UNHEX('{$legacy['reference']}')");
check(!isset($old()['legacyDraft']) && $old()['level'] === 'n', 'Local revocation leaves the primary role alone');
$pdo->exec("DELETE FROM checkout_identity_link WHERE telegram_customer='44002'");
check($old()['state'] === 'agent-link' && !isset($old()['level']), 'Disconnected web session loses the main role');
check((int) $pdo->query("SELECT Balance FROM user WHERE id='44002'")->fetchColumn() === 300000
    && (int) $pdo->query("SELECT balance_toman FROM seller_application_credit WHERE account_id=UNHEX('$second')")->fetchColumn() === 1300
    && (int) $pdo->query('SELECT COUNT(*) FROM seller_shop_draft')->fetchColumn() === 1,
    'Historical approval, separate balances and original draft retained');
echo "Legacy pending, single local refund, paid approval, expiry, revocation and isolation passed.\n";

// A free draft has no outstanding fee and cannot grant a main role.
$pdo->exec("UPDATE user SET agent='f' WHERE id='44001'");
$pdo->beginTransaction();
SellerEnrollment::grant($pdo, bin2hex(random_bytes(16)), $owner, 21, 'free-prepaid-v1', 54000);
$pdo->commit();
$pdo->exec("UPDATE user SET User_Status='block' WHERE id='44001'");
check($read()['state'] === 'agent-closed' && $read()['legacyDraft'] && !isset($read()['terms']),
    'Local owner keeps draft history when the main account is blocked');
$pdo->exec("UPDATE user SET User_Status='active' WHERE id='44001'");
$freeOffer = $read();
check($freeOffer['state'] === 'agent-eligible' && $freeOffer['legacyDraft'] && !isset($freeOffer['setup']),
    'Free draft keeps main enrollment available');
$freeMini = $mini();
check($apply($freeOffer)['state'] === 'agent-pending' && $submitMini($freeMini)['state'] === 'agent-pending'
    && $balance() === $priorBalance - $freeOffer['fee'], 'Free draft and two channels charge once');
$freeToken = $pdo->query("SELECT token FROM agent_request_finance WHERE user_id='44001' AND outcome='waiting'")->fetchColumn();
AgentRequests::decide($pdo, '44001', $freeToken, 'reject', 'web:owner');
check($balance() === $priorBalance && $read()['legacyDraft']
    && (int) $pdo->query('SELECT COUNT(*) FROM seller_shop_draft')->fetchColumn() === 2, 'Refund leaves drafts intact');
echo "Free draft, main enrollment and single refund passed.\n";
