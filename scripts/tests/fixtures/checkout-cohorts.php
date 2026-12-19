<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutFunnel;

function exerciseCheckoutCohorts(PDO $pdo, Closure $request, Closure $pay, Closure $deliver,
    Closure $creditCommand, array $shops, array $orders): void
{
    $from = 1776000000;
    $may = 1777593600;
    $until = $may + 100;
    $cutoff = $may + 2 * 86400;
    $placeEntry = $pdo->prepare('UPDATE checkout_funnel_entry SET entered_at = ?, viewed_at = ? WHERE tenant_id = ? AND customer_id = ?');
    foreach (['alpha' => [620001, 620002], 'beta' => [620001]] as $name => $customers) {
        [$seller, $token] = $shops[$name];
        foreach ($customers as $customer) {
            $viewed = $customer === 620001;
            $request("$name&view=" . ($viewed ? 'offers' : 'brand'), signDraftCustomer($customer, $token), 200);
            $placeEntry->execute([$may, $viewed ? $may : null, $seller, $customer]);
            verifyDraftApi($placeEntry->rowCount() === 1, 'May cohort entry did not come from the authenticated storefront');
        }
        $orders[$name]['may-order'] = createFunnelOrder($pdo, $request, $pay, $deliver, $name, $shops[$name],
            620001, 'may-order', $may + 25, $may + 30, $may + 31);
    }

    $pinRefund = $pdo->prepare('UPDATE checkout_seller_refund SET recorded_at = ? WHERE tenant_id = ? AND receipt_reference = ?');
    $creditCommand(['refund', 'beta', $orders['alpha']['repeat-order'], 'funnel-repeat-order', 'foreign-refund', '10'], 3);
    foreach ([
        ['alpha', 'first-order', 'split-one', 250, $from + 160],
        ['alpha', 'first-order', 'split-two', 100, $from + 180],
        ['alpha', 'repeat-order', 'late-full', 1000, $cutoff],
        ['beta', 'first-order', 'early-full', 3000, $from + 175],
        ['alpha', 'may-order', 'shared-may-refund', 150, $may + 75],
        ['beta', 'may-order', 'shared-may-refund', 600, $may + 75],
    ] as [$name, $order, $reference, $amount, $at]) {
        $command = ['refund', $name, $orders[$name][$order], "funnel-$order", $reference, (string) $amount];
        verifyDraftApi($creditCommand($command)['status'] === 'recorded', 'Real operator path did not record the refund');
        $pinRefund->execute([$at, $shops[$name][0], $reference]);
        verifyDraftApi($pinRefund->rowCount() === 1 && $creditCommand($command)['status'] === 'replayed',
            'A refund replay must preserve the amount and fixture cutoff');
    }

    $window = static fn (int $end, int $asOf): string => http_build_query([
        'export' => 'seller-cohorts', 'from' => $from, 'until' => $end, 'asOf' => $asOf,
    ]);
    [, , , $alphaKey] = $shops['alpha'];
    [, , , $betaKey] = $shops['beta'];
    $fullWindow = $window($until, $cutoff + 1);
    $request("alpha&$fullWindow", '', 401, reportKey: $betaKey);
    $request("alpha&$fullWindow&sellerId=22", '', 400, reportKey: $alphaKey);
    $request('alpha&' . $window($until, $until - 1), '', 400, reportKey: $alphaKey);

    $alpha = $request("alpha&$fullWindow", '', 200, reportKey: $alphaKey);
    $beta = $request("beta&$fullWindow", '', 200, reportKey: $betaKey);
    $early = $request('alpha&' . $window($from + 100, $from + 200), '', 200, reportKey: $alphaKey);
    $beforeLateRefund = $request('alpha&' . $window($until, $cutoff), '', 200, reportKey: $alphaKey);
    $money = static fn (array $months): array => array_map(static fn (array $row): array => [
        $row['month'], $row['customers'], $row['payingCustomers'], $row['verifiedPayments'],
        $row['grossToman'], $row['refundsToman'], $row['netToman'],
    ], $months);
    // Independent controls, including two refunds on one invoice and a paid invoice awaiting delivery.
    verifyDraftApi($alpha['unit'] === 'whole_toman' && $money($alpha['cohorts']) === [
        ['2026-04', 7, 3, 4, '4000', '1350', '2650'], ['2026-05', 2, 1, 1, '1000', '150', '850'],
    ] && $money($beta['cohorts']) === [
        ['2026-04', 3, 1, 1, '3000', '3000', '0'], ['2026-05', 1, 1, 1, '3000', '600', '2400'],
    ], 'Cohort size, gross or net does not match the independent statement for both sellers');
    verifyDraftApi($money($early['cohorts']) === [['2026-04', 6, 2, 3, '3000', '350', '2650']]
        && $beforeLateRefund['cohorts'] === [array_replace($alpha['cohorts'][0], ['refundsToman' => '350', 'netToman' => '3650']), $alpha['cohorts'][1]],
        'Crossing a refund boundary must change only the original payment month');

    $source = $request("alpha&$fullWindow&source=miniapp", '', 200, reportKey: $alphaKey);
    $empty = $request("alpha&$fullWindow&source=web", '', 200, reportKey: $alphaKey);
    verifyDraftApi($source === array_replace($alpha, ['source' => 'miniapp']) && $empty['cohorts'] === [],
        'Source-filtered financial cohorts used another channel or fabricated an empty cohort');
    $notMature = ['eligibleCustomers' => 0, 'repeatCustomers' => null, 'rateBps' => null];
    $later = $request('alpha&' . $window($until, $may + 32 * 86400), '', 200, reportKey: $alphaKey);
    verifyDraftApi($alpha['cohorts'][0]['repeatWithin7Days'] === ['eligibleCustomers' => 7, 'repeatCustomers' => 1, 'rateBps' => 1429]
        && $alpha['cohorts'][0]['repeatWithin30Days'] === $notMature && $alpha['cohorts'][1]['repeatWithin7Days'] === $notMature
        && $beta['cohorts'][0]['repeatWithin7Days'] === ['eligibleCustomers' => 3, 'repeatCustomers' => 0, 'rateBps' => 0]
        && $later['cohorts'][0]['repeatWithin30Days'] === $alpha['cohorts'][0]['repeatWithin7Days']
        && $later['cohorts'][1]['repeatWithin30Days'] === ['eligibleCustomers' => 2, 'repeatCustomers' => 0, 'rateBps' => 0],
        'Unmatured and reached repeat-order windows need distinct denominators');

    $detail = $request('alpha&export=seller-invoices&invoiceId=' . $orders['alpha']['first-order'], '', 200, reportKey: $alphaKey);
    verifyDraftApi($detail['payment']['amountToman'] === 1000 && $detail['refund']['amountToman'] === 350
        && $detail['reconciliation']['netToman'] === '650' && $request("alpha&$fullWindow", '', 200, reportKey: $alphaKey) === $alpha,
        'Two refunds on one invoice did not reconcile with its sale detail and repeatable totals');

    $previousZone = $pdo->query('SELECT @@session.time_zone')->fetchColumn();
    $pdo->exec("SET time_zone = '-05:00'");
    try {
        verifyDraftApi(CheckoutFunnel::cohorts($pdo, 21, $from, $until, $cutoff + 1, null) === $alpha,
            'A May 1 UTC cohort changed with the database session timezone');
    } finally {
        $pdo->exec('SET time_zone = ' . $pdo->quote($previousZone));
    }
    echo "Seller cohorts passed: alpha net 3500 and beta net 2400 toman across two UTC months; split/full/late refunds, maturity, replay and seller isolation.\n";
}
