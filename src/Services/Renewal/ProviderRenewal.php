<?php

namespace Faoxima\Services\Renewal;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use PDO;
use Throwable;

final class ProviderRenewal
{
    public static function apply($provider, array $panel, array $product, string $username, ?array $target, array $options)
    {
        $source = (string) ($options['source'] ?? '');
        $wallet = in_array($source, ['wallet','miniapp'], true);
        $rebecca = ($panel['type'] ?? '') === 'rebecca';
        try {
            if (!$rebecca && isset($options['_rebecca'])) {
                return ['status' => false, 'code' => 'rebecca_claim_unverified', 'no_mutation' => true];
            }
            if ($rebecca || $wallet) {
                $pdo = Db::getDatabaseConnection();
                if ($pdo instanceof PDO) {
                    $installed = RebeccaAccountClaims::available($pdo);
                    $reference = null;
                    if ($wallet && !$installed) {
                        try {
                            $reference = self::stagedInvoiceReference($pdo, $panel, $username, $options, false);
                        } catch (\PDOException $error) {
                            if (!in_array($error->getCode(), ['42S02', '42S22'], true)) {
                                throw $error;
                            }
                        }
                    } elseif ($installed) {
                        $reference = self::stagedInvoiceReference($pdo, $panel, $username, $options, $rebecca);
                    }
                    if ((!$rebecca || !$installed) && $reference !== null) {
                        return ['status' => false, 'code' => 'rebecca_claim_unverified', 'no_mutation' => true];
                    }
                    if ($rebecca && $installed && ($wallet || $source === 'payment')) {
                        if ($reference === null || (isset($options['selected_invoice']) && $options['selected_invoice'] !== $reference['invoice'])) {
                            return ['status' => false, 'code' => 'rebecca_claim_unverified', 'no_mutation' => true];
                        }
                        $options['selected_invoice'] = $reference['invoice'];
                        if ($wallet) {
                            $options['_rebecca'] = $reference;
                        }
                    }
                    if ($rebecca && $installed && !is_string($options['selected_invoice'] ?? null)) {
                        return ['status' => false, 'code' => 'rebecca_claim_unverified', 'no_mutation' => true];
                    }
                }
            }
        } catch (Throwable) {
            return ['status' => false, 'code' => 'rebecca_claim_unverified', 'no_mutation' => true];
        }
        return $provider->extend(
            $panel['Methodextend'] ?? '', $product['Volume_constraint'], $product['Service_time'],
            $username, $product['code_product'], $panel['code_panel'], $target, $options
        );
    }

