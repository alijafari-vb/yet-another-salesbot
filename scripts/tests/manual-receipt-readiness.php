<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualReceiptReadiness as Readiness;
use Faoxima\Admin\Reporting\ManualSales;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function requireResult(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class ReceiptAuditConnection extends PDO
{
    public ?Closure $betweenPages = null;
    private int $pageReads = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->betweenPages !== null && str_contains($query, "WHERE state='delivered' AND id>?")
            && ++$this->pageReads === 2) {
            ($this->betweenPages)();
        }
        return parent::prepare($query, $options);
    }
}

$connection = [getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]];
$pdo = new ReceiptAuditConnection(...$connection);
$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
ManualSales::install($pdo);
requireResult(Readiness::inspect($pdo)['checked'] === 0, 'An empty ledger needs no receipt reconstruction');
$empty = Readiness::inspectAll($pdo);
requireResult($empty['checked'] === 0 && $empty['blocked_total'] === 0
    && json_encode($empty['blocked_reasons']) === '{}', 'The complete audit handles an empty ledger');

$insert = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,paid_at,subscription_id)
    VALUES (?,'101','r1','Fixture','customer',10,10,?,2,?,1700000000,?,'c000000000000001')");
$unpaid = 'd000000000000001';
$settled = 'd000000000000002';
$missing = 'd000000000000003';
$free = 'd000000000000004';
$bad = 'd000000000000005';
$insert->execute([$unpaid, 780000, 'delivered', null]);
$insert->execute([$settled, 400000, 'delivered', null]);
$insert->execute([$missing, 80000, 'delivered', 1700000010]);
$insert->execute([$free, 0, 'delivered', 1700000010]);
$insert->execute([$bad, 35000, 'delivered', null]);
$insert->execute(['d000000000000006', 400000, 'review', null]);
ManualSales::changePayment($pdo, $settled, '101', 0, true, 'رسید نخست');
$changed = ManualSales::changeAmount($pdo, $settled, '101', 1, 420000, 'اصلاح مبلغ');
ManualSales::changePayment($pdo, $settled, '101', (int) $changed['payment_revision'], true, 'رسید اصلاح‌شده');
$pdo->exec("UPDATE admin_manual_sale SET payment_revision=1 WHERE id='d000000000000005'");

$first = Readiness::inspect($pdo, '', 2);
requireResult($first['unit'] === 'whole_toman' && $first['checked'] === 2 && $first['eligible'] === 2 && $first['next'] === $settled,
    'The cursor follows stable delivered order IDs and uses whole toman');
requireResult($first['eligible_totals'] === ['booked' => '1200000', 'legacy_collected' => '420000',
    'journal_collected' => '420000', 'outstanding' => '780000'], 'Replayed reversal and corrected payment match the current legacy display');
$second = Readiness::inspect($pdo, $first['next'], 5);
requireResult($second['checked'] === 3 && $second['eligible'] === 1 && $second['next'] === null
    && $second['blocked'] === [
        ['order' => $missing, 'reason' => 'legacy_settlement_without_receipt'],
        ['order' => $bad, 'reason' => 'legacy_journal_requires_review'],
    ], 'Unproven settlement and a revision gap remain blocked; free or undelivered orders are handled separately');
$complete = Readiness::inspectAll($pdo, 2);
requireResult($complete['checked'] === 5 && $complete['pages'] === 3 && $complete['eligible'] === 3
    && $complete['blocked_total'] === 2 && $complete['eligible_totals'] === $first['eligible_totals']
    && (array) $complete['blocked_reasons'] === ['legacy_journal_requires_review' => 1, 'legacy_settlement_without_receipt' => 1],
    'The complete audit aggregates all pages and keeps every blocking reason');
$summary = json_encode($complete, JSON_THROW_ON_ERROR);
requireResult(!str_contains($summary, $missing) && !str_contains($summary, $bad)
    && !str_contains($summary, 'رسید'), 'The shareable summary carries no order IDs or journal notes');
requireResult((int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale_payment')->fetchColumn() === 3
    && (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale_price')->fetchColumn() === 1
    && Readiness::inspect($pdo, '', 2) === $first, 'Read-only runs preserve both journals and reproduce the same results');
$writer = new PDO(...$connection);
$pdo->betweenPages = static function () use ($writer): void {
    $writer->exec("INSERT INTO admin_manual_sale
        (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at)
        VALUES ('d000000000000007','101','r1','Fixture','late-order',10,10,15000,2,'delivered',1700000020)");
};
$oneView = Readiness::inspectAll($pdo, 2);
$pdo->betweenPages = null;
requireResult($oneView['checked'] === 5 && Readiness::inspectAll($pdo, 2)['checked'] === 6,
    'A write between pages only becomes visible to the next complete audit');
requireResult(ManualSales::number('۴۲۰٬۰۰۰', 1, ManualSales::MAX_PRICE) === 420000
    && ManualSales::number('420000.5', 1, ManualSales::MAX_PRICE) === null, 'The legacy input accepts integer toman with Persian grouping and rejects fractions');

echo "M01.5 readiness: exact integer toman, cursor, journal replay, legacy parity, blocked rows and consistent audit passed.\n";
