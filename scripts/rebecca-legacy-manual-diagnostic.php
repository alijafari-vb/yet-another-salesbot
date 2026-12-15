<?php

declare(strict_types=1);

use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;
use Faoxima\Services\Subscriptions\ServiceSearch;

function legacyManualDeliveryAudit(PDO $pdo, string $schema, ?string $backupDirectory): array
{
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $pdo->beginTransaction();
    try {
        $visible = ServiceSearch::ADMIN_STATUS;
        $rows = $pdo->query("SELECT i.id_invoice,i.id_user,i.Service_location,i.time_sell,i.username,i.user_info,
            s.provider_id AS linked_provider_id,
            p.id,p.type,p.name_panel,p.code_panel,p.url_panel,p.api_key
            FROM admin_manual_subscription s
            JOIN (SELECT id_invoice,id_user,Service_location,time_sell,username,user_info FROM invoice WHERE $visible) i
                ON i.id_invoice=s.source_invoice AND BINARY i.id_invoice=BINARY s.source_invoice
                AND BINARY i.Service_location=BINARY s.panel_name AND BINARY i.username=BINARY s.username
            JOIN marzban_panel p ON p.name_panel=s.panel_name AND BINARY p.name_panel=BINARY s.panel_name
                AND BINARY p.code_panel=BINARY s.panel_code AND p.type='rebecca'
            WHERE EXISTS (SELECT 1 FROM admin_manual_sale d WHERE d.subscription_id=s.id AND d.state='delivered')
                AND NOT EXISTS (SELECT 1 FROM rebecca_account_claim c WHERE c.owner_kind='invoice' AND c.owner_id=i.id_invoice)
            ORDER BY BINARY i.id_invoice LIMIT 33")->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 32) {
            return ['status' => 'linked_delivery_inventory_limit'];
        }
        // Build the provider requests only from invoices with the same local evidence as the earlier audit.
        $candidates = [];
        foreach ($rows as $row) {
            $cache = json_decode((string) $row['user_info'], true);
            $credential = legacyManualDeliveryCredential($row['user_info']);
            if (($cache['panel_user_id'] ?? null) !== null || isset($cache['_rebecca_invoice_binding'])
                || ($cache['username'] ?? $row['username']) !== $row['username']
                || !preg_match('/\A[a-zA-Z0-9._@-]{3,32}\z/', $row['username'])
                || $credential === null) {
                continue;
            }

            try {
                $bound = Claims::forPanel($pdo, $row) !== null;
            } catch (InvalidArgumentException) {
                $bound = false;
            }
            if (!$bound || isset($candidates[$row['id_invoice']])) {
                return ['status' => 'linked_delivery_binding_ambiguous'];
            }
            $row['url_panel'] = Rebecca::rebeccaGetBaseUrl($row['url_panel']);
            $row['invoice_credential'] = $credential;
            $candidates[$row['id_invoice']] = $row;
        }
    } finally {
        $pdo->rollBack();
    }

    $observations = [];
    $unexpected = [];
    $outcomes = [];
    $deadline = hrtime(true) + 32_000_000_000;
    foreach ($candidates as $row) {
        if (hrtime(true) > $deadline) {
            return ['status' => 'diagnostic_budget_exceeded', 'candidates' => count($candidates),
                'checked' => count($observations), 'alias_results' => (object) $outcomes];
        }
        $reply = legacyManualDeliveryGet($row, '/api/user/' . rawurlencode($row['username']));
        $observation = [$row, legacyManualDeliveryReply($reply, $row['username'])];
        $reason = $observation[1]['result'];
        $outcomes[$reason] = ($outcomes[$reason] ?? 0) + 1;
        $observations[] = $observation;

        $status = (int) ($reply['status'] ?? 0);
        if (empty($reply['error']) && empty($reply['errno']) && $status < 500
            && !in_array($status, [401, 403, 429], true) && $reason !== 'account_absent'
            && ($status !== 200 || ($reply['body'] ?? '') === '')) {
            $unexpected[] = $observation;
        }
    }

    $summary = ['candidates' => count($observations), 'alias_results' => (object) $outcomes];
    $target = count($unexpected) === 1 ? $unexpected[0] : (count($observations) === 1 ? $observations[0] : null);
    if ($target === null) {
        return ['status' => match (true) {
            $observations === [] => 'no_matching_delivery',
            $unexpected === [] => 'unexpected_response_not_reproduced',
            default => 'multiple_unexpected_responses',
        }] + $summary;
    }
    [$row, $alias] = $target;
    $name = $row['username'];
    $listed = legacyManualDeliveryGet($row, '/api/users?limit=2&links=false&username=' . rawurlencode($name) . '&offset=0');
    $list = legacyManualDeliveryReply($listed, $name, list: true);
    $listBody = json_decode(is_string($listed['body'] ?? null) ? $listed['body'] : '');
    $linkedId = Rebecca::canonicalUserId($row['linked_provider_id']);
    $listedId = $list['result'] === 'exact_account_visible' ? Rebecca::canonicalUserId($listBody->users[0]->id ?? null) : null;
    [$backupStatus, $backupId] = $linkedId === null && $listedId === null && $backupDirectory !== null
        ? legacyManualDeliveryBackupId($schema, $backupDirectory, $row) : ['not_needed', null];
    $checkId = $linkedId ?? $listedId ?? $backupId;
    $byId = ['result' => 'provider_id_unavailable'];
    $credentialResult = 'unavailable';
    if ($checkId !== null) {
        $reply = legacyManualDeliveryGet($row, '/api/users/by-id/' . $checkId);
        $byId = legacyManualDeliveryReply($reply, $name, $checkId);
        $body = json_decode(is_string($reply['body'] ?? null) ? $reply['body'] : '');
        if (($reply['status'] ?? null) === 200 && empty($reply['errno']) && Rebecca::canonicalUserId($body->id ?? null) === $checkId) {
            $link = Rebecca::rebeccaSubscriptionUrl(['subscription_url' => $body->subscription_urls->{'username-key'} ?? null],
                $row['url_panel']);
            $key = $body->credential_key ?? legacyManualDeliveryCredential($link);
            $address = $body->subadress ?? null;
            if (is_string($key) || is_string($address)) {
                $credentialResult = ((is_string($key) && hash_equals($row['invoice_credential'], $key))
                    || (is_string($address) && hash_equals($row['invoice_credential'], $address))) ? 'matches' : 'different';
            }
        }
    }
    return ['status' => count($unexpected) === 1 ? 'unexpected_response_reproduced' : 'matched_delivery_observed'] + $summary
        + ['by_alias' => $alias, 'exact_list' => $list, 'by_id' => $byId,
            'by_id_source' => match (true) {
                $linkedId !== null => 'linked_delivery', $listedId !== null => 'exact_list',
                $backupId !== null => 'matching_backup_invoice', default => 'none',
            },
            'backup_id_status' => $backupStatus, 'invoice_credential_vs_by_id' => $credentialResult,
            'linked_id_vs_list_id' => $linkedId === null || $listedId === null ? 'unavailable'
                : ($linkedId === $listedId ? 'same' : 'different')];
}

