<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Admin\Activity\ActivityActor;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Services\Renewal\ReservationStore;
use PDO;
use Throwable;

final class SubscriptionCleanup
{
    private const OBSERVATION = 'volume_exhausted_at';
    private const ATTEMPT = 'automatic_cleanup';
    public const CANDIDATES = ['active', 'end_of_time', 'end_of_volume', 'expired', 'limited', 'sendedwarn', 'send_on_hold', 'on_hold'];

    public static function observe(array $live, array $previous, int $now): array
    {
        unset($live[self::OBSERVATION]);
        if (!self::volumeExhausted($live)) {
            return $live;
        }
        $at = (int) ($previous[self::OBSERVATION] ?? 0);
        $continuous = $at > 0 && $at <= $now && self::volumeExhausted($previous)
            && (int) $previous['data_limit'] === (int) $live['data_limit']
            && (int) ($previous['expire'] ?? 0) === (int) ($live['expire'] ?? 0)
            && ($previous['panel_user_id'] ?? null) === ($live['panel_user_id'] ?? null)
            && (int) $previous['used_traffic'] <= (int) $live['used_traffic'];
        $live[self::OBSERVATION] = $continuous ? $at : $now;
        return $live;
    }

    public static function due(array $invoice, array $live, string $panelType, array $flags, array $settings, int $now): ?string
    {
        if (!in_array($invoice['Status'], self::CANDIDATES, true)
            || !in_array($live['status'] ?? '', ['limited', 'expired'], true)) {
            return null;
        }
        $expires = is_numeric($live['expire'] ?? null) ? (int) $live['expire'] : 0;
        if (!empty($flags['remove']) && self::pastGrace($expires, $settings['removedayc'] ?? null, $now)) {
            return 'removeTime';
        }
        if (empty($flags['remove_volume']) || !in_array($panelType, ['rebecca', 'marzban', 'pasarguard'], true)
            || ($live['data_limit_reset'] ?? null) !== 'no_reset' || !self::volumeExhausted($live)) {
            return null;
        }
        $previous = json_decode((string) ($invoice['user_info'] ?? ''), true);
        $at = self::observe($live, is_array($previous) ? $previous : [], $now)[self::OBSERVATION];
        return self::pastGrace($at, $settings['cronvolumere'] ?? null, $now) ? 'removevolume' : null;
    }

    public static function pendingAttempt(array $invoice): ?array
    {
        $attempt = self::recordedAttempt($invoice);
        if ($attempt === null || ($attempt['scope'] ?? '') !== self::scope($invoice)
            || !in_array($attempt['status'] ?? '', ['removeTime', 'removevolume'], true)) {
            return null;
        }
        return $attempt;
    }

    public static function recordedAttempt(array $invoice): ?array
    {
        $state = json_decode((string) ($invoice['notifctions'] ?? ''), true);
        $attempt = $state[self::ATTEMPT] ?? null;
        return is_array($attempt) ? $attempt : null;
    }

