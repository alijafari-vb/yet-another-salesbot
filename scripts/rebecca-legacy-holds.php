<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;

/** A private release record with references to independently verified connections. */
function legacyReadHolds(string $path, string $schema): array
{
    $stream = is_file($path) ? @fopen($path, 'rb') : false;
    if ($stream === false) {
        throw new InvalidArgumentException('hold_manifest_unreadable');
    }
    try {
        $mode = (int) (fstat($stream)['mode'] ?? 0);
        if (($mode & 0170077) !== 0100000) {
            throw new InvalidArgumentException('hold_manifest_not_private');
        }
        $json = stream_get_contents($stream, 32769);
    } finally {
        fclose($stream);
    }
    $manifest = is_string($json) && strlen($json) <= 32768 ? json_decode($json, true) : null;
    $rows = $manifest['invoices'] ?? null;
    if (($manifest['format'] ?? null) !== 'yasb-rebecca-continuity-v1' || ($manifest['schema'] ?? null) !== $schema
        || !is_array($rows) || !array_is_list($rows) || $rows === [] || count($rows) > 32) {
        throw new InvalidArgumentException('hold_manifest_invalid');
    }
    $holds = [];
    foreach ($rows as $row) {
        $id = $row['invoice_id'] ?? null;
        $customer = $row['customer_id'] ?? null;
        $panel = $row['panel_id'] ?? null;
        $username = $row['username'] ?? null;
        $reason = $row['reason'] ?? null;
        $continuity = $row['continuity'] ?? null;
        $receipt = $row['receipt_sha256'] ?? null;
        if (!is_array($row) || count($row) !== 7 || !is_string($id) || !preg_match('/\A[\x21-\x7e]{1,200}\z/', $id)
            || isset($holds[$id]) || !is_string($customer) || !preg_match('/\A[\x21-\x7e]{1,200}\z/', $customer)
            || !is_string($panel) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $panel)
            || !is_string($username) || !preg_match('/\A[A-Za-z0-9._@-]{3,32}\z/', $username)
            || !in_array($reason, ['historical_credential_missing', 'provider_account_not_found'], true)
            || !in_array($continuity, ['existing_direct_connection', 'verified_replacement_connection', 'retired_trial'], true)
            || !is_string($receipt) || !preg_match('/\A[a-f0-9]{64}\z/', $receipt) || $receipt === str_repeat('0', 64)) {
            throw new InvalidArgumentException('hold_manifest_invalid');
        }
        $holds[$id] = [$id, $customer, $panel, $username, $reason, $continuity, $receipt];
    }
    if (count(array_unique(array_column($holds, 6))) !== count($holds)) {
        throw new InvalidArgumentException('hold_manifest_receipt_reused');
    }
    return $holds;
}

function legacyHoldProof(PDO $pdo, Claims $claims, array $panel, array $row, string $reason, array $hold, int $deadline): ?string
{
    if (array_slice($hold, 0, 5) !== [$row['id_invoice'], (string) $row['id_user'], (string) $panel['id'], $row['username'], $reason]
        || hrtime(true) > $deadline) {
        return null;
    }
    $existing = $pdo->prepare("SELECT 1 FROM rebecca_account_claim WHERE owner_kind='invoice' AND owner_id=?");
    $existing->execute([$row['id_invoice']]);
    if ($existing->fetchColumn() !== false) {
        return null;
    }
    if ($hold[5] === 'retired_trial') {
        return legacyRetiredTrialProof($pdo, $claims, $panel, $row, $reason, $hold, $deadline);
    }
    $evidence = $claims->legacyAuditOwnership(Claims::INVOICE, $row, $reason, $deadline);
    if ($reason === 'provider_account_not_found' && $evidence !== ['local_provider_id_present', 'by_id_absent', 'by_alias_absent']) {
        return null;
    }
    if ($reason === 'historical_credential_missing' && $evidence !== ['local_provider_id_unavailable', 'historical_link_absent']
        && $evidence !== ['local_provider_id_unavailable', 'historical_link_not_supported']) {
        return null;
    }
    return hash('sha256', serialize([$hold, $panel['code_panel'], $panel['url_panel'], $row['Service_location'],
        $row['Status'], $row['time_sell'], $row['user_info'], $row['subscription_token'], $evidence]));
}

/**
 * A separately reviewed trial disposition is not successful connection evidence.
 * This only retains an unclaimed, inaccessible local record. It never writes
 * an invoice, trial journal, provider account, or ownership claim.
 */
function legacyRetiredTrialProof(PDO $pdo, Claims $claims, array $panel, array $row, string $reason,
    array $hold, int $deadline): ?string
{
    if (!in_array($row['Status'], ['disabled', 'send_on_hold', 'on_hold'], true) || hrtime(true) > $deadline) {
        return null;
    }
    $query = $pdo->prepare("SELECT id,user_id,code_panel,username,state,source,created_at,updated_at
        FROM test_account_reservation WHERE BINARY id_invoice=? LIMIT 2");
    $query->execute([$row['id_invoice']]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    $trial = $rows[0] ?? [];
    if (count($rows) !== 1 || (string) $trial['user_id'] !== (string) $row['id_user']
        || $trial['code_panel'] !== $panel['code_panel'] || $trial['username'] !== $row['username']
        || $trial['state'] !== 'delivered') {
        return null;
    }
    // A trial journal alone cannot establish that the account was not later sold.
    $priceQuery = $pdo->prepare("SELECT price_product FROM invoice WHERE BINARY id_invoice=?
        AND BINARY id_user=? AND BINARY Service_location=? AND BINARY username=? LIMIT 2");
    $priceQuery->execute([$row['id_invoice'], $row['id_user'], $row['Service_location'], $row['username']]);
    $prices = $priceQuery->fetchAll(PDO::FETCH_COLUMN);
    if (count($prices) !== 1 || (is_numeric($prices[0]) && (float) $prices[0] > 0)) {
        return null;
    }
    // The operator's independent retirement receipt must explicitly resolve the
    // recorded price and any historical obligations, including unknown prices.
    $financial = legacyClaimOrderEvidence($pdo, $row);
    if (array_diff($financial, ['local_evidence_unclassified', 'invoice_service_payload']) !== [] || hrtime(true) > $deadline) {
        return null;
    }
    $evidence = $claims->legacyAuditOwnership(Claims::INVOICE, $row, $reason, $deadline, true);
    if ($reason === 'provider_account_not_found') {
        if ($evidence !== ['local_provider_id_present', 'by_id_absent', 'by_alias_absent']) {
            return null;
        }
    } elseif ($reason === 'historical_credential_missing') {
        if ($evidence !== ['local_provider_id_unavailable', 'historical_link_absent', 'by_alias_absent']
            && $evidence !== ['local_provider_id_unavailable', 'historical_link_absent',
                'by_alias_identity_visible', 'provider_status_disabled']) {
            return null;
        }
    } else {
        return null;
    }
    // A disabled/absent alias is only a lifecycle observation, not an ownership
    // proof. The independent operator receipt is bound to the exact local row.
    return hash('sha256', serialize([$hold, $panel['code_panel'], $panel['url_panel'], $row['Service_location'],
        $row['Status'], $row['time_sell'], $row['user_info'], $row['subscription_token'], $trial, $prices, $financial, $evidence]));
}
