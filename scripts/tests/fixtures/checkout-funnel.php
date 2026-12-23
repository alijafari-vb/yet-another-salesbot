<?php

declare(strict_types=1);

function exerciseCheckoutFunnel(PDO $pdo, Closure $request, Closure $pay, Closure $deliver, array $shops): array
{
    $from = 1776000000;
    $until = $from + 100;
    $asOf = $from + 200;
    $actors = [
        'alpha' => [610001 => [0, 200], 610002 => [1, 5], 610003 => [2, 6], 610004 => [3, 7],
            610005 => [4, 8], 610006 => [100, 100], 610007 => [-1, 9], 610008 => [9, 10]],
        'beta' => [610001 => [0, 0], 610002 => [1, null], 610005 => [4, 9]],
    ];
    $findEntry = $pdo->prepare('SELECT source, entered_at, viewed_at FROM checkout_funnel_entry WHERE tenant_id = ? AND customer_id = ?');
    $pinEntry = $pdo->prepare('UPDATE checkout_funnel_entry SET entered_at = ?, viewed_at = ? WHERE tenant_id = ? AND customer_id = ?');
    foreach ($actors as $name => $members) {
        [$seller, $token] = $shops[$name];
        foreach ($members as $id => [$entry, $view]) {
            $proof = signDraftCustomer($id, $token);
            $request("$name&view=brand", $proof, 200);
            if ($view !== null) {
                $request("$name&view=offers", $proof, 200);
            }
            $findEntry->execute([$seller, $id]);
            $recorded = $findEntry->fetch(PDO::FETCH_ASSOC);
            verifyDraftApi($recorded !== false && $recorded['source'] === 'miniapp'
                && ($recorded['viewed_at'] === null) === ($view === null), 'First access and catalog events must come from the authenticated route');
            $pinEntry->execute([$from + $entry, $view === null ? null : $from + $view, $seller, $id]);
            $request("$name&view=brand", $proof, 200);
            if ($view !== null) {
                $request("$name&view=offers", $proof, 200);
            }
            $findEntry->execute([$seller, $id]);
            $after = $findEntry->fetch(PDO::FETCH_ASSOC);
            verifyDraftApi((int) $after['entered_at'] === $from + $entry
                && ($view === null ? $after['viewed_at'] === null : (int) $after['viewed_at'] === $from + $view),
                'Refreshing brand and offers must keep the original cohort entry and view');
        }
    }

    $orders = [];
    foreach ([
        ['alpha', 610003, 'quote-only', 25, null, null],
        ['alpha', 610004, 'paid-only', 27, 30, null],
        ['alpha', 610005, 'first-order', 40, 42, 43],
        ['alpha', 610005, 'repeat-order', 110, 112, 113],
        ['alpha', 610008, 'at-cutoff', 130, 200, 200],
        ['beta', 610001, 'first-order', 40, 42, 43],
        ['beta', 610005, 'quote-only', 50, null, null],
    ] as [$name, $id, $reference, $started, $verified, $delivered]) {
        $orders[$name][$reference] = createFunnelOrder($pdo, $request, $pay, $deliver, $name, $shops[$name], $id, $reference,
            $from + $started, $verified === null ? null : $from + $verified, $delivered === null ? null : $from + $delivered);
    }

    $window = http_build_query(['export' => 'seller-funnel', 'from' => $from, 'until' => $until, 'asOf' => $asOf]);
    [, , , $alphaKey] = $shops['alpha'];
    [, , , $betaKey] = $shops['beta'];
    $request("alpha&$window", '', 401, reportKey: $betaKey);
    $request("alpha&$window&sellerId=22", '', 400, reportKey: $alphaKey);
    $request("alpha&$window&source=invalid", '', 400, reportKey: $alphaKey);
    $request("alpha&$window&asOf=$from", '', 400, reportKey: $alphaKey);
    $alpha = $request("alpha&$window", '', 200, reportKey: $alphaKey);
    $beta = $request("beta&$window", '', 200, reportKey: $betaKey);
    verifyDraftApi($alpha['cohortSize'] === 6 && array_column($alpha['stages'], 'count') === [6, 5, 4, 2, 1, 1]
        && array_column($alpha['stages'], 'denominator') === [6, 6, 5, 4, 2, 1]
        && $alpha['events'] === ['quotes' => 5, 'invoices' => 4, 'verifiedPayments' => 3, 'deliveries' => 2]
        && $alpha['stages']['viewed']['conversionBps'] === 8333, 'Alpha events, stage counts or denominators do not match the independent fixture');
    verifyDraftApi($beta['cohortSize'] === 3 && array_column($beta['stages'], 'count') === [3, 2, 2, 1, 1, 0]
        && array_column($beta['stages'], 'denominator') === [3, 3, 2, 2, 1, 1]
        && $beta['events'] === ['quotes' => 2, 'invoices' => 1, 'verifiedPayments' => 1, 'deliveries' => 1],
        'Beta results count its own events even when the seller shares customer IDs or payment references');
    $filtered = $request("alpha&$window&source=miniapp", '', 200, reportKey: $alphaKey);
    $empty = $request("alpha&$window&source=web", '', 200, reportKey: $alphaKey);
    $later = $request('alpha&' . str_replace("asOf=$asOf", 'asOf=' . ($asOf + 1), $window), '', 200, reportKey: $alphaKey);
    verifyDraftApi($filtered === array_replace($alpha, ['source' => 'miniapp'])
        && $empty['cohortSize'] === 0 && $empty['stages']['viewed']['conversionBps'] === null
        && $later['cohortSize'] === 6 && array_column($later['stages'], 'count') === [6, 6, 4, 3, 2, 1]
        && $request("alpha&$window", '', 200, reportKey: $alphaKey) === $alpha,
        'The entry source, fixed observation cutoff and empty denominators must reproduce the original report');
    echo "Seller funnel passed: alpha 6/5/4/2/1/1, beta 3/2/2/1/1/0, verified event totals, replay, boundaries, source and seller isolation.\n";
    return $orders;
}

