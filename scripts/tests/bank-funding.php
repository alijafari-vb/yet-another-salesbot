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

if (($argv[1] ?? null) === '--settle-parts') {
    echo BankFunding::settleParts($db,21,$argv[2],140000,time());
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
conflict(fn () => BankFunding::verify($db,21,$pending['id'],'bank:not-held','centre-test',140000,$now+2,resolveLate:true));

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

$lateInput = $review();
$latePreview = $request('wallet','test-late',$lateInput);
$lateId = $request('wallet','test-late',$commit($latePreview,$lateInput))['funding']['id'];
$db->prepare('UPDATE checkout_bank_funding SET expires_at=? WHERE id=UNHEX(?)')->execute([$now-1,$lateId]);
$lateRead = static fn () => $request('wallet','test-late',['phase'=>'read']);
checkFunding($lateRead()['funding']['status'] === 'expired','Unexpected pre-receipt status');
checkFunding($verify($lateId,'bank:late-proof') === 'held'
    && $verify($lateId,'bank:late-proof') === 'held','Late receipt was not held idempotently');
checkFunding($lateRead()['funding']['status'] === 'late_review' && !isset($lateRead()['funding']['card'])
    && !$lateRead()['actions'] && CustomerWallet::balance($db,21,'test-late') === 0,
    'Holding a late transfer exposed a destination or changed the balance');
conflict(fn () => $request('wallet','test-late',$review()));
conflict(fn () => $verify($lateId,'bank:other-proof'));
$queue = BankFunding::lateQueue($db,21,null);
checkFunding(array_column($queue['items'],'fundingId') === [$lateId]
    && $queue['items'][0]['paymentId'] === 'bank:late-proof'
    && BankFunding::lateQueue($db,21,$lateId)['items'] === []
    && BankFunding::lateQueue($db,22,null)['items'] === [],'Queue scope or cursor failed');
checkFunding(!Store::tx($db,fn () => BankFunding::claim($db,21,'bank:late-proof','invoice',str_repeat('d',32))),
    'Held receipt was allocated to another object');
$resolve = static fn (string $receipt = 'bank:late-proof', int $amount = 140000) => BankFunding::verify(
    $db,21,$lateId,$receipt,'centre-test',$amount,$now+5,resolveLate:true
);
conflict(fn () => $resolve('bank:other-proof'));
conflict(fn () => $resolve(amount:140001));
$db->exec("CREATE TRIGGER stop_late_resolution BEFORE UPDATE ON checkout_bank_funding FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic late resolution rollback'");
try {
    $resolve();
    throw new RuntimeException('Injected late resolution failure was ignored');
} catch (PDOException $error) {
    checkFunding($error->getCode() === '45000','Unexpected late resolution failure type');
} finally {
    $db->exec('DROP TRIGGER stop_late_resolution');
}
checkFunding(CustomerWallet::balance($db,21,'test-late') === 0 && $lateRead()['funding']['status'] === 'late_review'
    && BankFunding::lateQueue($db,21,null) === $queue
    && !Store::tx($db,fn () => BankFunding::claim($db,21,'bank:late-proof','invoice',str_repeat('d',32))),
    'Failed manual resolution modified the ledger, queue or receipt claim');
checkFunding($resolve() === 'recorded' && $resolve() === 'replayed'
    && $verify($lateId,'bank:late-proof') === 'replayed'
    && CustomerWallet::balance($db,21,'test-late') === 140000
    && $lateRead()['funding']['status'] === 'paid' && BankFunding::lateQueue($db,21,null)['items'] === [],'Late decision did not settle once to the original wallet');
echo "Late funding passed: held, readback without payment details, allocation conflict, manual settlement and replay.\n";

$olderInput = $review();
$older = $request('wallet','test-repeat',$commit($request('wallet','test-repeat',$olderInput),$olderInput))['funding'];
$db->prepare('UPDATE checkout_bank_funding SET expires_at=? WHERE id=UNHEX(?)')->execute([$now-1,$older['id']]);
$newerInput = $review(150000);
$newerCommit = $commit($request('wallet','test-repeat',$newerInput),$newerInput);
checkFunding($verify($older['id'],'bank:before-newer') === 'held','Historical receipt was not held');
conflict(fn () => $request('wallet','test-repeat',$newerCommit));
checkFunding($request('wallet','test-repeat',['phase'=>'read'])['funding']['id'] === $older['id'],
    'An open review concealed a held historical receipt');
checkFunding(BankFunding::verify($db,21,$older['id'],'bank:before-newer','centre-test',140000,$now+5,resolveLate:true) === 'recorded',
    'Historical receipt could not be resolved');
checkFunding($request('wallet','test-repeat',$newerCommit)['funding']['amountToman'] === 150000
    && CustomerWallet::balance($db,21,'test-repeat') === 140000,'Resolving a hold changed the newer funding request');
echo "Historical hold passed: blocked the newer commit and preserved its original terms for resumption.\n";

$splitInput = $review();
$splitId = $request('wallet','test-parts',$commit($request('wallet','test-parts',$splitInput),$splitInput))['funding']['id'];
$part = static fn (string $receipt, int $amount, string $dest='centre-test') => BankFunding::verify(
    $db,21,$splitId,$receipt,$dest,$amount,$now+2,part:true
);
conflict(fn () => $verify($splitId,'bank:wrong-mode',60000));
conflict(fn () => $part('bank:bad-dest',60000,'wrong'));
checkFunding($part('bank:split-first',60000) === 'held' && $part('bank:split-first',60000) === 'held',
    'An independently verified partial receipt was not held once');
conflict(fn () => $part('bank:split-first',60001));
$splitRead = static fn () => $request('wallet','test-parts',['phase'=>'read']);
checkFunding($splitRead()['funding']['status'] === 'partial_review' && !isset($splitRead()['funding']['card'])
    && !$splitRead()['actions'] && CustomerWallet::balance($db,21,'test-parts') === 0,
    'Partial payment triggered new payment instructions or an early credit');
$settle = static fn (int $amount=140000) => BankFunding::settleParts($db,21,$splitId,$amount,$now+3);
conflict(fn () => $settle());
conflict(fn () => $verify($splitId,'bank:another-full'));
conflict(fn () => $part('bank:over-balance',80001));
checkFunding(!Store::tx($db,fn () => BankFunding::claim($db,21,'bank:split-first','invoice',str_repeat('e',32))),
    'The partial receipt escaped its funding request');
checkFunding($part('bank:split-last',80000) === 'held' && CustomerWallet::balance($db,21,'test-parts') === 0,
    'The exact sum must still await a decision');
conflict(fn () => $settle(150000));
$partialQueue = BankFunding::lateQueue($db,21,null);
checkFunding(array_column($partialQueue['items'],'fundingId') === [$splitId]
    && (int)$partialQueue['items'][0]['partsToman'] === 140000
    && count(BankFunding::inspectParts($db,21,$splitId)) === 2
    && BankFunding::inspectParts($db,22,$splitId) === [],'Partial funding queue lost scope or evidence');
$db->exec("CREATE TRIGGER stop_split_resolution BEFORE UPDATE ON checkout_bank_funding FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic split resolution rollback'");
try {
    $settle();
    throw new RuntimeException('Injected split resolution failure was ignored');
} catch (PDOException $error) {
    checkFunding($error->getCode() === '45000','Unexpected split resolution failure type');
} finally {
    $db->exec('DROP TRIGGER stop_split_resolution');
}
checkFunding(CustomerWallet::balance($db,21,'test-parts') === 0 && BankFunding::lateQueue($db,21,null) === $partialQueue,
    'Failed partial settlement modified the queue or wallet');
$workers = [];
for ($i=0;$i<2;$i++) {
    $worker = proc_open([PHP_BINARY,__FILE__,'--settle-parts',$splitId],[1=>['pipe','w']],$pipes);
    if (!is_resource($worker)) throw new RuntimeException('Unable to start a second reviewer');
    $workers[] = [$worker,$pipes[1]];
}
$replies = [];
foreach ($workers as [$worker,$output]) {
    $replies[] = stream_get_contents($output);
    fclose($output);
    checkFunding(proc_close($worker) === 0,'Concurrent reviewer failed');
}
sort($replies);
checkFunding($replies === ['recorded','replayed'] && $part('bank:split-first',60000) === 'replayed'
    && CustomerWallet::balance($db,21,'test-parts') === 140000 && BankFunding::lateQueue($db,21,null)['items'] === [],
    'The reviewed sum was not credited once to the original wallet');
echo "Split funding passed: scoped parts, allocation fence, no early credit and manual atomic once.\n";

$oldPartInput = $review();
$oldPart = $request('wallet','test-parts-overlap',$commit($request('wallet','test-parts-overlap',$oldPartInput),$oldPartInput))['funding'];
$db->prepare('UPDATE checkout_bank_funding SET expires_at=? WHERE id=UNHEX(?)')->execute([$now-1,$oldPart['id']]);
$newPartInput = $review(150000);
$newPartCommit = $commit($request('wallet','test-parts-overlap',$newPartInput),$newPartInput);
$other = new PDO(getenv('FAOXIMA_TEST_DSN'),getenv('FAOXIMA_TEST_DB_USER') ?: 'root',getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');
$db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
try {
    Store::tx($db,static function () use ($db,$other,$oldPart,$newPartCommit,$destination,$now): void {
        CustomerWallet::balance($db,21,'test-parts-overlap'); // Establish a snapshot before a concurrent receipt arrives.
        checkFunding(BankFunding::verify($other,21,$oldPart['id'],'bank:overlap-part','centre-test',60000,$now+2,part:true) === 'held',
            'Concurrent partial receipt was not captured');
        conflict(fn () => BankFunding::workspace($db,21,'wallet','test-parts-overlap','test-parts-overlap',
            $destination,$newPartCommit,0,1_000_000,$now));
        $model = BankFunding::workspace($db,21,'wallet','test-parts-overlap','test-parts-overlap',
            $destination,['phase'=>'read'],0,1_000_000,$now);
        checkFunding($model['funding']['id'] === $oldPart['id'] && $model['funding']['status'] === 'partial_review',
            'A newer request concealed a concurrent receipt under the earlier snapshot');
    });
} catch (PDOException $error) {
    // MariaDB may reject the locking read against the older snapshot. The endpoint retries after rollback.
    checkFunding(!$db->inTransaction() && in_array($error->errorInfo[1] ?? null,[1020,1213],true),
        'The conflicting read did not end in a retryable rollback');
}
conflict(fn () => $request('wallet','test-parts-overlap',$newPartCommit));
checkFunding($request('wallet','test-parts-overlap',['phase'=>'read'])['funding']['id'] === $oldPart['id'],
    'Reading again did not restore the partial funding hold');
echo "Part visibility passed even with an older repeatable-read wallet snapshot.\n";

$capInput = $review();
$capId = $request('wallet','test-parts-cap',$commit($request('wallet','test-parts-cap',$capInput),$capInput))['funding']['id'];
for ($i=0;$i<31;$i++) {
    checkFunding(BankFunding::verify($db,21,$capId,'bank:cap-'.$i,'centre-test',1,$now+2,part:true) === 'held','Valid part not held');
}
conflict(fn () => BankFunding::verify($db,21,$capId,'bank:cap-last','centre-test',1,$now+2,part:true));
checkFunding(BankFunding::verify($db,21,$capId,'bank:cap-last','centre-test',139969,$now+2,part:true) === 'held'
    && BankFunding::settleParts($db,21,$capId,140000,$now+3) === 'recorded','Last allowed part did not close the exact gap');
echo "Part count boundary preserved the ability to settle the exact remainder.\n";
