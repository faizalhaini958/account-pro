<?php

namespace App\Support;

/**
 * G4-04: display labels for receipt payment methods, including the ones CHIP receipts carry
 * (fpx, duitnow_qr, card, ewallet). Unknown values fall back to "Title Case".
 */
class PaymentMethods
{
    public const LABELS = [
        'cash' => 'Cash',
        'bank_transfer' => 'Bank Transfer',
        'cheque' => 'Cheque',
        'credit_card' => 'Credit Card',
        'fpx' => 'FPX',
        'duitnow_qr' => 'DuitNow QR',
        'card' => 'Card',
        'ewallet' => 'e-Wallet',
        'online' => 'Online payment',
    ];

    public static function label(?string $method): string
    {
        if ($method === null || $method === '') {
            return '-';
        }

        return self::LABELS[$method] ?? ucwords(str_replace('_', ' ', $method));
    }

    /**
     * CHIP's method name (⚠ `transaction_data.payment_method`, confirm in the sandbox) to ours:
     * fpx, fpx_b2b1 → fpx; duitnow_qr → duitnow_qr; visa/mastercard/maestro → card; e-wallets → ewallet.
     */
    public static function fromChip(?string $chipMethod): string
    {
        $m = strtolower((string) $chipMethod);

        return match (true) {
            str_starts_with($m, 'fpx') => 'fpx',
            str_contains($m, 'duitnow') => 'duitnow_qr',
            in_array($m, ['visa', 'mastercard', 'maestro', 'amex', 'unionpay', 'card'], true) => 'card',
            str_contains($m, 'wallet') || str_starts_with($m, 'razer') || in_array($m, ['tng', 'touchngo', 'grabpay', 'boost', 'shopeepay'], true) => 'ewallet',
            default => 'online',
        };
    }
}
