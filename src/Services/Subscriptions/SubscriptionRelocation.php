<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Wallet\Balance\Balances;
use Faoxima\Wallet\Ledger\Ledger;
use PDO;
use RuntimeException;
use Throwable;

final class SubscriptionRelocation
{
    public const INSUFFICIENT = 'موجودی یا اعتبار کیف پول برای تغییر موقعیت کافی نیست.';

    public static function move(PDO $pdo, object $provider, array $invoice, array $owner, array $source, array $destination,
        array $payload, float $price, ?array $setting = null): array
    {
        $id = (string) $invoice['id_invoice'];
        $userId = (string) $owner['id'];
        $name = (string) $invoice['username'];
        $from = (string) $source['name_panel'];
        $to = (string) $destination['name_panel'];
        try {
            if (RebeccaAccountClaims::stagedPanel($pdo, $from) || RebeccaAccountClaims::stagedPanel($pdo, $to)) {
                return ['error' => 'جابه‌جایی برای این پنل به ثبت جداگانهٔ حساب مبدأ و مقصد نیاز دارد.'];
            }
        } catch (Throwable) {
            return ['error' => 'هویت پنل برای جابه‌جایی تأیید نشد.'];
        }
        if ($from === $to || rtrim((string) ($source['url_panel'] ?? ''), '/') === rtrim((string) ($destination['url_panel'] ?? ''), '/')) {
            return ['error' => 'انتقال بین دو موقعیت روی یک پنل در دسترس نیست.'];
        }
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return ['error' => 'عملیات دیگری روی این اشتراک در حال انجام است.'];
        }