    private static function stagedInvoiceReference(PDO $pdo, array $panel, string $username, array $options, bool $checkPanel): ?array
    {
        $ref = (string) ($options['ref'] ?? '');
        $actor = (string) ($options['id_user'] ?? '');
        if ($ref === '' || $actor === '') {
            return null;
        }
        if (in_array($options['source'] ?? '', ['wallet','miniapp'], true)) {
            $stmt = $pdo->prepare("SELECT value FROM service_other WHERE id_user=? AND BINARY username=? AND type='wallet_renewal'
                AND status='pending' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value),value,NULL),'$.operation_id'))=? LIMIT 2");
            $stmt->execute([$actor, $username, $ref]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $order = count($rows) === 1 ? json_decode($rows[0], true) : [];
            if (($checkPanel && ($order['panel'] ?? null) !== $panel['name_panel']) || ($order['wallet_state'] ?? null) !== 'dispatching') {
                return null;
            }
            $proof = $order['_rebecca'] ?? null;
            return is_array($proof) && ($proof['invoice'] ?? null) === ($order['invoice_id'] ?? '')
                && ($proof['actor'] ?? null) === $actor ? $proof : null;
        }
        if (($options['source'] ?? '') !== 'payment') {
            return null;
        }
        $stmt = $pdo->prepare('SELECT id_invoice FROM Payment_report WHERE BINARY id_order=? AND BINARY id_user=? LIMIT 2');
        $stmt->execute([$ref, $actor]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $tag = count($rows) === 1 ? explode('|', (string) $rows[0], 2) : [];
        $parts = explode('%', $tag[1] ?? '', 2);
        if (($tag[0] ?? null) !== 'getextenduser' || $parts[0] !== $username || empty($parts[1])) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT value FROM service_other WHERE id_user=? AND BINARY username=? AND type='extend_user'
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value),value,NULL),'$.id_order'))=? LIMIT 2");
        $stmt->execute([$actor, $username, $parts[1]]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $order = count($rows) === 1 ? json_decode($rows[0], true) : [];
        return is_string($order['invoice_id'] ?? null) && $order['invoice_id'] !== '' ? ['invoice' => $order['invoice_id']] : null;
    }

    /** Resolve exemptions from the source journal under the service lease. */
    public static function stagedOwned(PDO $pdo, array $invoice, array $proof, array $options): ?array
    {
        $source = (string) ($options['source'] ?? '');
        $ref = (string) ($options['ref'] ?? '');
        switch ($source) {
            case 'wallet':
            case 'miniapp':
                $row = self::walletRecord($pdo, $invoice, $proof, $ref);
                return $row === null ? null : ['service' => $row];
            case 'payment':
                $stmt = $pdo->prepare("SELECT target_state FROM payment_fulfillment WHERE BINARY id_order=?
                    AND operation_type='getextenduser' AND state IN ('applying','reconciling')");
                $stmt->execute([$ref]);
                return (Claims::decode($stmt->fetchColumn() ?: null)['_rebecca'] ?? null) === $proof
                    && (self::stagedInvoiceReference($pdo, [], $invoice['username'], $options + ['id_user' => $invoice['id_user']], false)['invoice'] ?? null) === $invoice['id_invoice']
                    ? ['payment' => $ref] : null;
            case 'reservation':
                $id = (int) ($options['reservation_id'] ?? 0);
                $token = $options['lock_owner'] ?? '';
                if ($id < 1 || $ref !== 'reservation:' . $id || $token === '') {
                    return null;
                }
                $row = ReservationRecovery::reservationFetch($pdo, $id);
                return $row !== null && $row['status'] === 'processing' && $row['processing_token'] === $token
                    && (int) $row['lease_expires_at'] > time()
                    && self::queueMatches($row, $invoice, $proof) ? ['queue' => $id] : null;
            case ManualSaleProvisioning::SOURCE:
                if ($ref === '' || ($options['op_id'] ?? null) !== $ref) {
                    return null;
                }
                $stmt = $pdo->prepare("SELECT o.evidence FROM admin_manual_sale o JOIN admin_manual_subscription s ON s.id=o.subscription_id
                    WHERE BINARY o.id=? AND BINARY s.source_invoice=? AND BINARY o.username=? AND BINARY o.panel_name=?
                    AND o.order_kind='renew' AND o.state IN ('provisioning','review')");
                $stmt->execute([$ref, $invoice['id_invoice'], $invoice['username'], $invoice['Service_location']]);
                $evidence = Claims::decode($stmt->fetchColumn() ?: null);
                return is_array($evidence) && (!isset($evidence['_rebecca']) || $evidence['_rebecca'] === $proof)
                    ? ['manual' => $ref] : null;
            case 'admin':
                return [];
            default:
                return null;
        }
    }

    public static function walletRecord(PDO $pdo, array $invoice, array $proof, string $ref): ?int
    {
        $stmt = $pdo->prepare("SELECT id,value FROM service_other WHERE BINARY id_user=? AND BINARY username=?
            AND type='wallet_renewal' AND status='pending'
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value),value,NULL),'$.operation_id'))=? LIMIT 2");
        $stmt->execute([$invoice['id_user'], $invoice['username'], $ref]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $order = count($rows) === 1 ? Claims::decode($rows[0]['value']) : null;
        return ($order['_rebecca'] ?? null) === $proof && ($order['invoice_id'] ?? null) === $invoice['id_invoice']
            && ($order['panel'] ?? null) === $invoice['Service_location']
            && in_array($order['wallet_state'] ?? null, ['dispatching','uncertain'], true) ? (int) $rows[0]['id'] : null;
    }

    private static function queueMatches(array $row, array $invoice, array $proof): bool
    {
        $metadata = Claims::decode($row['fulfillment'] ?? null);
        return $row['id_invoice'] === $invoice['id_invoice'] && (string) $row['id_user'] === (string) $invoice['id_user']
            && $row['name_panel'] === $invoice['Service_location'] && $row['username'] === $invoice['username']
            && $row['service_key'] === ReservationStore::serviceKey($invoice['id_invoice'], '', '')
            && ($metadata['_rebecca'] ?? null) === $proof && ($metadata['_rebecca_provider_id'] ?? null) === $proof['id'];
    }

    public static function stagedTerms(array $plan): array
    {
        if (!is_int($plan['data_limit'] ?? null) || !is_int($plan['expire'] ?? null)) {
            return [];
        }
        $pending = !empty($plan['target_pending']);
        $fields = ['data_limit' => $plan['data_limit'], 'expire' => $pending ? 0 : $plan['expire']];
        if ($pending) {
            $fields += ['status' => 'on_hold', 'on_hold_expire_duration' => (int) $plan['target_pending_duration']];
        } elseif (!empty($plan['enable'])) {
            $fields['status'] = 'active';
        }
        return $fields;
    }

    /** Validate on the live account while its shared service lease is held. */
    public static function verifiedStaged(array $operation, RebeccaAccountClaims $claim, array $invoice, array $live): bool
    {
        $target = Claims::decode($operation['target_state'] ?? null);
        return ($operation['state'] ?? null) === 'verified' && in_array($operation['stage'] ?? '', ['done','reconciled'], true)
            && ($operation['id_invoice'] ?? null) === $invoice['id_invoice']
            && ($operation['name_panel'] ?? null) === $invoice['Service_location'] && ($operation['username'] ?? null) === $invoice['username']
            && ($operation['service_key'] ?? null) === ReservationStore::serviceKey($invoice['id_invoice'], '', '')
            && ($target['_rebecca'] ?? null) === $claim->invoiceEvidence($invoice)
            && ($target['_rebecca_provider_id'] ?? null) === ($live['panel_user_id'] ?? null)
            && RebeccaAccountClaims::exactTerms($live, self::stagedTerms($target));
    }

    public static function stagedQueue(PDO $pdo, string $ref, array $invoice, array $proof, string $source = 'payment'): ?array
    {
        $read = $pdo->prepare("SELECT * FROM queued_renewal WHERE BINARY payment_ref=? AND BINARY id_invoice=?
            AND BINARY id_user=? AND BINARY username=? AND BINARY name_panel=?
            AND status IN ('pending','processing','retry','reconciling','applied') LIMIT 2");
        $read->execute([$ref, $invoice['id_invoice'], $invoice['id_user'], $invoice['username'], $invoice['Service_location']]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        $sources = $source === 'wallet' ? ['wallet','miniapp'] : [$source];
        if (count($rows) !== 1 || !self::queueMatches($rows[0], $invoice, $proof)
            || !in_array(Claims::decode($rows[0]['fulfillment'] ?? null)['source'] ?? null, $sources, true)) {
            return null;
        }
        $owned = self::stagedOwned($pdo, $invoice, $proof, ['source' => $source, 'ref' => $ref]);
        $saved = Claims::decode($rows[0]['fulfillment']);
        return $owned !== null && ($saved['_renewal_source_record'] ?? $owned) === $owned
            && SubscriptionInvoice::stagedPending($pdo, $invoice, $owned + ['queue' => $rows[0]['id']]) === null
            ? $rows[0] : null;
    }

    public static function walletRenewalOutcome(mixed $result): string
    {
        if (self::renewalIsPending($result)) {
            return 'pending';
        }
        if (is_array($result) && !empty($result['status'])) {
            return 'applied';
        }
        return is_array($result) && ($result['no_mutation'] ?? false) === true ? 'refundable' : 'uncertain';
    }

    public static function renewalFailureKnown($extend): bool
    {
        $code = is_array($extend) ? (string) ($extend['code'] ?? '') : '';
        if (in_array($code, ['panel_policy_unsupported', 'panel_credit_suspended'], true)) return true;
        return in_array($code, ['admin_blocked', 'pending_unsupported', 'result_not_usable', 'invalid_purchase', 'unknown_renewal_method', 'unsupported_renewal_method', 'unknown_policy', 'panel_state_unavailable', 'panel_read_failed', 'user_missing', 'renewal_in_progress', 'renewal_lock_unavailable', 'renewal_schema_unavailable', 'queued_renewal_exists', 'trigger_unavailable', 'trigger_date_required', 'trigger_date_invalid', 'trigger_date_expired', 'policy_invalid', 'reservation_unsupported'], true);
    }

    public static function renewalIsPending($extend): bool
    {
        return is_array($extend) && !empty($extend['pending_verification']);
    }

    public static function renewalContext($runtimePdo, $panel, string $username, ?string $expectedInvoice = null): array
    {
        $type = is_array($panel) ? (string) ($panel['type'] ?? '') : '';
        $adminBlocked = false;
        $invoiceId = null;
        $invoiceStatus = null;
        $pdo = $runtimePdo;
        if ($pdo instanceof PDO && is_array($panel) && $username !== '') {
            try {
                $sql = 'SELECT id_invoice, Status FROM invoice WHERE username = ? AND Service_location = ?';
                $params = [$username, (string) ($panel['name_panel'] ?? '')];
                if ($expectedInvoice !== null) {
                    $sql .= ' AND BINARY username = ? AND id_invoice = ? AND BINARY id_invoice = ?';
                    array_push($params, $username, $expectedInvoice, $expectedInvoice);
                }
                $stmt = $pdo->prepare($sql . ' ORDER BY time_sell DESC LIMIT 1');
                $stmt->execute($params);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $invoiceId = (string) $row['id_invoice'];
                    $invoiceStatus = $row['Status'] === null ? null : (string) $row['Status'];
                }
                $adminBlocked = $invoiceStatus === 'disablebyadmin';
            } catch (Throwable $e) {
                $adminBlocked = false;
            }
        }
        return ['pending_supported' => \Faoxima\Services\Renewal\Plans::renewalPendingSupported($type), 'admin_blocked' => $adminBlocked || ($expectedInvoice !== null && $invoiceId !== $expectedInvoice), 'panel_type' => $type, 'invoice_id' => $invoiceId, 'invoice_status' => $invoiceStatus];
    }

    public static function renewalPlanForSnapshot($runtimePdo, array $snapshot, $panel, string $username, string $policy, bool $resetUsage, $volumeGb, $days, string $method = '', ?int $now = null, array $logCtx = []): array
    {
        $ctx = self::renewalContext($runtimePdo, $panel, $username, $logCtx['expected_invoice'] ?? null);
        $ctx['method'] = $method;
        $plan = \Faoxima\Services\Renewal\Plans::renewalCompute($now ?? time(), $policy, $resetUsage, $snapshot, $volumeGb, $days, $ctx);
        if (empty($plan['ok']) && empty($logCtx['quiet'])) {
            \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log((string) ($logCtx['stage'] ?? 'plan'), (string) ($plan['reason'] ?? 'plan_refused'), array_merge($logCtx, [
                'panel' => $panel,
                'username' => $username,
                'invoice_id' => ($logCtx['invoice_id'] ?? '') !== '' ? $logCtx['invoice_id'] : ($ctx['invoice_id'] ?? null),
                'invoice_status' => $ctx['invoice_status'] ?? null,
                'admin_blocked' => !empty($ctx['admin_blocked']),
                'method' => $method,
                'policy' => $policy,
                'volume_gb' => $volumeGb,
                'days' => $days,
                'snapshot' => $snapshot,
                'plan' => $plan,
                'mutation' => 'none',
                'detail' => isset($plan['unusable']) ? 'unusable=' . $plan['unusable'] : null,
            ]));
        }
        return $plan;
    }

    public static function renewalPreviewForService($runtimePdo, $managePanel, $panel, string $username, $purchasedVolumeGb, $purchasedDays, array $opts = []): array
    {
        if (!is_array($panel) || ($panel['type'] ?? '') === 'Manualsale' || (method_exists(\Faoxima\Services\Fulfillment\StockPresentation::class, 'nmPanelNationalEnabled') && \Faoxima\Services\Fulfillment\Inventory::nmPanelNationalEnabled($panel))) {
            return ['ok' => true, 'blocked' => false, 'plan' => null, 'text' => '', 'mode' => 'delivery'];
        }
        $logCtx = [
            'stage' => (string) ($opts['stage'] ?? 'preview'),
            'invoice_id' => (string) ($opts['id_invoice'] ?? ''),
            'ref' => (string) ($opts['ref'] ?? ''),
            'panel' => $panel,
            'username' => $username,
            'method' => (string) ($panel['Methodextend'] ?? ''),
            'volume_gb' => $purchasedVolumeGb,
            'days' => $purchasedDays,
        ];
        $mode = \Faoxima\Services\Renewal\Plans::renewalMode($panel['Methodextend'] ?? '');
        if ($mode === null) {
            $plan = ['ok' => false, 'reason' => 'unknown_renewal_method'];
            \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log($logCtx['stage'], 'unknown_renewal_method', $logCtx);
            return ['ok' => false, 'blocked' => true, 'plan' => $plan, 'reason' => 'unknown_renewal_method', 'text' => \Faoxima\Services\Renewal\RenewalText::rxRenewalReasonText('unknown_renewal_method'), 'mode' => 'immediate'];
        }
        $snapshot = is_array($opts['snapshot'] ?? null) ? $opts['snapshot'] : \Faoxima\Services\Fulfillment\ProviderState::panelSnapshot($managePanel, (string) ($panel['name_panel'] ?? ''), $username, (string) ($panel['type'] ?? ''));
        if (!empty($snapshot['ok']) && empty($snapshot['exists'])) {
            \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log($logCtx['stage'], 'user_missing', $logCtx + ['snapshot_error' => $snapshot['error'] ?? null]);
            return ['ok' => false, 'blocked' => true, 'plan' => null, 'reason' => 'user_missing', 'text' => \Faoxima\Services\Renewal\RenewalText::rxRenewalReasonText('user_missing'), 'mode' => !empty($mode['queued']) ? 'reservation' : 'immediate'];
        }
        $snapshotOk = !empty($snapshot['ok']);
        if (!empty($mode['queued'])) {
            return \Faoxima\Services\Renewal\ReservationOrders::reservationPreview($runtimePdo, $panel, $username, $snapshotOk ? $snapshot : null, $purchasedVolumeGb, $purchasedDays, $opts);
        }
        if (!$snapshotOk) {
            \Faoxima\Services\Renewal\RenewalLog::rx_renewal_log($logCtx['stage'], 'panel_unreachable', $logCtx + ['snapshot' => $snapshot]);
            return ['ok' => false, 'blocked' => false, 'plan' => null, 'reason' => 'panel_unreachable', 'text' => \Faoxima\Services\Renewal\RenewalText::rxRenewalText('reason_panel_unreachable'), 'mode' => 'immediate'];
        }
        $plan = self::renewalPlanForSnapshot($runtimePdo, $snapshot, $panel, $username, (string) $mode['policy'], !empty($mode['reset_usage']), $purchasedVolumeGb, $purchasedDays, (string) $mode['method'], null, $logCtx);
        return [
            'ok' => !empty($plan['ok']),
            'blocked' => empty($plan['ok']),
            'plan' => $plan,
            'reason' => (string) ($plan['reason'] ?? ''),
            'text' => \Faoxima\Services\Renewal\RenewalText::rxRenewalPreviewText($plan),
            'mode' => 'immediate',
        ];
    }

    public static function renewalIsAppliedVerified($extend, $afterState = null): bool
    {
        if (!is_array($extend) || empty($extend['status']) || self::renewalIsPending($extend)) {
            return false;
        }
        if (!empty($extend['queued']) || !empty($extend['stock']) || !empty($extend['subscription_url']) || !empty($extend['file_ext'])) {
            return false;
        }
        if (is_array($extend['rx_renewal'] ?? null)) {
            $renewal = $extend['rx_renewal'];
            return !empty($renewal['verified']) && is_array($renewal['before'] ?? null) && is_array($renewal['after'] ?? null);
        }
        return !empty($extend['reconciled']) && is_array($afterState);
    }

    public static function renewalSameLinkSupported($panelType): bool
    {
        return in_array((string) $panelType, ['marzban', 'pasarguard'], true);
    }

    public static function renewalSyncInvoiceName($idInvoice, $productName): bool
    {
        $idInvoice = trim((string) $idInvoice);
        $productName = trim((string) $productName);
        if ($idInvoice === '' || $productName === '' || !\Faoxima\Core\Database\Db::runtimeReady() || !\Faoxima\Core\Database\Db::runtimeReady()) {
            return false;
        }
        try {
            $row = \Faoxima\Core\Database\Db::select('invoice', 'name_product', 'id_invoice', $idInvoice, 'select');
            if (!is_array($row) || (string) ($row['name_product'] ?? '') === $productName) {
                return false;
            }
            \Faoxima\Core\Database\Db::update('invoice', 'name_product', $productName, 'id_invoice', $idInvoice);
            return true;
        } catch (Throwable $e) {
            \Faoxima\Payments\Fulfillment\PaymentPolicy::log('RENEWAL_INVOICE_NAME_SYNC_FAILED', $e->getMessage(), ['id_invoice' => $idInvoice]);
            return false;
        }
    }
}
