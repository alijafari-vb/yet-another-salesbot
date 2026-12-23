<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentRequests;
use Faoxima\Admin\Users\UserDirectory;
use Faoxima\Admin\Web\Pages\FinancialRequestIndex;
use Faoxima\Admin\Web\Pages\PaymentRequest;
use Faoxima\Admin\Web\Pages\ShopsettingsRequestHelpers as Shop;
use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Cron\Monitoring\PanelHealth;
use Faoxima\Payments\Fulfillment\Schema;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function denied(callable $action): void
{
    try { $action(); } catch (DomainException) { return; }
    throw new RuntimeException('Expected obsolete or unfunded operation to be rejected');
}
$pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance BIGINT, User_Status VARCHAR(20), agent VARCHAR(5), expire BIGINT)");
$pdo->exec("INSERT INTO user VALUES ('1',500000,'active','f',NULL),('2',-150000,'active','n2',NULL),('3',-1000,'block','f',NULL)");
check(UserDirectory::summary($pdo) === [3,1,2,500000,150000], 'Wallet cards use positive balances and representative debt');
[, $debt] = UserDirectory::page($pdo, '', 'agent_debt');
[, $resellers] = UserDirectory::page($pdo, '', 'agent_debt', 'n2');
[, $customers] = UserDirectory::page($pdo, '', 'agent_debt', 'f');
check(array_column($resellers, 'id') === ['2'] && $customers === [], 'Role and debt filters compose');
check(array_column($debt, 'id') === ['2'], 'Representative debt opens only the corresponding accounts');
check(str_contains(Pagination::fx_pager_html(2, 2, 6, 1, 'users.php'), '۶ تا ۶ از ۶'), 'Final page range');

