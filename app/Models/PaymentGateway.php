<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class PaymentGateway extends Model
{
    /**
     * Config keys stored encrypted and masked in the admin form (P3-06 adds api_key:
     * CHIP's API key is the credential that moves money).
     */
    public const SENSITIVE_KEYS = ['api_key', 'secret_key', 'api_secret', 'private_key', 'password', 'webhook_secret'];

    public const MASK = '********';

    protected $guarded = ['id'];

    /** Never serialise credentials. */
    protected $hidden = ['config'];

    protected $casts = [
        'is_active' => 'boolean',
        'is_sandbox' => 'boolean',
        'config' => 'array',
        'supported_currencies' => 'array',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
    ];

    /**
     * Gateways the code base implements, with the defaults a new row starts from.
     * Admins can only add gateways listed here: a row with any other code has no
     * integration behind it. Starts inactive, in sandbox, with empty credentials.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalog(): array
    {
        return [
            'chip' => [
                'name' => 'CHIP Payment Gateway',
                'description' => 'Modern payment infrastructure for Malaysian businesses. Supports FPX, Cards, E-Wallets, and BNPL.',
                'is_active' => false,
                'is_sandbox' => true,
                'config' => [
                    'brand_id' => '',
                    'api_key' => '',
                    'webhook_secret' => '',
                    'webhook_url' => '',
                ],
                'supported_currencies' => ['MYR', 'USD', 'SGD'],
                'min_amount' => 1.00,
                'max_amount' => null,
            ],
            'kipple_pay' => [
                'name' => 'UiTM Kipple Pay v1.6',
                'description' => 'Malaysian e-wallet payment gateway for UiTM ecosystem. Supports FPX, E-Wallet, and Card payments.',
                'is_active' => false,
                'is_sandbox' => true,
                'config' => [
                    'merchant_id' => '',
                    'api_key' => '',
                    'secret_key' => '',
                    'callback_url' => '',
                    'redirect_url' => '',
                ],
                'supported_currencies' => ['MYR'],
                'min_amount' => 1.00,
                'max_amount' => 30000.00,
            ],
        ];
    }

    /**
     * Get all active payment gateways
     */
    public static function getActive()
    {
        return static::where('is_active', true)->get();
    }

    /**
     * Get gateway by code
     */
    public static function findByCode(string $code): ?self
    {
        return static::where('code', $code)->first();
    }

    /**
     * Get decrypted config value
     */
    public function getDecryptedConfig(string $key, mixed $default = null): mixed
    {
        $config = $this->config ?? [];
        $value = $config[$key] ?? null;

        if ($value === null) {
            return $default;
        }

        if (in_array($key, self::SENSITIVE_KEYS, true)) {
            // Values saved before they were encrypted are returned as stored.
            return self::decryptOrNull($value) ?? $value;
        }

        return $value;
    }

    /**
     * Set config with encryption for sensitive values
     */
    public function setSecureConfig(array $config): void
    {
        foreach ($config as $key => $value) {
            // Already-encrypted values (kept from a masked form field) are not encrypted twice.
            if (in_array($key, self::SENSITIVE_KEYS, true) && is_string($value) && $value !== ''
                && self::decryptOrNull($value) === null) {
                $config[$key] = Crypt::encryptString($value);
            }
        }

        $this->config = $config;
    }

    public static function decryptOrNull(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }
    }

    /**
     * Check if gateway supports a currency
     */
    public function supportsCurrency(string $currency): bool
    {
        if (empty($this->supported_currencies)) {
            return true; // No restrictions
        }

        return in_array($currency, $this->supported_currencies);
    }

    /**
     * Check if amount is within limits
     */
    public function isAmountValid(float $amount): bool
    {
        if ($this->min_amount !== null && $amount < $this->min_amount) {
            return false;
        }

        if ($this->max_amount !== null && $amount > $this->max_amount) {
            return false;
        }

        return true;
    }

    /**
     * Scope for active gateways
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
