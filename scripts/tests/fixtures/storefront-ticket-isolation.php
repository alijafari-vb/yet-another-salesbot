<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\PanelAccess;

function exerciseStorefrontTicketIsolation(callable $request, string $address, string $alpha, string $beta, string $other,
    string $alphaSupport, string $betaSupport, string $alphaReport): void
{
    $shared = str_repeat('a', 32);
    $exclusive = str_repeat('b', 32);
    $reply = str_repeat('c', 32);
    $alphaFile = "%PDF-1.4\nSynthetic attachment alpha\n";
    $betaFile = "%PDF-1.4\nSynthetic attachment beta\n";
    $first = ['id' => $shared, 'subject' => 'Alpha synthetic subject', 'body' => 'Alpha first message',
        'attachment' => base64_encode($alphaFile)];
    $second = ['id' => $shared, 'subject' => 'Beta synthetic subject', 'body' => 'Beta first message',
        'attachment' => base64_encode($betaFile)];
    $alphaApi = 'alpha&tickets=customer';
    $betaApi = 'beta&tickets=customer';
    $alphaStaff = 'alpha&tickets=seller';
    $betaStaff = 'beta&tickets=seller';
    $alphaThread = "$alphaApi&ticketId=$shared";
    $betaThread = "$betaApi&ticketId=$shared";

    verifyDraftApi($request($alphaApi, $alpha, 200, $first)['result'] === 'recorded'
        && $request($betaApi, $beta, 200, $second)['result'] === 'recorded',
        'Both stores can use the same ticket and message identifiers independently');
    verifyDraftApi($request($alphaApi, $alpha, 200, $first)['result'] === 'replayed', 'An identical ticket retry is idempotent');
    $request($alphaApi, $alpha, 409, array_replace($first, ['body' => 'Different request']));
    $request($alphaApi, $other, 404, $first);
    $request($alphaApi, $alpha, 200, array_replace($first, ['id' => $exclusive]));
    $request("$betaApi&ticketId=$exclusive", $beta, 404);
    $request("$betaStaff&ticketId=$exclusive", '', 404, reportKey: $betaSupport);
    $request($alphaThread, $other, 404);
    $request($alphaThread, $beta, 401);

    $lists = [
        $request($alphaApi, $alpha, 200)['items'],
        $request($betaApi, $beta, 200)['items'],
        $request($alphaStaff, '', 200, reportKey: $alphaSupport)['items'],
        $request($betaStaff, '', 200, reportKey: $betaSupport)['items'],
    ];
    verifyDraftApi(array_column($lists[0], 'id') === [$shared, $exclusive] && $lists[0] === $lists[2]
        && array_column($lists[1], 'id') === [$shared] && $lists[1] === $lists[3]
        && $request($alphaApi, $other, 200)['items'] === [], 'Customer and staff listings follow their own store and customer scope');
    verifyDraftApi($request("$betaThread&after=1", $beta, 200)['subject'] === $second['subject']
        && $request($alphaThread, $alpha, 200)['messages'][0]['body'] === $first['body'],
        'Threads with the same identifiers resolve only inside their own scope');

    $request($betaStaff, '', 401, reportKey: $alphaSupport);
    $request($alphaStaff, '', 401, reportKey: $alphaReport);
    $request($alphaStaff, '', 403, $first, reportKey: $alphaSupport);
    $request("$betaStaff&ticketId=$exclusive", '', 404, ['id' => $reply, 'body' => 'Beta support reply'], reportKey: $betaSupport);
    $staffReply = ['id' => $reply, 'body' => 'Alpha support reply'];
    $request("$alphaStaff&ticketId=$shared", '', 200, $staffReply, reportKey: $alphaSupport);
    $request("$betaStaff&ticketId=$shared", '', 200, ['id' => $reply, 'body' => 'Beta support reply'], reportKey: $betaSupport);
    verifyDraftApi(array_column($request($alphaThread, $alpha, 200)['messages'], 'body') === [$first['body'], 'Alpha support reply']
        && array_column($request($betaThread, $beta, 200)['messages'], 'body') === [$second['body'], 'Beta support reply'],
        'Support replies with the same reference update only the authenticated store');
    $request("$betaApi&ticketId=$exclusive", $beta, 404, ['close' => true]);
    $request($alphaThread, $other, 404, ['close' => true]);
    $request($alphaThread, $alpha, 200, ['close' => true]);
    verifyDraftApi($request($alphaThread, $alpha, 200)['closed'] && !$request($betaThread, $beta, 200)['closed'],
        'Closing a ticket in one store does not affect the ticket with the same identifier in the other');
    verifyDraftApi($request("$alphaStaff&ticketId=$shared", '', 200, $staffReply, reportKey: $alphaSupport)['result'] === 'replayed',
        'Repeating an already accepted message after closure does not perform a second write');
    $request("$alphaStaff&ticketId=$shared", '', 409, ['id' => $exclusive, 'body' => 'New closed-ticket message'], reportKey: $alphaSupport);
    $request($betaThread, $beta, 415, ['id' => $exclusive, 'body' => 'Unsupported synthetic attachment',
        'attachment' => base64_encode('synthetic plain text')]);

    $download = static function (string $query, string $proof, string $expected, ?string $staff = null) use ($address): void {
        $headers = ['X-Telegram-Init-Data: ' . $proof];
        if ($staff !== null) {
            $headers[] = 'Authorization: Bearer ' . $staff;
        }
        $bytes = file_get_contents("$address/api/checkout-draft.php?channel=$query", false,
            stream_context_create(['http' => ['header' => $headers, 'timeout' => 5]]));
        verifyDraftApi($bytes === $expected
            && in_array('Cache-Control: no-store, max-age=0', $http_response_header, true)
            && in_array('Content-Disposition: attachment; filename="ticket-attachment.pdf"', $http_response_header, true)
            && in_array('X-Content-Type-Options: nosniff', $http_response_header, true),
            'Attachment bytes match their store and use private download headers');
    };
    $download("$alphaThread&attachmentId=$shared", $alpha, $alphaFile);
    $download("$betaThread&attachmentId=$shared", $beta, $betaFile);
    $download("$betaStaff&ticketId=$shared&attachmentId=$shared", '', $betaFile, $betaSupport);
    $request("$betaApi&ticketId=$exclusive&attachmentId=$exclusive", $beta, 404);
    $request("$alphaThread&attachmentId=$shared", $other, 404);
    $request("$betaStaff&ticketId=$shared&attachmentId=$shared", '', 401, reportKey: $alphaSupport);
    $request('alpha&export=seller-invoices', '', 401, reportKey: $alphaSupport);

    $registration = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
    $seller = ['id_admin' => '91', 'rule' => 'seller'];
    $support = ['id_admin' => '92', 'rule' => 'support'];
    try {
        $offer = ['offers' => ['fixture' => ['target' => 'fixture', 'finalPrice' => 1]]];
        $stores = ['alpha' => ['sellerId' => 21, 'botToken' => '101:fixture'] + $offer];
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($stores, JSON_THROW_ON_ERROR));
        verifyDraftApi(PanelAccess::allows($seller, 'tickets.php'), 'The single-store legacy seller may still use the local ticket inbox');
        $stores['beta'] = ['sellerId' => 22, 'botToken' => '202:fixture'] + $offer;
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($stores, JSON_THROW_ON_ERROR));
        verifyDraftApi(!PanelAccess::allows($seller, 'tickets.php')
            && !PanelAccess::allows($seller, 'tickets.php', 'POST', '99', 'reply')
            && PanelAccess::allows($support, 'tickets.php'), 'An unassigned seller cannot read or write the legacy inbox on a shared installation');
    } finally {
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS' . ($registration === false ? '' : '=' . $registration));
    }
    echo "A06 ticket isolation: two shops, shared customer and references, scoped lists, messages, attachments, roles and closure passed.\n";
}
