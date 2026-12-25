<?php

declare(strict_types=1);

namespace Faoxima\Payments\Receipts;

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use RuntimeException;
use Throwable;

final class CheckoutForapp
{
    public static function respond(?PDO $pdo, mixed $account): void
    {
        $config = CheckoutChannelStore::config($pdo);
        if (!$config || !is_string($account) || count($_GET) !== 1) {
            ForappCallbacks::forapp_respond(404, ['ok' => false, 'error' => 'account_not_found']);
        }
        try {
            $channel = null;
            $key = DepositMatching::header('X-API-Key');
            $dynamic = $pdo instanceof PDO ? ForappAccounts::findByAccount($pdo, $account) : null;
            if ($dynamic !== null) {
                $ownerChannels = CheckoutChannels::parse($config);
                $channel = $ownerChannels[$dynamic['channel']] ?? null;
                if ($channel === null || ($channel['forappAccount'] ?? null) !== $account
                    || !hash_equals($dynamic['key_hash'], hash('sha256', $key, true))) {
                    ForappCallbacks::forapp_respond(401, ['ok' => false, 'error' => 'unauthorized']);
                }
                ForappAccounts::recordUse($pdo, (string) $dynamic['channel'], $account);
            } else {
                $base = CheckoutChannels::parse(CheckoutChannelStore::baseConfig() ?: '{}');
                foreach ($base as $candidate) {
                    if (($candidate['forappAccount'] ?? null) === $account) {
                        $channel = $candidate;
                        break;
                    }
                }
                if ($channel === null) {
                    ForappCallbacks::forapp_respond(404, ['ok' => false, 'error' => 'account_not_found']);
                }
                if (!isset($channel['forappKey']) || !hash_equals((string) $channel['forappKey'], $key)) {
                    ForappCallbacks::forapp_respond(401, ['ok' => false, 'error' => 'unauthorized']);
                }
            }
            if ($pdo === null || hash_equals(Settings::apiKey($pdo), $key)) {
                throw new RuntimeException('Invalid collection account deployment');
            }
            $raw = file_get_contents('php://input', false, null, 0, RX_SBV_MAX_BODY + 1);
            if ($raw === false || $raw === '') {
                ForappCallbacks::forapp_respond(400, ['ok' => false, 'error' => 'empty_body']);
            }
            $seller = $channel['sellerId'];
            [$code, $body] = DepositMatching::storeAuthenticated($pdo, DepositMatching::header('Idempotency-Key'), $raw,
                ['account' => $account, 'tenantId' => $seller]);
            if ($code === 200 && isset($body['id'])) {
                $payment = self::apply($pdo, (int) $body['id'], $seller, $account);
                if ($payment === null) {
                    ForappCallbacks::forapp_respond(409, ['ok' => false, 'error' => 'receipt_scope_conflict']);
                }
                $body['payment'] = $payment;
            }
            ForappCallbacks::forapp_respond($code, $body);
        } catch (Throwable $error) {
            error_log('[checkout-forapp] ' . $error::class . ' ' . $error->getCode());
            ForappCallbacks::forapp_respond(503, ['ok' => false, 'error' => 'checkout_unavailable', 'retryable' => true]);
        }
    }

    private static function apply(PDO $pdo, int $deposit, int $seller, string $account): ?array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($deposit, $seller, $account): ?array {
            $lock = $pdo->prepare('SELECT checkout_account, checkout_tenant_id, state, id_order, note, amount_rial, received_at_ms
                FROM card_sms_deposit WHERE id = ? FOR UPDATE');
            $lock->execute([$deposit]);
            $receipt = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$receipt || $receipt['checkout_account'] !== $account || (int) $receipt['checkout_tenant_id'] !== $seller) {
                return null;
            }
            if ($receipt['state'] === 'checkout_paid') {
                $status = $pdo->prepare('SELECT state FROM checkout_seller_delivery WHERE invoice_id = UNHEX(?)');
                $status->execute([$receipt['id_order']]);
                $value = $status->fetchColumn();
                if ($value === false) {
                    throw new RuntimeException('Recorded payment missing its delivery');
                }
                return ['status' => $value, 'invoice_id' => $receipt['id_order']];
            }
            if ($receipt['state'] === 'checkout_review') {
                return ['status' => 'review', 'reason' => $receipt['note']];
            }
            if ($receipt['state'] !== 'checkout_pending') {
                return ['status' => 'ignored'];
            }

            $rial = (int) $receipt['amount_rial'];
            $observed = intdiv((int) $receipt['received_at_ms'], 1000);
            if ($rial <= 0 || $rial % 10 !== 0 || $observed <= 0 || $observed > time()) {
                return self::review($pdo, $deposit, 'amount_or_time_unverified');
            }
            $toman = intdiv($rial, 10);
            // A same-second candidate cannot be ordered relative to the deposit. It must
            // also prevent the older equal-price invoice from winning by elimination.
            $find = $pdo->prepare('SELECT LOWER(HEX(i.id)),i.issued_at FROM checkout_draft AS d
                JOIN checkout_seller_invoice AS i ON i.draft_id = d.id
                WHERE d.tenant_id = ? AND d.forapp_account = ? AND d.final_price = ? AND d.delivery_terms IS NOT NULL
                  AND NOT EXISTS (SELECT 1 FROM checkout_wallet_only w WHERE w.invoice_id=i.id)
                  AND i.issued_at <= ? AND d.expires_at > ? LIMIT 2 FOR UPDATE');
            $find->execute([$seller, $account, $toman, $observed, $observed]);
            $invoices = $find->fetchAll(PDO::FETCH_NUM);
            if (count($invoices) !== 1) {
                return self::review($pdo, $deposit, $invoices === [] ? 'no_matching_invoice' : 'ambiguous_amount');
            }
            [$invoice, $issued] = $invoices[0];
            if ((int) $issued === $observed) return self::review($pdo, $deposit, 'no_matching_invoice');
            $status = CheckoutInvoices::recordVerifiedPayment($pdo, $seller, $invoice, 'forapp:' . $deposit, $toman);
            if ($status !== 'ready_for_delivery') {
                return self::review($pdo, $deposit, 'invoice_not_payable');
            }
            $pdo->prepare("UPDATE card_sms_deposit SET state = 'checkout_paid', id_order = ?, updated_at = ? WHERE id = ?")
                ->execute([$invoice, time(), $deposit]);
            return ['status' => $status, 'invoice_id' => $invoice];
        });
    }

    private static function review(PDO $pdo, int $deposit, string $reason): array
    {
        $pdo->prepare("UPDATE card_sms_deposit SET state = 'checkout_review', note = ?, updated_at = ? WHERE id = ?")
            ->execute([$reason, time(), $deposit]);
        return ['status' => 'review', 'reason' => $reason];
    }
}