    public static function process(PDO $pdo, object $provider, array $invoice, string $panelType, array $flags, array $settings): string
    {
        $id = (string) $invoice['id_invoice'];
        $owner = (string) $invoice['id_user'];
        $name = (string) $invoice['username'];
        $panel = (string) $invoice['Service_location'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return 'retry';
        }
        $serviceKey = ReservationStore::serviceKey($id, '', '');
        $token = bin2hex(random_bytes(16));
        $reserved = false;
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            $reserved = $claim !== null ? ReservationStore::lockAcquireExisting($pdo, $serviceKey, $token)
                : ReservationStore::lockAcquire($pdo, $serviceKey, $token);
            if (!$reserved) {
                return 'retry';
            }
            $fresh = SubscriptionInvoice::find($pdo, $owner, $name, $id);
            if ($fresh === null || $fresh['Service_location'] !== $panel || ($fresh['name_product'] ?? '') === 'سرویس تست'
                || !in_array($fresh['Status'], self::CANDIDATES, true) || SubscriptionInvoice::sharesPanelAccount($pdo, $fresh)) {
                return 'skipped';
            }
            $pending = self::pendingAttempt($fresh);
            if ($claim === null) {
                $inFlight = $pdo->prepare("SELECT 1 FROM renewal_operation WHERE service_key = ?
                    AND state IN ('applying', 'uncertain', 'reconciling', 'manual_review') LIMIT 1");
                $inFlight->execute([$serviceKey]);
                if ($inFlight->fetchColumn() !== false || SubscriptionInvoice::pendingMutation($pdo, $fresh) !== null) {
                    return 'skipped';
                }
            } elseif (SubscriptionInvoice::stagedPending($pdo, $fresh, ['cleanup' => $pending['token'] ?? null]) !== null) {
                return 'skipped';
            }
            $panelRow = $pdo->prepare('SELECT code_panel, type, url_panel FROM marzban_panel WHERE BINARY name_panel = ? LIMIT 2');
            $panelRow->execute([$panel]);
            $matchedPanels = $panelRow->fetchAll(PDO::FETCH_ASSOC);
            if (count($matchedPanels) !== 1 || $matchedPanels[0]['type'] !== $panelType) {
                return 'skipped';
            }
            $providerScope = hash('sha256', serialize($matchedPanels[0]));

            // Unconfirmed ownership never authorizes a new provider operation.
            // A prior, journaled cleanup may only reconcile absence of its exact
            // already-retiring account under the existing invoice writer lease.
            if ($claim !== null && $claim->needsOwnershipReview($fresh)) {
                if ($pending === null || ($pending['provider'] ?? null) !== $providerScope
                    || !is_string($pending['token'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $pending['token'])) {
                    return 'skipped';
                }
                $evidence = $claim->invoiceEvidence($fresh, removal: true);
                if (($pending['_rebecca'] ?? null) !== $evidence || ($pending['panel_user_id'] ?? null) !== $evidence['id']) {
                    return 'skipped';
                }
                return $claim->withInvoiceWriter($fresh, static function (array $current) use ($pdo, $claim, $pending, $evidence): string {
                    if (self::pendingAttempt($current) !== $pending
                        || SubscriptionInvoice::stagedPending($pdo, $current, ['cleanup' => $pending['token']]) !== null
                        || $claim->invoiceEvidence($current, removal: true) !== $evidence) {
                        return 'skipped';
                    }
                    // confirmRemoval is a typed absence check, not a second DELETE.
                    return $claim->confirmRemoval(RebeccaAccountClaims::INVOICE, $evidence['invoice'], $current['username'], $evidence['id'])
                        ? self::archive($pdo, $current, $pending['status']) : 'retry';
                }, $token);
            }

            SubscriptionStatus::invalidate($panel, $name, $id);
            $live = $claim === null ? $provider->DataUser($panel, $name, 'links', $id) : $claim->invoiceUser($fresh, true);
            if (!is_array($live) || ($live['username'] ?? $name) !== $name) {
                return 'retry';
            }
            if ($pending !== null && ($pending['provider'] ?? null) !== $providerScope) {
                return 'skipped';
            }
            $knownId = ServiceSearch::cachedPanelUserId($invoice) ?? ServiceSearch::cachedPanelUserId($fresh);
            if ($panelType === 'rebecca' && $pending !== null && $knownId !== null && ($pending['panel_user_id'] ?? null) !== $knownId) {
                return 'skipped';
            }
            $now = time();
            if ((int) ($live['http_code'] ?? 0) === 404) {
                if ($pending === null || ($claim !== null && !$claim->withInvoiceWriter($fresh,
                    static fn (array $current): bool => $claim->removeInvoice($current, ['cleanup' => $pending['token'] ?? null]), $token))) {
                    return 'skipped';
                }
                return self::archive($pdo, $fresh, $pending['status']);
            }
            if (($live['status'] ?? '') === 'Unsuccessful' || ($live['paused_by'] ?? '') === 'credit') {
                return 'retry';
            }
            $live['status'] = SubscriptionStatus::providerState($live, $now);
            if ($panelType === 'rebecca') {
                $live['panel_user_id'] = ServiceSearch::livePanelUserId($pdo, $fresh, $live['panel_user_id'] ?? null);
                if ($live['panel_user_id'] === null || ($knownId !== null && $knownId !== $live['panel_user_id'])
                    || ($pending !== null && ($pending['panel_user_id'] ?? null) !== $live['panel_user_id'])) {
                    return 'skipped';
                }
                if (($live['status'] ?? '') === 'deleted') {
                    return $pending === null ? 'skipped' : self::archive($pdo, $fresh, $pending['status']);
                }
            }
            $status = self::due($fresh, $live, $panelType, $flags, $settings, $now);
            if ($status === null) {
                if ($pending !== null) {
                    self::setAttempt($pdo, $fresh, null);
                }
                return 'skipped';
            }
            $attempt = [
                'scope' => self::scope($fresh), 'provider' => $providerScope, 'status' => $status,
                'panel_user_id' => $live['panel_user_id'] ?? null, 'token' => $token,
            ];
            if ($claim !== null) {
                $attempt['_rebecca'] = $claim->invoiceEvidence($fresh);
            }
            $currentState = self::setAttempt($pdo, $fresh, $attempt);
            if ($currentState === null) {
                return 'retry';
            }
            $fresh['notifctions'] = $currentState;
            if ($claim !== null) {
                return $claim->withInvoiceWriter($fresh, static function (array $current) use ($pdo, $claim, $status, $token): string {
                    return $claim->removeInvoice($current, ['cleanup' => $token]) ? self::archive($pdo, $current, $status) : 'retry';
                }, $token);
            }
            $removed = $provider->RemoveUser($panel, $name);
            if (($removed['status'] ?? '') !== 'successful') {
                return 'remove_failed';
            }
            SubscriptionStatus::invalidate($panel, $name, $id);
            if ($panelType === 'rebecca') {
                $after = $provider->DataUser($panel, $name, 'links', $id);
                $missing = (int) ($after['http_code'] ?? 0) === 404;
                $deleted = ($after['status'] ?? '') === 'deleted' && ($after['username'] ?? '') === $name
                    && ServiceSearch::numericId($after['panel_user_id'] ?? null) === $live['panel_user_id'];
                if (!$missing && !$deleted) {
                    return 'retry';
                }
            }
            return self::archive($pdo, $fresh, $status);
        } catch (Throwable) {
            return 'retry';
        } finally {
            if ($reserved) {
                ReservationStore::lockRelease($pdo, $serviceKey, $token);
            }
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function volumeExhausted(array $live): bool
    {
        return in_array($live['status'] ?? '', ['limited', 'expired'], true) && is_numeric($live['data_limit'] ?? null)
            && is_numeric($live['used_traffic'] ?? null) && $live['data_limit'] > 0 && $live['used_traffic'] >= $live['data_limit'];
    }

    private static function pastGrace(int $start, mixed $days, int $now): bool
    {
        return $start > 0 && $start <= $now && (is_string($days) || is_int($days))
            && ctype_digit((string) $days) && (int) $days <= intdiv($now - $start, 86400);
    }

    private static function scope(array $invoice): string
    {
        $state = json_decode((string) ($invoice['notifctions'] ?? ''), true);
        return hash('sha256', serialize([
            (string) $invoice['id_invoice'], (string) $invoice['id_user'], $invoice['username'], $invoice['Service_location'],
            (int) ($state['time_cycle'] ?? 0), (int) ($state['volume_cycle'] ?? 0),
        ]));
    }

    private static function setAttempt(PDO $pdo, array $invoice, ?array $attempt): ?string
    {
        $state = json_decode((string) ($invoice['notifctions'] ?? ''), true);
        $state = is_array($state) ? $state : [];
        if ($attempt === null) {
            unset($state[self::ATTEMPT]);
        } else {
            $state[self::ATTEMPT] = $attempt;
        }
        $encoded = json_encode((object) $state, JSON_THROW_ON_ERROR);
        $update = $pdo->prepare('UPDATE invoice SET notifctions = ? WHERE id_invoice = ? AND BINARY id_invoice = ?
            AND id_user = ? AND BINARY username = ? AND Service_location = ? AND Status = ? AND BINARY notifctions <=> ?');
        $update->execute([$encoded, $invoice['id_invoice'], $invoice['id_invoice'], $invoice['id_user'],
            $invoice['username'], $invoice['Service_location'], $invoice['Status'], $invoice['notifctions'] ?? null]);
        return $update->rowCount() === 1 ? $encoded : null;
    }

    private static function archive(PDO $pdo, array $invoice, string $status): string
    {
        $invalidation = array_key_exists('invalidated_at', $invoice) ? 'invalidated_at = UNIX_TIMESTAMP(),' : '';
        $update = $pdo->prepare("UPDATE invoice SET Status = ?, $invalidation
            notifctions = JSON_REMOVE(notifctions, '$.automatic_cleanup')
            WHERE id_invoice = ? AND BINARY id_invoice = ? AND id_user = ? AND BINARY username = ?
            AND Service_location = ? AND Status = ? AND BINARY notifctions <=> ?");
        ActivityActor::observeSubscription($pdo, static fn () => $update->execute([
            $status, $invoice['id_invoice'], $invoice['id_invoice'], $invoice['id_user'], $invoice['username'],
            $invoice['Service_location'], $invoice['Status'], $invoice['notifctions'],
        ]));
        if ($update->rowCount() !== 1) {
            return 'retry';
        }
        SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
        return $status;
    }
}