$pdo->exec('CREATE TABLE setting (agentreqprice VARCHAR(20))');
$pdo->exec("INSERT INTO setting VALUES ('50000')");
$pdo->exec("CREATE TABLE Requestagent (id VARCHAR(40) PRIMARY KEY, username VARCHAR(80), time VARCHAR(40), Description VARCHAR(500), status VARCHAR(16), type VARCHAR(16))");
$pdo->exec("CREATE TABLE wallet_ledger (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10), amount BIGINT, balance_after BIGINT, category VARCHAR(50), description VARCHAR(400), id_order VARCHAR(60), ref_table VARCHAR(50), ref_id VARCHAR(100))");
$token = AgentRequests::submit($pdo, '1','sample','مرحله اول','tg1');
check($token !== null && AgentRequests::submit($pdo,'1','sample','تکرار','tg1') === null, 'Replay of new application');
$pdo->exec("UPDATE setting SET agentreqprice='90000'");
AgentRequests::decide($pdo,'1',$token,'reject','web:owner');
$balance = static fn () => (int)$pdo->query("SELECT Balance FROM user WHERE id='1'")->fetchColumn();
check($balance() === 500000, 'Refund uses original 50,000 after tariff changes to 90,000');
denied(fn () => AgentRequests::decide($pdo,'1',$token,'reject','telegram:2'));
check(AgentRequests::submit($pdo,'1','sample','تکرار','tg1') === null, 'Closed application cannot be charged again on redelivery');
$next = AgentRequests::submit($pdo,'1','sample','مرحله دوم','tg2');
denied(fn () => AgentRequests::decide($pdo,'1',$token,'accept','web:owner'));
AgentRequests::decide($pdo,'1',$next,'accept','telegram:2');
check($balance() === 410000 && (int)$pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 3, 'Debits, single refund and final acceptance');
$pdo->exec("INSERT INTO Requestagent VALUES ('3','old','1700000000','قدیمی','waiting','None')");
$old = AgentRequests::legacyToken('3','1700000000');
denied(fn () => AgentRequests::decide($pdo,'3',$old,'reject','web:owner'));
AgentRequests::decide($pdo,'3',$old,'reject','web:owner',1000,'یادداشت قدیمی شماره ۵');
check((int)$pdo->query("SELECT Balance FROM user WHERE id='3'")->fetchColumn() === 0, 'Legacy refund requires documented amount');
denied(fn () => AgentRequests::submit($pdo,'3','old','ناکافی','tg3'));
$pdo->exec("UPDATE user SET agent='f' WHERE id='1'");
$pdo->exec("CREATE TRIGGER fail_ledger BEFORE INSERT ON wallet_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
try {AgentRequests::submit($pdo,'1','sample','rollback','tg4'); throw new LogicException('Expected ledger failure');}
catch (RuntimeException $error) { check($error->getMessage() === 'Agent fee ledger failed','Ledger failure is propagated'); }
check($balance() === 410000 && $pdo->query("SELECT status FROM Requestagent WHERE id='1'")->fetchColumn() === 'accept', 'Failed ledger rolls back application and wallet');
$pdo->exec('DROP TRIGGER fail_ledger');

$pdo->exec('CREATE TABLE Payment_report (id INT PRIMARY KEY, id_order VARCHAR(80), id_user VARCHAR(40), id_invoice VARCHAR(40), time VARCHAR(30), Payment_Method VARCHAR(40), payment_Status VARCHAR(40))');
$pdo->exec('CREATE TABLE cancel_service (id INT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(80), id_invoice VARCHAR(40), resolved_at VARCHAR(30), status VARCHAR(20))');
$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(40), time_sell VARCHAR(40), Status VARCHAR(40))');
$insert = $pdo->prepare("INSERT INTO Payment_report VALUES (?,?,'1','x','1700000000',?,?)");
$pdo->beginTransaction();
for ($i=1; $i<=1010; $i++) $insert->execute([$i,'pay-'.$i,$i===1?'cart to cart':'gateway',$i===1?'reject':'paid']);
$pdo->commit();
$pdo->exec("INSERT INTO cancel_service VALUES (1,'1','ali','refA',NULL,'waiting')");
$pdo->exec("INSERT INTO invoice VALUES ('refB','2','mehdi','1710000000','nm_refund_pending')");
$all = ['active'=>false];
$r = FinancialRequestIndex::page($pdo,'','receipt','reject',$all,1,true);
check($r['total'] === 1 && $r['tokens'] === ['pr:1'], 'Oldest financial request survives type and status filters');
$r = FinancialRequestIndex::page($pdo,'','','',$all,300);
check($r['total'] === 1012 && $r['page'] === 203 && count($r['references']) === 2, 'Accurate cross-source totals and final page');
$r = FinancialRequestIndex::page($pdo,'','refund','wait',['active'=>true,'from'=>1,'to'=>time()],1);
check($r['total'] === 0, 'Undated legacy requests cannot match an explicit date interval');
$pdo->exec("ALTER TABLE cancel_service ADD COLUMN requested_at BIGINT UNSIGNED NULL, ADD COLUMN request_kind VARCHAR(12) DEFAULT 'refund'");
$pdo->exec('UPDATE cancel_service SET requested_at = 1700000000 WHERE id=1');
$r = FinancialRequestIndex::page($pdo,'','refund','wait',['active'=>true,'from'=>1699999999,'to'=>1700000000],1);
check($r['total'] === 1 && $r['references'][0]['ref'] === '1', 'A new pending refund remains visible in its submission date filter');
$pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(40) PRIMARY KEY, value VARCHAR(20))");
$pdo->exec("INSERT INTO shopSetting VALUES ('one','off'),('two','off')");
$groups = [['fields'=>array_map(static fn ($n) => ['type'=>'toggle','name'=>$n,'on'=>'on','off'=>'off'],['one','two'])]];
$post = ['revision'=>Shop::revision($groups,['one'=>'off','two'=>'off']),'f_one'=>'on','f_two'=>'on'];
$pdo->exec("CREATE TRIGGER fail_shop BEFORE UPDATE ON shopSetting FOR EACH ROW BEGIN IF NEW.Namevalue='two' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
try { Shop::fx_shop_save_settings($pdo,$groups,$post); throw new LogicException('Expected update to fail'); } catch (PDOException) {}
check((int)$pdo->query("SELECT COUNT(*) FROM shopSetting WHERE value='on'")->fetchColumn() === 0, 'No partial save after second field fails');
$pdo->exec('DROP TRIGGER fail_shop');
check(Shop::fx_shop_save_settings($pdo,$groups,$post) === 2, 'Atomic shop save');
denied(fn () => Shop::fx_shop_save_settings($pdo,$groups,$post));
check(PanelHealth::sampleState(['checked_at'=>1000,'reachable'=>1],1901)==='stale' && PanelHealth::sampleState(['checked_at'=>null],1901)==='waiting', 'Old and missing observations');

$page = array_map(static fn ($id) => ['id' => $id], range(2, 10));
check(PaymentRequest::purchaseLinks($pdo, $page) === [], 'Existing payment pages work without the fulfillment table');
$pdo->exec(Schema::tableDdl());
$pdo->exec("INSERT INTO invoice VALUES ('demo-order-a','1','ali','1710000000','active'), ('demo-order-b','2','ali','1710000000','active')");
$record = $pdo->prepare('INSERT INTO payment_fulfillment (id_order,payment_report_id,operation_type,state,result_state,created_at,updated_at) VALUES (?,?,?,?,?,1,1)');
$completed = '{"invoice_id":"demo-order-a"}';
$record->execute(['pay-2', 2, 'getconfigafterpay', 'completed', $completed]);
$record->execute(['pay-3', 3, 'getconfigafterpay', 'completed', '{"invoice_id":"demo-order-b"}']);
$record->execute(['pay-4', 4, 'getconfigafterpay', 'manual_review', $completed]);
$record->execute(['pay-5', 5, 'getextenduser', 'completed', $completed]);
$record->execute(['pay-6', 7, 'getconfigafterpay', 'completed', $completed]);
$record->execute(['PAY-8', 8, 'getconfigafterpay', 'completed', $completed]);
$record->execute(['pay-9', 9, 'getconfigafterpay', 'completed', '{"invoice_id":"DEMO-order-a"}']);
$record->execute(['pay-10', 10, 'getconfigafterpay', 'completed', 'invalid snapshot']);
$record->execute(['pay-11', 11, 'getconfigafterpay', 'completed', $completed]);
check(PaymentRequest::purchaseLinks($pdo, $page) === [2 => 'demo-order-a'], 'Only exact, completed purchases for the matching owner and current page link to an order');
echo "Admin financial decisions, archive, wallet directory, settings conflicts, freshness and verified orders passed.\n";

require __DIR__ . '/fixtures/main-agent-enrollment.php';
