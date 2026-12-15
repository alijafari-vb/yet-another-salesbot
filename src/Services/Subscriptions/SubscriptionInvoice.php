<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use PDO;
use PDOException;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Renewal\ReservationStore;

final class SubscriptionInvoice
{
    public static function holdChange(PDO $pdo, string $invoiceId): bool
    {
        return \Faoxima\Orders\Checkout\Checkout::holdConfirmation($pdo, 'subscription', 'change', $invoiceId);
    }

    public static function releaseChange(PDO $pdo, string $invoiceId): void
    {
        \Faoxima\Orders\Checkout\Checkout::releaseConfirmation($pdo, 'subscription', 'change', $invoiceId);
    }

    public static function canExtend(array $invoice): bool
    {
        return in_array($invoice['Status'] ?? '', [
            'active', 'sendedwarn', 'end_of_time', 'end_of_volume', 'expired', 'limited', 'send_on_hold', 'on_hold',
        ], true);
    }

    public static function find(PDO $pdo, string $owner, string $username, ?string $invoiceId = null): ?array
    {
        $params = [$owner, $username];
        $scope = 'id_user = ? AND BINARY username = ? AND ' . ServiceSearch::ADMIN_STATUS;
        if ($invoiceId !== null) {
            $scope .= ' AND BINARY id_invoice = ?';
            $params[] = $invoiceId;
        }
        $stmt = $pdo->prepare("SELECT * FROM invoice WHERE $scope LIMIT 2");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    }

