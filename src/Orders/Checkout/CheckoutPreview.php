<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

/** Legacy checkout display over an already-read wallet state. */
final class CheckoutPreview
{
    /**
     * @param array{checkout_id: mixed, status: mixed} $ck
     * @param array{balance: int, available: int} $state
     * @return array{
     *     checkout_id: string, final_price: int, recorded_balance: int, available_balance: int,
     *     can_use_wallet: bool, use_wallet: array{wallet_amount: int, external_amount: int},
     *     no_wallet: array{wallet_amount: int, external_amount: int}, status: string
     * }
     */
    public static function fromState(array $ck, int $final, array $state): array
    {
        $walletIfUse = min($state['available'], $final);
        $externalIfUse = $final - $walletIfUse;
        $canUse = $walletIfUse > 0 && $externalIfUse > 1;
        return [
            'checkout_id' => (string) $ck['checkout_id'],
            'final_price' => $final,
            'recorded_balance' => $state['balance'],
            'available_balance' => $state['available'],
            'can_use_wallet' => $canUse,
            'use_wallet' => [
                'wallet_amount' => $canUse ? $walletIfUse : 0,
                'external_amount' => $canUse ? $externalIfUse : $final,
            ],
            'no_wallet' => [
                'wallet_amount' => 0,
                'external_amount' => $final,
            ],
            'status' => (string) $ck['status'],
        ];
    }
}
