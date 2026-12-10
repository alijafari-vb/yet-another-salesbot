<?php

declare(strict_types=1);

use Faoxima\Orders\Presentation\OrderOverview;

require_once __DIR__ . '/core-015-order-presentation.php';

$privateUrl = 'https://fixture.invalid/sub/private-value';
$date = 'dfrom=1404%2F03%2F24&dto=1404%2F03%2F26';
$views = [
    'invoice-admin' => ['invoice.php', 'admin', ''],
    'invoice-page-2' => ['invoice.php', 'admin', 'p=2'],
    'invoice-staff' => ['invoice.php', 'staff', ''],
    'invoice-scope' => ['invoice.php', 'admin', "q=tg%3A303&status=unpaid&location=" . rawurlencode('تهران') . "&min_price=1&$date&p=8"],
    'private-url' => ['invoice.php', 'staff', 'q=' . rawurlencode($privateUrl)],
    'private-lookup' => ['invoice.php', 'admin', 'lookup=fixture-private'],
    'operations-admin' => ['service.php', 'admin', ''],
    'operations-page-2' => ['service.php', 'admin', 'p=2'],
    'operations-staff' => ['service.php', 'staff', 'state=open'],
    'operations-scope' => ['service.php', 'admin', "q=404&status=extra_user&state=open&$date"],
    'operations-private' => ['service.php', 'admin', 'q=' . rawurlencode($privateUrl)],
    'operations-empty' => ['service.php', 'admin', 'status=extends_not_user'],
];
$captures = array_map(static fn ($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), orderCapture($views));
if (($argv[1] ?? '') === '--capture') {
    echo json_encode($captures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

$purchase = OrderOverview::purchases(
    array_map(static fn ($state) => ['Status' => $state], ['paid', 'on_hold', 'unpaid', 'manual_review', 'refunded', 'completed', null]),
    27,
    ['refunded' => 'refund'],
);
orderSame(27, $purchase['total'], 'Paginator total is carried through');
orderSame(7, $purchase['shown'], 'Purchase page length');
orderSame(
    ['attention' => 1, 'unpaid' => 1, 'paid' => 1, 'subscription' => 1, 'other' => 1, 'unknown' => 2],
    array_map(static fn ($group) => $group['count'], $purchase['groups']),
    'Purchase partition does not infer a subscription from payment or an unknown state',
);
$operations = OrderOverview::operations(
    array_map(static fn ($state) => ['status' => $state], ['paid', 'done', 'completed', 'applying', 'manual_review', 'failed', null]),
    61,
);
orderSame(
    ['processing' => 1, 'review' => 1, 'paid' => 1, 'completed' => 2, 'failed' => 1, 'unknown' => 1],
    array_map(static fn ($group) => $group['count'], $operations['groups']),
    'Operation states form one partition, with paid distinct from completion',
);

function overviewDocument(string $html): DOMXPath
{
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($document);
}

function overviewPage(DOMXPath $doc, array $counts, int $total, int $shown): void
{
    $fa = static fn (int $n): string => Faoxima\Admin\Web\Support\Pagination::fx_persian_num($n);
    $actual = [];
    foreach ($doc->query('//*[@id="order-overview"]//*[@data-overview-group]') as $element) {
        $actual[$element->getAttribute('data-overview-group')] = trim($doc->evaluate('string(dd)', $element));
    }
    orderSame(array_map($fa, $counts), $actual, 'Current-page state counts');
    orderSame($shown, array_sum($counts), 'Every displayed row counted once');
    $totalText = $doc->evaluate('normalize-space(string(//*[contains(@class,"invoice-overview__main")]/div/strong))');
    orderSame(true, str_starts_with($totalText, $fa($total)), 'Whole result total remains exact');
    $note = $doc->evaluate('normalize-space(string(//*[@id="order-overview"]/p))');
    orderSame(true, str_starts_with($note, $fa($shown) . ' ردیف در این صفحه'), 'Text explains page-only scope');
}

function overviewLinks(DOMXPath $doc): array
{
    return array_map(static fn ($element) => $element->getAttribute('href'),
        iterator_to_array($doc->query('//*[@id="order-overview"]/nav/a'), false));
}

$docs = array_map(static fn ($capture) => overviewDocument($capture['html']), $captures);
$invoiceFirst = ['attention' => 1, 'unpaid' => 1, 'paid' => 1, 'subscription' => 1, 'other' => 0, 'unknown' => 1];
overviewPage($docs['invoice-admin'], $invoiceFirst, 6, 5);
overviewPage($docs['invoice-staff'], $invoiceFirst, 6, 5);
$invoiceSecond = ['attention' => 0, 'unpaid' => 0, 'paid' => 1, 'subscription' => 0, 'other' => 0, 'unknown' => 0];
overviewPage($docs['invoice-page-2'], $invoiceSecond, 6, 1);
overviewPage($docs['private-lookup'], $invoiceSecond, 1, 1);
overviewPage($docs['invoice-scope'], ['attention' => 0, 'unpaid' => 1, 'paid' => 0, 'subscription' => 0, 'other' => 0, 'unknown' => 0], 1, 1);
overviewPage($docs['private-url'], [], 0, 0);
overviewPage($docs['operations-private'], [], 0, 0);
overviewPage($docs['operations-empty'], [], 0, 0);
overviewPage($docs['operations-admin'], ['processing' => 1, 'review' => 1, 'paid' => 0, 'completed' => 1, 'failed' => 1, 'unknown' => 1], 6, 5);
overviewPage($docs['operations-page-2'], ['processing' => 0, 'review' => 0, 'paid' => 1, 'completed' => 0, 'failed' => 0, 'unknown' => 0], 6, 1);
overviewPage($docs['operations-staff'], ['processing' => 1, 'review' => 1, 'paid' => 0, 'completed' => 0, 'failed' => 0, 'unknown' => 0], 2, 2);
overviewPage($docs['operations-scope'], ['processing' => 1, 'review' => 0, 'paid' => 0, 'completed' => 0, 'failed' => 0, 'unknown' => 0], 1, 1);

orderSame(['invoice.php?status=unpaid', 'invoice.php?status=pending'], overviewLinks($docs['invoice-admin']), 'Existing purchase links');
orderSame(['service.php?state=open'], overviewLinks($docs['operations-admin']), 'Existing open operations link');
parse_str(parse_url(overviewLinks($docs['invoice-scope'])[1], PHP_URL_QUERY), $params);
orderSame(
    ['q' => 'tg:303', 'status' => 'pending', 'dfrom' => '1404/03/24', 'dto' => '1404/03/26', 'min_price' => '1', 'location' => 'تهران'],
    $params,
    'Purchase link replaces the status, keeps the other predicates and restarts paging',
);
parse_str(parse_url(overviewLinks($docs['operations-scope'])[0], PHP_URL_QUERY), $params);
orderSame(
    ['q' => '404', 'status' => 'extra_user', 'dfrom' => '1404/03/24', 'dto' => '1404/03/26'],
    $params,
    'Operations shortcut clears only the open predicate and paging',
);

foreach (['private-url', 'private-lookup', 'operations-private'] as $view) {
    orderSame([], overviewLinks($docs[$view]), "$view has no new links or private search propagation");
}
orderSame(0, $docs['invoice-staff']->query('//tbody//input[@name="ids[]"]')->length, 'Purchase staff has no deletion checkboxes');
orderSame(
    0,
    $docs['operations-staff']->query('//tbody//button[@name="reconcile_move" or @name="resume_move"]')->length,
    'Operations staff has no reconciliation actions',
);
foreach ($captures as $name => $capture) {
    $source = str_starts_with($name, 'operations') ? 'service_other' : 'invoice';
    $listQueries = array_values(preg_grep("~^SELECT (?:COUNT\(\*\)|\*) FROM $source WHERE ~i", $capture['queries']));
    orderSame(2, count($listQueries), "$name uses the existing count and page read only");
    orderSame(true, str_starts_with($listQueries[0], 'SELECT COUNT(*)'), 'Paginator query first');
    orderSame(true, str_contains($listQueries[1], 'LIMIT :perPage OFFSET :offset'), 'Page query remains bounded');
}

printf("CORE-016 order overview passed on PHP %s (%d rendered views).\n", PHP_VERSION, count($captures));