function legacyManualDeliveryCredential(mixed $raw): ?string
{
    $cache = is_string($raw) ? json_decode($raw, true) : null;
    $link = is_array($cache) ? ($cache['subscription_url'] ?? null) : $raw;
    $path = ServiceDelivery::rxValidSubscriptionUrl($link) ? parse_url($link, PHP_URL_PATH) : null;
    return is_string($path) && preg_match('~/([A-Za-z0-9_-]{16,128})/?\z~D', $path, $parts) ? $parts[1] : null;
}

function legacyManualDeliveryBackupId(string $schema, string $directory, array $row): array
{
    try {
        $snapshot = LegacyRebeccaBackup::scan($directory, $schema, ['invoice' => [$row['id_invoice'] => true]]);
    } catch (Throwable) {
        return ['backup_scan_failed', null];
    }
    if ($snapshot['status'] !== 'backup_scanned') {
        return [$snapshot['status'], null];
    }
    $ids = [];
    foreach ($snapshot['rows']['invoice'][$row['id_invoice']] ?? [] as $past) {
        foreach (['id_invoice', 'id_user', 'username', 'Service_location', 'time_sell'] as $field) {
            if (!isset($past[strtolower($field)]) || (string) $past[strtolower($field)] !== (string) $row[$field]) {
                continue 2;
            }
        }
        $raw = $past['user_info'] ?? null;
        $cache = is_string($raw) ? json_decode($raw, true) : null;
        $key = legacyManualDeliveryCredential($raw);
        $id = Rebecca::canonicalUserId($cache['panel_user_id'] ?? null);
        if ($key !== null && $id !== null && hash_equals($row['invoice_credential'], $key)) {
            $ids[$id] = $id;
        }
    }
    return match (count($ids)) {
        0 => ['matching_backup_id_missing', null],
        1 => ['matching_backup_id_found', reset($ids)],
        default => ['matching_backup_id_ambiguous', null],
    };
}