    public static function sharesPanelAccount(PDO $pdo, array $invoice): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM invoice WHERE Service_location = ? AND BINARY username = ?
            AND BINARY id_invoice <> ? AND ' . ServiceSearch::ADMIN_STATUS . ' LIMIT 1');
        $stmt->execute([$invoice['Service_location'], $invoice['username'], $invoice['id_invoice']]);
        return $stmt->fetchColumn() !== false;
    }

    public static function forPanelEvent(PDO $pdo, string $username, ?string $panelCode): ?array
    {
        $sql = 'SELECT invoice.* FROM invoice WHERE username = ? AND BINARY username = ? AND ' . ServiceSearch::ADMIN_STATUS;
        $params = [$username, $username];
        if ($panelCode !== null) {
            if ($panelCode === '' || strlen($panelCode) > 191) {
                return null;
            }
            $sql .= ' AND EXISTS (SELECT 1 FROM marzban_panel AS panel WHERE panel.name_panel = invoice.Service_location AND BINARY panel.code_panel = ?)';
            $params[] = $panelCode;
        }
        $stmt = $pdo->prepare($sql . ' LIMIT 2');
        $stmt->execute($params);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function hasOpenTransfer(PDO $pdo, string $id): bool
    {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM service_other
                WHERE type IN ('change_location', 'transfertouser') AND status IN ('pending', 'review')
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value), value, NULL), '$.invoice_id')) = ? LIMIT 1");
            $stmt->execute([$id]);
            return $stmt->fetchColumn() !== false;
        } catch (\PDOException $error) {
            if (in_array($error->getCode(), ['42S02', '42S22'], true)) {
                return false;
            }
            throw $error;
        }
    }

    public static function pendingMutation(PDO $pdo, array $invoice, ?int $ignoreServiceOperation = null): ?string
    {
        $id = (string) $invoice['id_invoice'];
        $owner = (string) $invoice['id_user'];
        $name = (string) $invoice['username'];
        $queries = [
            ['برای این اشتراک درخواست بازگشت وجه باز است.',
                "SELECT 1 FROM cancel_service WHERE BINARY id_invoice = ? AND status IN ('waiting', 'processing') LIMIT 1", [$id]],
            ['عملیات قبلی این اشتراک هنوز در حال بررسی است.',
                "SELECT 1 FROM service_other WHERE id_user = ? AND BINARY username = ?
                 AND status IN ('pending', 'review', 'processing')
                 AND type IN ('wallet_renewal', 'extra_user', 'extra_time_user', 'change_location', 'transfertouser')
                 AND id <> ? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value), value, NULL), '$.invoice_id')), ?) = ?
                 LIMIT 1", [$owner, $name, $ignoreServiceOperation ?? 0, $id, $id]],
            ['پرداخت یکی از سفارش‌های این اشتراک هنوز باز است.',
                "SELECT 1 FROM Payment_report WHERE id_user = ?
                 AND LOWER(payment_Status) IN ('unpaid', 'waiting', 'pending', 'processing', 'reconciling', 'manual_review')
                 AND SUBSTRING_INDEX(id_invoice, '|', 1) IN ('getextenduser', 'getextravolumeuser', 'getextratimeuser')
                 AND BINARY SUBSTRING_INDEX(SUBSTRING_INDEX(id_invoice, '|', -1), '%', 1) = ? LIMIT 1", [$owner, $name]],
            ['ابتدا وضعیت تمدید رزرو‌شده را مشخص کنید.',
                "SELECT 1 FROM queued_renewal WHERE BINARY id_invoice = ? AND status IN ("
                 . \Faoxima\Services\Renewal\ReservationStore::unresolvedSql() . ') LIMIT 1', [$id]],
        ];
        foreach ($queries as [$message, $sql, $params]) {
            try {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
            } catch (\PDOException $error) {
                if ($error->getCode() === '42S22' && str_contains($sql, 'FROM cancel_service')) {
                    $stmt = $pdo->prepare("SELECT 1 FROM cancel_service WHERE id_user = ? AND BINARY username = ? AND status IN ('waiting', 'processing') LIMIT 1");
                    $stmt->execute([$owner, $name]);
                } else {
                    throw $error;
                }
            }
            if ($stmt->fetchColumn() !== false) {
                return $message;
            }
        }
        return null;
    }

    /**
     * Call under the staged service lease. Exclusions name a record already
     * selected by the caller through its own journal and identity checks.
     */
    public static function stagedPending(PDO $pdo, array $invoice, array $owned = []): ?string
    {
        $id = (string) $invoice['id_invoice'];
        $archive = self::archiveAttempt($invoice);
        if ($archive !== null && $archive !== ($owned['archive'] ?? null)) {
            return 'archive';
        }
        $cleanup = SubscriptionCleanup::pendingAttempt($invoice);
        if (($cleanup !== null && (empty($owned['cleanup']) || $owned['cleanup'] !== ($cleanup['token'] ?? null)))
            || ($cleanup === null && isset(SubscriptionCleanup::recordedAttempt($invoice)['_rebecca']))) {
            return 'cleanup';
        }
        $value = 'IF(JSON_VALID(value),value,NULL)';
        $localInvoice = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT($value,'$._rebecca.invoice')),
            JSON_UNQUOTE(JSON_EXTRACT($value,'$.invoice_id')), JSON_UNQUOTE(JSON_EXTRACT($value,'$.invoice')))";
        $queueStates = ReservationStore::unresolvedSql() . ",'uncertain','manual_review'";
        $checks = [
            ['refund', "SELECT 1 FROM cancel_service WHERE BINARY id_invoice=? AND status IN ('waiting','processing')
                AND id<>? LIMIT 1", [$id, $owned['refund'] ?? 0], true],
            ['service', "SELECT 1 FROM service_other WHERE status IN ('pending','review','processing')
                AND type IN ('wallet_renewal','extra_user','extra_time_user','extra_not_user','change_location','transfertouser',
                    'subscription_status','subscription_rotate')
                AND (BINARY $localInvoice=? OR ($localInvoice IS NULL AND BINARY id_user=? AND BINARY username=?))
                AND id<>? LIMIT 1", [$id, $invoice['id_user'], $invoice['username'], $owned['service'] ?? 0]],
            ['payment', "SELECT 1 FROM payment_fulfillment WHERE state IN ('applying','reconciling','manual_review')
                AND BINARY id_order<>?
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(target_state),target_state,NULL),'$._rebecca.invoice'))=?
                LIMIT 1", [$owned['payment'] ?? '', $id], true],
            ['queue', "SELECT 1 FROM queued_renewal WHERE BINARY id_invoice=? AND status IN ($queueStates)
                AND id<>? LIMIT 1", [$id, $owned['queue'] ?? 0]],
            ['renewal', "SELECT 1 FROM renewal_operation WHERE service_key=?
                AND (state IN ('applying','uncertain','reconciling','manual_review') OR (state='verified' AND finalize_state='pending'))
                AND BINARY op_id<>? LIMIT 1", [ReservationStore::serviceKey($id, '', ''), $owned['renewal'] ?? '']],
            ['manual sale', "SELECT 1 FROM admin_manual_subscription s JOIN admin_manual_sale o ON o.subscription_id=s.id
                WHERE BINARY s.source_invoice=? AND o.state IN ('provisioning','review') AND BINARY o.id<>? LIMIT 1",
                [$id, $owned['manual'] ?? '']],
            ['rename', "SELECT 1 FROM admin_manual_subscription s JOIN admin_manual_subscription_rename r ON r.subscription_id=s.id
                WHERE BINARY s.source_invoice=? AND r.state IN ('attempted','review') LIMIT 1", [$id], true],
        ];
        foreach ($checks as $check) {
            [$kind, $sql, $params, $optional] = $check + [3 => false];
            if (self::hasJournalRow($pdo, $sql, $params, $optional)) {
                return $kind;
            }
        }
        return null;
    }

    /**
     * Durable attempt evidence remains readable without the optional claim table.
     * This probe is only used when an entry point would otherwise fall back.
     */
    public static function hasStagedAttempt(PDO $pdo, array $invoice): bool
    {
        $id = (string) $invoice['id_invoice'];
        $value = 'IF(JSON_VALID(value),value,NULL)';
        return self::archiveAttempt($invoice) !== null || isset(SubscriptionCleanup::recordedAttempt($invoice)['_rebecca'])
            || self::hasJournalRow($pdo, "SELECT 1 FROM service_other WHERE status IN ('pending','review','processing')
                AND BINARY COALESCE(JSON_UNQUOTE(JSON_EXTRACT($value,'$._rebecca.invoice')),
                    JSON_UNQUOTE(JSON_EXTRACT($value,'$.identity.invoice')),
                    IF(JSON_EXTRACT($value,'$.rebecca_before_link') IS NOT NULL,
                        JSON_UNQUOTE(JSON_EXTRACT($value,'$.invoice_id')),NULL))=? LIMIT 1", [$id], true, true)
            || self::hasJournalRow($pdo, "SELECT 1 FROM payment_fulfillment WHERE state IN ('applying','reconciling','manual_review')
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(target_state),target_state,NULL),'$._rebecca.invoice'))=?
                LIMIT 1", [$id], true, true)
            || self::hasJournalRow($pdo, "SELECT 1 FROM renewal_operation WHERE service_key=?
                AND (state IN ('applying','uncertain','reconciling','manual_review') OR (state='verified' AND finalize_state='pending'))
                AND JSON_EXTRACT(IF(JSON_VALID(target_state),target_state,NULL),'$._rebecca.invoice') IS NOT NULL LIMIT 1",
                [ReservationStore::serviceKey($id, '', '')], true, true)
            || self::hasJournalRow($pdo, "SELECT 1 FROM queued_renewal WHERE BINARY id_invoice=?
                AND status IN (" . ReservationStore::unresolvedSql() . ",'uncertain','manual_review')
                AND JSON_EXTRACT(IF(JSON_VALID(fulfillment),fulfillment,NULL),'$._rebecca.invoice') IS NOT NULL LIMIT 1",
                [$id], true, true)
            || self::hasJournalRow($pdo, "SELECT 1 FROM admin_manual_subscription s JOIN admin_manual_sale o ON o.subscription_id=s.id
                WHERE BINARY s.source_invoice=? AND o.state IN ('provisioning','review')
                AND JSON_EXTRACT(IF(JSON_VALID(o.evidence),o.evidence,NULL),'$._rebecca.invoice') IS NOT NULL LIMIT 1",
                [$id], true, true)
            || self::hasJournalRow($pdo, "SELECT 1 FROM cancel_service WHERE BINARY id_invoice=? AND status='processing'
                AND INSTR(BINARY decision_reason,?)=1 LIMIT 1", [$id, SubscriptionRefunds::EXACT_APPROVAL], true, true);
    }

    public static function archiveAttempt(array $invoice): ?array
    {
        $state = json_decode((string) ($invoice['notifctions'] ?? ''), true);
        $attempt = $state['rebecca_archive'] ?? null;
        return is_array($attempt) ? $attempt : null;
    }

    private static function hasJournalRow(PDO $pdo, string $sql, array $params, bool $optional, bool $legacyShape = false): bool
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchColumn() !== false;
        } catch (PDOException $error) {
            if (($optional && $error->getCode() === '42S02') || ($legacyShape && $error->getCode() === '42S22')) {
                return false;
            }
            throw $error;
        }
    }

    public static function forPayment(
        PDO $pdo, string $owner, string $username, array $reference, ?int $paymentCreatedAt = null
    ): ?array {
        $id = (string) ($reference['invoice_id'] ?? '');
        $panel = (string) ($reference['invoice_panel'] ?? '');
        if ($id !== '') {
            $invoice = self::find($pdo, $owner, $username, $id);
            return $invoice !== null && ($panel === '' || $panel === $invoice['Service_location'])
                && !self::sharesPanelAccount($pdo, $invoice) ? $invoice : null;
        }

        // A legacy name is safe only when no other row (including archived rows) used it.
        $stmt = $pdo->prepare('SELECT * FROM invoice WHERE BINARY username = ? LIMIT 2');
        $stmt->execute([$username]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || (string) $rows[0]['id_user'] !== $owner
            || $paymentCreatedAt === null || (int) $rows[0]['time_sell'] <= 0
            || (int) $rows[0]['time_sell'] > $paymentCreatedAt) {
            return null;
        }

        return self::find($pdo, $owner, $username, (string) $rows[0]['id_invoice']);
    }

    public static function paymentTime(string $raw): ?int
    {
        $raw = ServiceSearch::asciiDigits(trim($raw));
        if (preg_match('/^[0-9]{10}$/D', $raw)) {
            return (int) $raw;
        }
        if (preg_match('~^([0-9]{4})[/-]([0-9]{1,2})[/-]([0-9]{1,2})(.*)$~D', $raw, $date)
            && (int) $date[1] < 1700) {
            if (!function_exists('jalali_to_gregorian')) {
                return null;
            }
            [$year, $month, $day] = jalali_to_gregorian((int) $date[1], (int) $date[2], (int) $date[3]);
            $raw = sprintf('%04d-%02d-%02d%s', $year, $month, $day, $date[4]);
        }
        $parsed = $raw === '' ? false : strtotime(str_replace('/', '-', $raw));
        return $parsed === false ? null : $parsed;
    }

    public static function recordObservedMissing(PDO $pdo, array $invoice, int $observedAt): void
    {
        $raw = $invoice['user_info'] ?? null;
        $cached = json_decode((string) $raw, true);
        if (!is_array($cached)) {
            if ($raw !== null && $raw !== '' && !ServiceSearch::isPrivate((string) $raw)) return;
            $cached = [];
            if (is_string($raw) && ServiceSearch::isPrivate($raw)) $cached['subscription_url'] = $raw;
        }
        if ((int) ($cached['admin_missing_at'] ?? 0) >= $observedAt - 60) return;
        $cached['admin_missing_at'] = $observedAt;
        $value = json_encode($cached, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($value === false || strlen($value) > 65535) return;
        $stmt = $pdo->prepare('UPDATE invoice SET user_info = ? WHERE id_invoice = ? AND BINARY id_invoice = ? AND id_user = ?
            AND BINARY username = ? AND Service_location = ? AND BINARY user_info <=> ?');
        $stmt->execute([$value, $invoice['id_invoice'], $invoice['id_invoice'], $invoice['id_user'], $invoice['username'], $invoice['Service_location'], $raw]);
        if ($stmt->rowCount() > 0) \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
    }

    public static function savePanelSnapshot(PDO $pdo, array $invoice, array $panelData, bool $usageOnly = false, bool $preserveStatus = false): string
    {
        if (ServiceSearch::cachedPanelUserId($invoice) !== null || isset($panelData['panel_user_id'])) {
            try {
                // Cached observations in other entry points carry no held service lease.
                if (RebeccaAccountClaims::forInvoice($pdo, $invoice) !== null) {
                    $current = self::find($pdo, (string) $invoice['id_user'], $invoice['username'], (string) $invoice['id_invoice']);
                    return $current !== null && $current['Service_location'] === $invoice['Service_location']
                        ? $current['Status'] : $invoice['Status'];
                }
            } catch (\Throwable) {
                return $invoice['Status'];
            }
        }
        return self::storePanelSnapshot($pdo, $invoice, $panelData, $usageOnly, $preserveStatus);
    }

    /** Observe and store the same by-ID result under one writer lease. */
    public static function observeStagedSnapshot(PDO $pdo, array $invoice, RebeccaAccountClaims $claim): ?array
    {
        return self::observeStaged($pdo, $invoice, $claim, false, false)['live'] ?? null;
    }

    public static function usesStagedPresentation(PDO $pdo, array $invoice, array $panel): bool
    {
        try {
            return self::presentationClaim($pdo, $invoice, $panel) !== null;
        } catch (\Throwable) {
            return true;
        }
    }

    public static function stagedQueueSummary(PDO $pdo, array $invoice): ?array
    {
        try {
            return ReservationStore::withExistingSchema($pdo, static function () use ($pdo, $invoice): ?array {
                $summary = \Faoxima\Services\Renewal\ReservationOrders::reservationSummaryForService(
                    $pdo, $invoice['username'], $invoice['Service_location'], (string) $invoice['id_invoice']
                );
                if ($summary === null) {
                    return null;
                }
                $read = $pdo->prepare('SELECT 1 FROM queued_renewal WHERE id=? AND BINARY id_invoice=? AND BINARY id_user=?
                    AND BINARY name_panel=? AND BINARY username=?');
                $read->execute([$summary['id'], $invoice['id_invoice'], $invoice['id_user'], $invoice['Service_location'], $invoice['username']]);
                return $read->fetchColumn() === false ? null : $summary;
            });
        } catch (\Throwable) {
            return null;
        }
    }

    /** A null result selects the legacy route. A staged failure only carries freshly scoped local state. */
    public static function stagedPresentation(PDO $pdo, array $invoice, array $panel, bool $usageOnly = false): ?array
    {
        $underReview = false;
        try {
            $claim = self::presentationClaim($pdo, $invoice, $panel);
            if ($claim === null) {
                return null;
            }
            $underReview = $claim->needsOwnershipReview($invoice);
            if (!$underReview) {
                $answer = self::observeStaged($pdo, $invoice, $claim, true, $usageOnly);
                if ($answer !== null) {
                    return $answer;
                }
            }
        } catch (\Throwable) {
            // Disable remote output when the current identity or lease cannot be established.
        }
        $local = self::find($pdo, (string) $invoice['id_user'], $invoice['username'], (string) $invoice['id_invoice']);
        $status = ($local['Service_location'] ?? null) === $invoice['Service_location']
            && (string) $local['id_user'] === (string) $invoice['id_user']
            ? $local['Status'] : null;
        return ['live' => null, 'invoice_status' => $status] + ($underReview && $status !== null ? ['ownership_review' => true] : []);
    }

    private static function presentationClaim(PDO $pdo, array $invoice, array $panel): ?RebeccaAccountClaims
    {
        if (($panel['type'] ?? '') !== 'rebecca' && ServiceSearch::cachedPanelUserId($invoice) === null
            && !RebeccaAccountClaims::hasPresentationProof($invoice)) {
            return null;
        }
        return RebeccaAccountClaims::forInvoice($pdo, $invoice);
    }

    private static function observeStaged(PDO $pdo, array $invoice, RebeccaAccountClaims $claim, bool $presentation, bool $usageOnly): ?array
    {
        return $claim->withInvoiceWriter($invoice, static function (array $current, string $lease) use ($pdo, $invoice, $claim, $presentation, $usageOnly): ?array {
            if ($current['Status'] !== $invoice['Status'] || self::stagedPending($pdo, $current) !== null
                || ($presentation && ($current['subscription_token'] ?? null) !== ($invoice['subscription_token'] ?? null))) {
                return null;
            }
            $proof = $claim->invoiceEvidence($current);
            $live = $presentation ? $claim->presentationUser($current) : $claim->invoiceUser($current);
            if (($live['paused_by'] ?? '') === 'credit') {
                return $presentation ? null : ['live' => $live, 'invoice_status' => $current['Status']];
            }
            $claim->requireInvoiceWriter($current, $lease, $proof);
            $live['expire'] ??= 0;
            $live['data_limit'] ??= 0;
            $live['data_limit_reset'] = $live['data_limit_reset_strategy'] ?? null;
            $live['status'] = SubscriptionStatus::providerState($live, time());
            $preserveStatus = $usageOnly && !in_array($current['Status'], ['send_on_hold','on_hold'], true);
            $cached = array_intersect_key($live, array_flip(['status','panel_user_id','username','expire','used_traffic','data_limit',
                'online_at','on_hold_expire_duration','data_limit_reset','subscription_url','links','ip_limit','rebecca_refund_evidence']));
            $cached['_rebecca_invoice_binding'] = $proof['binding'];
            $saved = self::storePanelSnapshot($pdo, $current, $cached, false, $preserveStatus, $matched);
            return $matched ? ['live' => $live, 'invoice_status' => $saved] : null;
        });
    }

    private static function storePanelSnapshot(PDO $pdo, array $invoice, array $panelData, bool $usageOnly, bool $preserveStatus,
        ?bool &$matched = null): string
    {
        $matched = false;
        $current = $invoice['Status'];
        if (($panelData['username'] ?? $invoice['username']) !== $invoice['username']
            || !isset($panelData['status']) || $panelData['status'] === 'Unsuccessful') {
            return $current;
        }
        $knownId = ServiceSearch::cachedPanelUserId($invoice);
        $liveId = ServiceSearch::numericId($panelData['panel_user_id'] ?? null);
        if ($knownId !== null && $liveId !== null && $knownId !== $liveId) {
            return $current;
        }
        $panelData['status'] = SubscriptionStatus::providerState($panelData, time());
        $status = $preserveStatus ? $current : SubscriptionStatus::observed($current, $panelData['status']);
        $panelData = ServiceSearch::preservePanelUserId($invoice, $panelData);
        $cached = json_decode((string) ($invoice['user_info'] ?? ''), true);
        $cached = is_array($cached) && ($cached['username'] ?? $invoice['username']) === $invoice['username'] ? $cached : [];
        if ($usageOnly) {
            $panelData = array_intersect_key($panelData, array_flip([
                'status', 'panel_user_id', 'username', 'expire', 'used_traffic', 'data_limit', 'online_at', 'on_hold_expire_duration',
                '_rebecca_invoice_binding',
            ])) + $cached;
        }
        unset($panelData['admin_missing_at']);
        $now = time();
        $panelData = SubscriptionCleanup::observe($panelData, $cached, $now);
        $sample = TrafficTrend::sample($panelData, $cached, $now);
        if ($sample === null) {
            unset($panelData['traffic_sample']);
        } else {
            $panelData['traffic_sample'] = $sample;
        }
        $json = json_encode($panelData, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 65535) {
            return $current;
        }
        $clearInvalidation = $status === 'active' && $status !== $current && array_key_exists('invalidated_at', $invoice)
            ? ', invalidated_at = NULL' : '';
        $startReminder = $status === 'send_on_hold' && $status !== $current && array_key_exists('notifctions', $invoice)
            ? ", notifctions = JSON_SET(IF(JSON_VALID(notifctions), notifctions, '{}'), '$.on_hold_reminded', 0)" : '';
        $params = [$json, $status, $invoice['id_invoice'], $invoice['id_user'], $invoice['username'], $invoice['Service_location'], $current];
        $where = 'id_invoice = ? AND id_user = ? AND BINARY username = ? AND Service_location = ? AND Status = ?';
        if (array_key_exists('user_info', $invoice)) {
            $where .= ' AND BINARY user_info <=> ?';
            $params[] = $invoice['user_info'];
        }
        if (array_key_exists('subscription_token', $invoice)) {
            $where .= ' AND subscription_token <=> ?';
            $params[] = $invoice['subscription_token'];
        }
        $stmt = $pdo->prepare("UPDATE invoice SET user_info = ?, Status = ? $clearInvalidation $startReminder WHERE $where");
        if ($status !== $current) {
            \Faoxima\Admin\Activity\ActivityActor::observeSubscription($pdo, static fn () => $stmt->execute($params));
        } else {
            $stmt->execute($params);
        }
        if ($stmt->rowCount() > 0) {
            $matched = true;
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
            return $status;
        }
        if (isset($panelData['_rebecca_invoice_binding']) && $status === $current && $json === ($invoice['user_info'] ?? null)) {
            // MySQL reports no changed rows for an identical observation. Verify that its original CAS still matches.
            $read = $pdo->prepare("SELECT 1 FROM invoice WHERE $where");
            $read->execute(array_slice($params, 2));
            $matched = $read->fetchColumn() !== false;
        }
        return $current;
    }

    public static function paymentReference(array $invoice): array
    {
        return [
            'invoice_id' => (string) $invoice['id_invoice'],
            'invoice_panel' => (string) $invoice['Service_location'],
        ];
    }
}
