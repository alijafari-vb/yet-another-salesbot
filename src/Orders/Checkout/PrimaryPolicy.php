<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;

/** Additional restrictions on the installation's existing main-shop entry points.
 * Never grant a feature, waive a provider check or override staff permissions.
 */
final class PrimaryPolicy
{
    public static function allows(?PDO $db, string ...$keys): bool
    {
        $db ??= $GLOBALS['pdo'] ?? null;
        $configured = (bool)getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL',true);
        if (!$db) return !$configured;
        try {
            $flags = StorePolicy::effective($db,0,false);
        } catch (\PDOException $error) {
            // Standalone installations that have never installed the policy schema.
            if (!$configured && $error->getCode() === '42S02'
                && str_contains($error->getMessage(),'checkout_reseller_card_rule')) return true;
            throw $error;
        }
        foreach ($keys as $key) if (empty($flags[$key])) return false;
        return true;
    }

    /** Only for creating a new collection, never for callbacks or settling old receipts. */
    public static function collection(PDO $db, string $method, bool $deposit): bool
    {
        $keys = $deposit ? ['wallet','deposit'] : [];
        if (in_array($method,['card','online'],true)) $keys[] = $method;
        if (in_array($method,['digitaltron','nowpayment','plisio','tonpay','iranpay2'],true)
            || str_starts_with($method,'digitaltron_pay')) $keys[] = 'crypto';
        return self::allows($db,...$keys);
    }
}