function legacyManualDeliveryGet(array $panel, string $path): array
{
    return Rebecca::rebeccaApiRequest(['panel' => $panel, 'api_key' => $panel['api_key']], 'GET', $path,
        redactUrl: true, timeout: 4);
}

/** Keep all provider values in memory and return only fixed reason codes and transport counters. */
function legacyManualDeliveryReply(array $reply, string $name, ?string $expectedId = null, bool $list = false): array
{
    $status = (int) ($reply['status'] ?? 0);
    $errno = (int) ($reply['errno'] ?? 0);
    $raw = is_string($reply['body'] ?? null) ? $reply['body'] : '';
    $body = json_decode($raw);
    $shape = match (true) {
        trim($raw) === '' => 'empty',
        $body instanceof stdClass => 'json_object',
        is_array($body) => 'json_array',
        json_last_error() === JSON_ERROR_NONE => 'json_scalar',
        preg_match('/\A\s*<(?:!doctype\s+html|html\b|head\b|body\b)/i', $raw) === 1 => 'html',
        default => 'non_json',
    };
    $detail = $body->detail ?? null;
    $known = $body instanceof stdClass && get_object_vars($body) === ['detail' => 'User not found'];
    $result = match (true) {
        $errno === CURLE_OPERATION_TIMEDOUT => 'timeout',
        $errno !== 0 || $status === 0 => 'transport_failed',
        $status >= 500 => 'upstream_failed',
        $status >= 300 && $status < 400 => 'redirect',
        in_array($status, [401, 403], true) => 'denied',
        $status === 429 => 'rate_limited',
        $status === 404 && !$list && $known => 'account_absent',
        $status === 404 && is_string($detail) && strtolower($detail) === 'not found' => 'generic_route_not_found',
        $status === 404 => 'unrecognized_not_found',
        $status === 405 => 'method_not_allowed',
        $status === 409 && $detail === 'Username has been reassigned. Use the user ID.' => 'username_reassigned',
        $status === 409 => 'unclassified_conflict',
        in_array($status, [400, 422], true) => 'request_rejected',
        $status !== 200 => 'unexpected_status',
        $shape !== 'json_object' => 'invalid_success_body',
        $list && ($body->total ?? null) === 0 && ($body->users ?? null) === [] => 'exact_list_empty',
        $list && (($body->total ?? null) !== 1 || !is_array($body->users ?? null) || count($body->users) !== 1)
            => 'exact_list_unverified',
        default => 'inspect_identity',
    };
    if ($result === 'inspect_identity') {
        $user = $list ? $body->users[0] : $body;
        $id = Rebecca::canonicalUserId($user->id ?? null);
        $result = match (true) {
            ($user->username ?? null) !== $name => 'alias_mismatch',
            $id === null => 'provider_id_missing_or_invalid',
            $expectedId !== null && $id !== $expectedId => 'provider_id_mismatch',
            ($user->status ?? null) === 'deleted' => 'account_marked_deleted',
            !in_array($user->status ?? null, ['active', 'disabled', 'expired', 'limited', 'on_hold'], true) => 'account_status_unverified',
            default => 'exact_account_visible',
        };
    }
    return ['result' => $result, 'status_code' => $status, 'body_shape' => $shape, 'curl_errno' => $errno];
}
