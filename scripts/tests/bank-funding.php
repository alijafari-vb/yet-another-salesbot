<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Payments\Fulfillment\Store;

require dirname(__DIR__,2).'/src/bootstrap.php';
restore_exception_handler();

function checkFunding(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function conflict(callable $fn): void
{
    try {
        $fn();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Unexpected acceptance of a mismatched bank receipt or funding review');
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root',getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');
checkFunding(preg_match('/\Ayasb_bank_[a-z0-9_]+\z/',(string)$db->query('SELECT DATABASE()')->fetchColumn()) === 1,
    'Use a disposable bank funding test database');

if (($argv[1] ?? null) === '--worker') {
    [,,$id,$receipt] = $argv;
    echo BankFunding::verify($db,21,$id,$receipt,'centre-test',140000,time());
    exit;
}

checkFunding($db->query('SHOW TABLES')->fetchColumn() === false,'Database must be empty');
$db->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $sql) $db->exec($sql);
foreach (BankFunding::schema() as $sql) $db->exec($sql);
$now = time();
$destination = ['destinationId'=>'centre-test','card'=>'4111111111111111','holder'=>'مرکز آزمایشی','maxToman'=>1_000_000];
$request = static fn (string $purpose,string $owner,array $data,?array $dest=null,?string $actor=null) =>
    Store::tx($db,fn () => BankFunding::workspace($db,21,$purpose,$owner,$actor ?? $owner,
        $dest ?? $destination,$data,0,1_000_000,$now));
$review = static fn (int $amount=140000): array =>
    ['phase'=>'review','reference'=>bin2hex(random_bytes(16)),'amount'=>$amount];
$commit = static fn (array $model,array $preview): array =>
    ['phase'=>'commit','token'=>$model['token'],'reference'=>$preview['reference']];
$verify = static fn (string $id,string $receipt,int $amount=140000,string $dest='centre-test',int $offset=2): string =>
    BankFunding::verify($db,21,$id,$receipt,$dest,$amount,$now+$offset);

$preview = $review();
$prim = $request('wallet','test-alice',$preview);
checkFunding($prim === $request('wallet','test-alice',$preview),'Repeat review did not restore the request');
checkFunding(!str_contains(json_encode($prim),$destination['card']),'Review leaked the full destination card');
$commitData = $commit($prim,$preview);
conflict(fn () => $request('wallet','test-bob',$commitData));
conflict(fn () => $request('wallet','test-alice',$commitData,['destinationId'=>'rotated']+$destination));
conflict(fn () => $verify($prim['token'],'bank:before-confirm'));
$pending = $request('wallet','test-alice',$commitData)['funding'];
checkFunding($pending['status'] === 'pending' && $pending['card'] === $destination['card'],'Confirmed destination not returned');
checkFunding($request('wallet','test-alice',$commitData)['funding'] === $pending
    && $request('wallet','test-alice',['phase'=>'read'])['funding'] === $pending,'Lost commit is not recoverable');
conflict(fn () => $request('wallet','test-alice',$review()));
conflict(fn () => $verify($pending['id'],'bank:wrong-amount',140001));
conflict(fn () => $verify($pending['id'],'bank:wrong-dest',140000,'rotated'));
conflict(fn () => $verify($pending['id'],'bank:late',140000,'centre-test',1801));

$workers = [];
for ($i=0;$i<2;$i++) {
    $proc = proc_open([PHP_BINARY,__FILE__,'--worker',$pending['id'],'bank:one-receipt'],[1=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('Unable to start a second verifier');
    $workers[] = [$proc,$pipes[1]];
}
$replies = [];
foreach ($workers as [$proc,$output]) {
    $replies[] = stream_get_contents($output);
    fclose($output);
    checkFunding(proc_close($proc) === 0,'Concurrent verifier failed');
}
sort($replies);
checkFunding($replies === ['recorded','replayed'],'Two verifiers did not converge');
checkFunding(CustomerWallet::balance($db,21,'test-alice') === 140000
    && CustomerWallet::balance($db,21,'test-bob') === 0,'Wallet credit crossed scope or was duplicated');
checkFunding($request('wallet','test-alice',['phase'=>'read'])['funding']['status'] === 'paid','Funding was not read back');
checkFunding(!Store::tx($db,fn () => BankFunding::claim($db,21,'bank:one-receipt','invoice',str_repeat('a',32))),
    'An already consumed funding receipt was accepted by invoice allocation');
conflict(fn () => $verify($pending['id'],'bank:another-receipt'));

SellerCredit::configure($db,22,0,false);
SellerCredit::configure($db,23,0,false);
$preview = $review(20000);
$agent = $request('agency','22',$preview,actor:'owner22');
$agentCommit = $commit($agent,$preview);
conflict(fn () => $request('agency','23',$agentCommit,actor:'owner23'));
conflict(fn () => $request('agency','22',$agentCommit,actor:'former-owner22'));
$agency = $request('agency','22',$agentCommit,actor:'owner22')['funding'];
Store::tx($db,fn () => BankFunding::claim($db,21,'bank:invoice-first','invoice',str_repeat('c',32)));
conflict(fn () => $verify($agency['id'],'bank:invoice-first',20000));
conflict(fn () => $verify($agency['id'],'bank:one-receipt',20000));
$db->exec("CREATE TRIGGER stop_funding BEFORE UPDATE ON checkout_bank_funding FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback'");
try {
    $verify($agency['id'],'bank:agency-receipt',20000);
    throw new RuntimeException('Injected posting failure was ignored');
} catch (PDOException $error) {
    checkFunding($error->getCode() === '45000','Unexpected posting failure type');
} finally {
    $db->exec('DROP TRIGGER stop_funding');
}
checkFunding(SellerCredit::statement($db,22)['prepaidToman'] === 0
    && (int)$db->query("SELECT COUNT(*) FROM checkout_bank_receipt_claim WHERE payment_id='bank:agency-receipt'")->fetchColumn() === 0,
    'Failed funding left a claim or a credit behind');
checkFunding($verify($agency['id'],'bank:agency-receipt',20000) === 'recorded'
    && $verify($agency['id'],'bank:agency-receipt',20000) === 'replayed','Agency replay failed');
$statement = SellerCredit::statement($db,22);
checkFunding($statement['prepaidToman'] === 20000 && $statement['outstandingToman'] === 0 && $statement['reconciled']
    && SellerCredit::statement($db,23)['prepaidToman'] === 0 && CustomerWallet::balance($db,21,'test-alice') === 140000,
    'Agency funding changed the wrong ledger or did not reconcile');
echo "Bank funding passed: scoped review, frozen destination, concurrent once, amount/expiry checks, invoice conflict, atomic rollback and two ledgers.\n";