        $reference = null;
        $stage = ['phase' => 'reserved'];
        try {
            $origin = ProviderState::panelSnapshot($provider, $from, $name, (string) ($source['type'] ?? ''));
            $target = ProviderState::panelSnapshot($provider, $to, $name, (string) ($destination['type'] ?? ''));
            $savedId = ServiceSearch::cachedPanelUserId($invoice);
            if (empty($origin['exists']) || $origin['username'] !== $name || $origin['status'] !== 'active'
                || ($savedId !== null && ($source['type'] ?? '') === 'rebecca'
                    && ServiceSearch::numericId($origin['raw']['panel_user_id'] ?? null) !== $savedId)) {
                return ['error' => 'هویت یا وضعیت اشتراک در پنل مبدأ تأیید نشد.'];
            }
            if (empty($target['ok']) || !empty($target['exists'])) {
                return ['error' => 'آزاد بودن نام اشتراک در موقعیت مقصد تأیید نشد.'];
            }

            // Refresh limits under the subscription lock before starting any external mutation.
            if (($payload['type'] ?? '') === 'relocation') {
                $state = SubscriptionStatus::providerState($origin['raw'], time());
                if ($state !== 'active') {
                    return ['error' => 'زمان یا حجم اشتراک برای انتقال کافی نیست.'];
                }
                $payload['expire'] = $origin['expire'];
                $payload['data_limit'] = $origin['data_limit'] === 0 ? 0 : max(0, $origin['data_limit'] - $origin['used_traffic']);
            }
            $stage['source_identity'] = self::identity($origin);
            $inbounds = $payload['inbounds'] ?? $destination['inboundid'] ?? null;
            $reference = Store::tx($pdo, static function (PDO $pdo) use ($invoice, $id, $userId, $name, $from, $to, $destination,
                $price, $setting, $stage, $inbounds): int {
                $current = SubscriptionRefunds::invoice($pdo, $id, $userId, true);
                if (!$current || $current['username'] !== $name || $current['Service_location'] !== $from
                    || !SubscriptionRefunds::eligible($current) || SubscriptionInvoice::sharesPanelAccount($pdo, $current)) {
                    throw new RuntimeException('subscription_changed');
                }
                $block = SubscriptionInvoice::pendingMutation($pdo, $current);
                if ($block !== null) {
                    throw new RuntimeException($block);
                }

                $stmt = $pdo->prepare('SELECT * FROM user WHERE id = ? FOR UPDATE');
                $stmt->execute([$userId]);
                $owner = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($owner === false) {
                    throw new RuntimeException('subscription_changed');
                }
                $stmt = $pdo->prepare("SELECT 1 FROM service_other WHERE id_user = ? AND type = 'change_location'
                    AND status IN ('pending', 'review') LIMIT 1 FOR UPDATE");
                $stmt->execute([$userId]);
                if ($stmt->fetchColumn() !== false) {
                    throw new RuntimeException('move_pending');
                }
                if ($setting !== null) {
                    $quote = RelocationPolicy::quote($setting, $owner, $destination);
                    if ($quote['limit_left'] === 0 || (float) $quote['price'] !== $price) {
                        throw new RuntimeException('quote_changed');
                    }
                }
                if ($price > 0) {
                    $charge = Balances::charge($pdo, $userId, $price, useResellerPurchaseCredit: true);
                    if (empty($charge['ok'])) {
                        throw new RuntimeException(($charge['reason'] ?? '') === 'db-error' ? 'charge_failed' : 'insufficient_balance');
                    }
                }
                $meta = ['invoice_id' => $id, 'old_panel' => $from, 'new_panel' => $to, 'inbounds' => $inbounds];
                $history = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status)
                    VALUES (?, ?, ?, 'change_location', ?, ?, ?, 'pending')");
                $history->execute([$userId, $name, self::encode($meta), date('Y/m/d H:i:s'), $price, self::encode($stage)]);
                $reference = (int) $pdo->lastInsertId();
                if ($price > 0 && !Ledger::record($pdo, $userId, 'debit', $price, 'service_action', 'تغییر موقعیت اشتراک',
                    self::tracking($reference), 'service_other', (string) $reference)) {
                    throw new RuntimeException('ledger_failed');
                }
                return $reference;
            });

            try {
                $created = $provider->createUser($to, 'usertest', $name, $payload);
            } catch (Throwable $error) {
                $created = [];
            }
            $destinationState = ProviderState::panelSnapshot($provider, $to, $name, (string) ($destination['type'] ?? ''));
            if (($created['username'] ?? '') !== $name || empty($destinationState['exists']) || $destinationState['username'] !== $name) {
                $safeRefund = empty($created['username']) && !empty($destinationState['ok']) && empty($destinationState['exists']);
                if ($safeRefund) {
                    $stillThere = ProviderState::panelSnapshot($provider, $from, $name, (string) ($source['type'] ?? ''));
                    if (empty($stillThere['exists']) || $stillThere['username'] !== $name
                        || ($stage['source_identity'] !== null && !self::verifiedIdentity($stillThere, $stage['source_identity']))) {
                        return self::review($pdo, $reference, $stage, 'source_unconfirmed_before_refund');
                    }
                    self::refund($pdo, $reference, $userId, $price, $stage);
                    return ['error' => 'اشتراک در مقصد ساخته نشد. اشتراک قبلی در دسترس است.', 'operation_id' => self::tracking($reference)];
                }
                return self::review($pdo, $reference, $stage, 'destination_unconfirmed');
            }

            if (isset($payload['expire'], $payload['data_limit']) && !ProviderState::stateMatches($destinationState, $payload)) {
                return self::review($pdo, $reference, $stage, 'destination_limits_unconfirmed');
            }
            $stage['phase'] = 'destination_verified';
            $stage['destination_identity'] = self::identity($destinationState);
            self::savePhase($pdo, $reference, $stage);
            $stillThere = ProviderState::panelSnapshot($provider, $from, $name, (string) ($source['type'] ?? ''));
            if (empty($stillThere['exists']) || $stillThere['username'] !== $name
                || ($stage['source_identity'] !== null && !self::verifiedIdentity($stillThere, $stage['source_identity']))) {
                return self::review($pdo, $reference, $stage, 'source_identity_changed');
            }
            try {
                $provider->RemoveUser($from, $name);
            } catch (Throwable $error) {
                error_log('[relocation] provider removal did not return for ' . self::tracking($reference));
            }
            $after = ProviderState::panelSnapshot($provider, $from, $name, (string) ($source['type'] ?? ''));
            if (empty($after['ok']) || !empty($after['exists'])) {
                return self::review($pdo, $reference, $stage, 'source_removal_unconfirmed');
            }
            self::finish($pdo, $reference, $id, $userId, $name, $from, $to, $inbounds, $destinationState, $stage);
            return ['result' => $created + ['subscription_url' => $destinationState['raw']['subscription_url'] ?? ''],
                'operation_id' => self::tracking($reference)];
        } catch (Throwable $error) {
            if ($reference !== null) {
                return self::review($pdo, $reference, $stage, 'operation_unconfirmed');
            }
            $reason = $error->getMessage();
            return ['error' => match ($reason) {
                'insufficient_balance' => self::INSUFFICIENT,
                'subscription_changed' => 'اطلاعات اشتراک تغییر کرده است. دوباره از فهرست باز کنید.',
                'move_pending' => 'جابه‌جایی قبلی شما هنوز در حال بررسی است.',
                'quote_changed' => 'هزینه یا سهمیهٔ انتقال تغییر کرده است. دوباره پیش‌نمایش بگیرید.',
                default => preg_match('/^[\x{0600}-\x{06ff}]/u', $reason) ? $reason : 'آماده‌سازی تغییر موقعیت انجام نشد. دوباره تلاش کنید.',
            }];
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    public static function reconcile(PDO $pdo, object $provider, int $reference, bool $resume = false): string
    {
        $select = $pdo->prepare("SELECT * FROM service_other WHERE id = ? AND type = 'change_location'");
        $select->execute([$reference]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        $meta = json_decode((string) ($row['value'] ?? ''), true);
        $stage = json_decode((string) ($row['output'] ?? ''), true);
        if (!$row || !in_array($row['status'], ['pending', 'review'], true) || !is_array($meta) || !is_array($stage)
            || empty($meta['invoice_id']) || empty($meta['old_panel']) || empty($meta['new_panel'])) {
            return 'برای این جابه‌جایی، عملیات بازیابی قابل تأیید پیدا نشد.';
        }
        $id = $meta['invoice_id'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return 'عملیات دیگری روی این اشتراک در حال انجام است.';
        }

        try {
            if (RebeccaAccountClaims::stagedPanel($pdo, $meta['old_panel'])
                || RebeccaAccountClaims::stagedPanel($pdo, $meta['new_panel'])) {
                return 'جابه‌جایی قبلی به بررسی حساب مبدأ و مقصد نیاز دارد.';
            }
            // Read the journal after taking the same lock used by the original request.
            $select->execute([$reference]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            $stage = json_decode((string) ($row['output'] ?? ''), true);
            if (!$row || !in_array($row['status'], ['pending', 'review'], true) || !is_array($stage)) {
                return 'وضعیت جابه‌جایی تغییر کرده است. صفحه را تازه کنید.';
            }
            $owner = (string) $row['id_user'];
            $name = (string) $row['username'];
            $from = $meta['old_panel'];
            $to = $meta['new_panel'];
            $invoice = SubscriptionInvoice::find($pdo, $owner, $name, $id);
            if (!$invoice || $invoice['Service_location'] !== $from) {
                return 'هویت فعلی اشتراک با جابه‌جایی ثبت‌شده تطابق ندارد.';
            }
            $source = ProviderState::panelSnapshot($provider, $from, $name);
            $destination = ProviderState::panelSnapshot($provider, $to, $name);
            if (empty($source['ok']) || empty($destination['ok'])) {
                return 'استعلام یکی از پنل‌ها کامل نشد. بعداً دوباره تلاش کنید.';
            }
            if ($resume && !empty($source['exists']) && !empty($destination['exists'])
                && $source['username'] === $name && $destination['username'] === $name
                && self::verifiedIdentity($source, $stage['source_identity'] ?? null)
                && self::verifiedIdentity($destination, $stage['destination_identity'] ?? null)) {
                $provider->RemoveUser($from, $name);
                $source = ProviderState::panelSnapshot($provider, $from, $name);
                if (empty($source['ok']) || !empty($source['exists'])) {
                    return 'حذف مبدأ تأیید نشد. عملیات در فهرست بررسی باقی ماند.';
                }
            }
            if (empty($source['exists']) && !empty($destination['exists']) && $destination['username'] === $name
                && self::verifiedIdentity($destination, $stage['destination_identity'] ?? null)) {
                self::finish($pdo, $reference, $id, $owner, $name, $from, $to, $meta['inbounds'] ?? null, $destination, $stage);
                return 'اشتراک مقصد تأیید شد و فاکتور به موقعیت جدید منتقل شد.';
            }
            if (!empty($source['exists']) && $source['username'] === $name && empty($destination['exists'])
                && self::verifiedIdentity($source, $stage['source_identity'] ?? null)) {
                self::refund($pdo, $reference, $owner, (float) $row['price'], $stage);
                return 'اشتراک مبدأ تأیید شد و مبلغ جابه‌جایی به کیف پول برگشت.';
            }
            return 'استعلام انجام شد. برای ثبت تغییر، تطابق هویت و وضعیت اشتراک در مبدأ و مقصد باید تأیید شود.';
        } catch (Throwable $error) {
            error_log('[relocation] reconciliation failed for ' . self::tracking($reference) . ': ' . $error::class);
            return 'ثبت نتیجهٔ بازبینی ممکن نشد. وضعیت هر دو پنل را بررسی کنید.';
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    public static function recheckNext(PDO $pdo, object $provider, int $now): void
    {
        $choose = $pdo->prepare("SELECT id FROM service_other WHERE type = 'change_location' AND status IN ('pending', 'review')
            AND recheck_after <= ? AND time < ? AND JSON_VALID(output) ORDER BY recheck_after, id LIMIT 1");
        $choose->execute([$now, date('Y/m/d H:i:s', $now - 300)]);
        $reference = (int) $choose->fetchColumn();
        if ($reference <= 0) {
            return;
        }
        $claim = $pdo->prepare("UPDATE service_other SET recheck_after = ? WHERE id = ? AND recheck_after <= ?
            AND status IN ('pending', 'review')");
        $claim->execute([$now + 900, $reference, $now]);
        if ($claim->rowCount() === 1) {
            self::reconcile($pdo, $provider, $reference);
        }
    }

    public static function tracking(int $reference): string
    {
        return 'FXM-' . $reference;
    }

    private static function identity(array $snapshot): ?string
    {
        foreach (['panel_user_id', 'uuid', 'subscription_url'] as $key) {
            $value = $snapshot['raw'][$key] ?? null;
            if ($key === 'subscription_url' && is_string($value) && !empty($GLOBALS['domainhosts'])
                && parse_url($value, PHP_URL_HOST) === parse_url('https://' . $GLOBALS['domainhosts'], PHP_URL_HOST)) {
                continue;
            }
            if (is_scalar($value) && trim((string) $value) !== '') {
                return hash('sha256', $key . ':' . $value);
            }
        }
        return null;
    }

    private static function verifiedIdentity(array $snapshot, ?string $identity): bool
    {
        $current = self::identity($snapshot);
        return $identity !== null && $current !== null && hash_equals($identity, $current);
    }

    private static function finish(PDO $pdo, int $reference, string $id, string $owner, string $name, string $from, string $to,
        mixed $inbounds, array $destination, array $stage): void
    {
        Store::tx($pdo, static function (PDO $pdo) use ($reference, $id, $owner, $name, $from, $to, $inbounds, $destination, $stage): void {
            $write = $pdo->prepare('UPDATE invoice SET Service_location = ?, inboundid = ?, user_info = ?
                WHERE id_invoice = ? AND id_user = ? AND Service_location = ? AND BINARY username = ?');
            $write->execute([$to, $inbounds, self::encode($destination['raw']), $id, $owner, $from, $name]);
            if ($write->rowCount() !== 1) {
                throw new RuntimeException('local_subscription_changed');
            }
            $count = $pdo->prepare('UPDATE user SET limitchangeloc = COALESCE(limitchangeloc, 0) + 1 WHERE id = ?');
            $count->execute([$owner]);
            if ($count->rowCount() !== 1) {
                throw new RuntimeException('relocation_owner_changed');
            }
            self::savePhase($pdo, $reference, array_replace($stage, ['phase' => 'done']), 'done');
        });
        SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
        SelectCache::clearSelectCacheRow('user', 'id', $owner);
        SubscriptionStatus::invalidate($from, $name, $id);
        SubscriptionStatus::invalidate($to, $name, $id);
    }

    private static function refund(PDO $pdo, int $reference, string $owner, float $price, array $stage): void
    {
        Store::tx($pdo, static function (PDO $pdo) use ($reference, $owner, $price, $stage): void {
            self::savePhase($pdo, $reference, array_replace($stage, ['phase' => 'refunded']), 'failed');
            if ($price > 0 && (!Balances::credit($pdo, $owner, $price)
                || !Ledger::record($pdo, $owner, 'credit', $price, 'refund', 'بازگشت وجه تغییر موقعیت',
                    self::tracking($reference), 'service_other', (string) $reference))) {
                throw new RuntimeException('relocation_refund_failed');
            }
        });
        SelectCache::clearSelectCacheRow('user', 'id', $owner);
    }

    private static function savePhase(PDO $pdo, int $reference, array $stage, string $status = 'pending'): void
    {
        $stmt = $pdo->prepare("UPDATE service_other SET output = ?, status = ? WHERE id = ? AND type = 'change_location'
            AND status IN ('pending', 'review')");
        $stmt->execute([self::encode($stage), $status, $reference]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('relocation_state_changed');
        }
    }

    private static function review(PDO $pdo, int $reference, array $stage, string $reason): array
    {
        try {
            self::savePhase($pdo, $reference, array_replace($stage, ['reason' => $reason]), 'review');
        } catch (Throwable $error) {
            error_log('[relocation] could not mark ' . self::tracking($reference) . ' for review: ' . $error::class);
        }
        error_log('[relocation] ' . self::tracking($reference) . ': ' . $reason);
        return ['error' => 'نتیجهٔ تغییر موقعیت نیاز به بررسی دارد. شمارهٔ پیگیری ' . self::tracking($reference) . ' را به پشتیبانی بدهید.',
            'operation_id' => self::tracking($reference)];
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
