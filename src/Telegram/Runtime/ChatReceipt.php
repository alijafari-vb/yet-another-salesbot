<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Payments\Fulfillment\Store;
use PDO;

final class ChatReceipt
{
    /** Repeat eligibility inside the write transaction after the Worker downloads the photo. */
    public static function accept(PDO $db, array $channel, array $data, bool $upload, string $name = 'seller'): bool
    {
        return Store::tx($db, static function () use ($db, $channel, $data, $upload, $name): bool {
            if (isset($channel['registrationOwner'])
                && SellerBotRegistry::status($db, $name, $channel, true) !== 'active') return false;
            $key = [$data['botId'], $data['updateId']];
            $seen = $db->prepare('SELECT 1 FROM seller_bot_updates WHERE bot_id=? AND update_id=?');
            $seen->execute($key);
            if ($seen->fetchColumn()) return false;
            $shop = $channel['sellerId'];
            $buyer = (string) $data['chatId'];
            if (\Faoxima\Orders\Checkout\OwnerCustomers::blocked($db, $shop, $buyer)) return false;
            $invoice = $data['invoice'];
            $order = CheckoutInvoices::find($db, $shop, $buyer, $invoice);
            if (!$order || $order['state'] !== 'awaiting_payment'
                || !\Faoxima\Orders\Checkout\TransferDestination::forInvoice($db, $shop, $invoice)
                || !in_array(SellerTransfer::status($db, $shop, $invoice), [null, 'rejected'], true)) return false;
            if (!$upload) return true;
            $claim = $db->prepare('INSERT IGNORE INTO seller_bot_updates (bot_id,update_id,received_at) VALUES (?,?,?)');
            $claim->execute([...$key, time()]);
            if ($claim->rowCount() !== 1) return false;
            SellerTransfer::upload($db, $shop, $buyer, null, $invoice, $data['photo'], true);
            return true;
        });
    }
}