function createFunnelOrder(PDO $pdo, Closure $request, Closure $pay, Closure $deliver, string $name, array $shop,
    int $customer, string $reference, int $createdAt, ?int $verifiedAt, ?int $deliveredAt): ?string
{
    [$seller, $token, $paymentKey, , $amount] = $shop;
    $proof = signDraftCustomer($customer, $token);
    $input = ['requestReference' => "funnel-$reference", 'offer' => 'standard'];
    $invoiceId = null;
    $quote = $request($name, $proof, 200, $input, 'credit-enabled');
    verifyDraftApi($request($name, $proof, 200, $input, 'credit-enabled') === $quote, 'Retry must preserve the counted quote');
    if ($verifiedAt !== null) {
        $issue = ['draftId' => $quote['draftId']];
        $invoice = $request($name, $proof, 200, $issue);
        verifyDraftApi($request($name, $proof, 200, $issue) === $invoice, 'Retry must preserve the counted invoice');
        $invoiceId = $invoice['invoiceId'];
        $payment = ['invoiceId' => $invoiceId, 'paymentId' => "funnel-$reference", 'amountToman' => $amount];
        $pay($name, $paymentKey, array_replace($payment, ['amountToman' => $amount + 1]), 409);
        $paid = $pay($name, $paymentKey, $payment, 200);
        verifyDraftApi($pay($name, $paymentKey, $payment, 200) === $paid, 'Retry must preserve the counted payment');
        if ($deliveredAt !== null) {
            $deliver($seller, $invoiceId);
            $findDelivery = $pdo->prepare('SELECT delivered_at FROM checkout_seller_delivery WHERE invoice_id = UNHEX(?)');
            $findDelivery->execute([$invoiceId]);
            $finished = $findDelivery->fetchColumn();
            $deliver($seller, $invoiceId);
            $findDelivery->execute([$invoiceId]);
            verifyDraftApi((int) $finished >= $deliveredAt && $findDelivery->fetchColumn() === $finished, 'Worker must stamp delivery exactly once');
            $pdo->prepare('UPDATE checkout_seller_delivery SET delivered_at = ? WHERE invoice_id = UNHEX(?)')
                ->execute([$deliveredAt, $invoiceId]);
        }
        $pdo->prepare('UPDATE checkout_seller_payment SET received_at = ? WHERE tenant_id = ? AND invoice_id = UNHEX(?)')
            ->execute([$verifiedAt, $seller, $invoiceId]);
        $pdo->prepare('UPDATE checkout_seller_invoice SET issued_at = ? WHERE id = UNHEX(?)')
            ->execute([$createdAt + 1, $invoiceId]);
    }
    $pdo->prepare('UPDATE checkout_draft SET created_at = ? WHERE id = ?')->execute([$createdAt, $quote['draftId']]);
    return $invoiceId;
}
