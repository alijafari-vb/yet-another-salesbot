<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class SellerTransfer
{
    /** Apply after validating the original registration, including obsolete credentials. */
    public static function policy(string $name, array $channel): array
    {
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $owned = isset($channel['registrationOwner']) || isset($channel['managedOwner'])
            || isset($channel['publicationSource']) || isset($channel['cardOwner']);
        // Standalone direct stores have no reseller owner or parent channel.
        if (!$owned && ($name === $primary || (($channel['independentStore'] ?? false) === true
            && !getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)))) {
            return $channel;
        }
        unset($channel['customerWallet'], $channel['forappKey'], $channel['forappAccount'], $channel['paymentSigningKey']);
        $channel['manualCardOnly'] = true;
        $card = $channel['transferCard'] ?? '';
        $channel['paymentInstructions'] = "فقط کارت‌به‌کارت با تأیید دستی نماینده\n"
            . (is_string($card) && preg_match('/\A[0-9]{16}\z/', $card)
                ? "شماره کارت نماینده\n" . implode(' ', str_split($card, 4))
                    . "\nپس از واریز، شناسه سفارش و کد پیگیری را خصوصی برای نماینده بفرستید. تا تأیید واریز دوباره پرداخت نکنید."
                : 'شماره کارت ثبت نشده است. واریز نکنید و با نماینده تماس بگیرید.');
        return $channel;
    }

    /** The caller authenticates the owner and derives the store. No customer receipt authorizes a sale. */
    public static function approve(PDO $db, int $shop, string $actor, string $invoice, string $amount, string $code): string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $invoice) || !preg_match('/\A[1-9][0-9]{0,17}\z/', $amount)
            || !preg_match('/\A[0-9]{6,32}\z/', $code) || trim($code, '0') === '') throw new DomainException();
        $work = static function () use ($db, $shop, $actor, $invoice, $amount, $code): string {
            $member = SellerMembership::tenant($db, $shop, true);
            if ($member && $member['status'] !== 'active') throw new DomainException();
            $ref = 'card/' . ltrim($code, '0');
            $result = CheckoutInvoices::recordVerifiedPayment($db, $shop, $invoice, $ref, (int) $amount);
            if (in_array($result, ['not_found', 'conflict'], true)) throw new DomainException();
            $db->prepare('INSERT INTO checkout_card_approval (tenant_id,invoice_id,approved_by,approved_at)
                VALUES (?,UNHEX(?),?,?) ON DUPLICATE KEY UPDATE approved_at=approved_at')
                ->execute([$shop, $invoice, $actor, time()]);
            return $result;
        };
        return $db->inTransaction() ? $work() : Store::tx($db, $work);
    }
}
