<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * P3-06: CHIP's `api_key` was stored in plain text (it was missing from the sensitive-key list).
 * Encrypts every sensitive config value that is not encrypted yet. Idempotent.
 *
 * Also repairs values that the old admin form encrypted twice (a masked field was swapped back
 * for the stored ciphertext and encrypted again): those are unwrapped to a single layer.
 */
return new class extends Migration
{
    private const SENSITIVE_KEYS = ['api_key', 'secret_key', 'api_secret', 'private_key', 'password', 'webhook_secret'];

    public function up(): void
    {
        $this->rewrite(function (string $value): string {
            $plain = $value;

            // Peel off every layer (double-encrypted values from the old form), then encrypt once.
            while (($inner = $this->decrypt($plain)) !== null) {
                $plain = $inner;
            }

            return Crypt::encryptString($plain);
        });
    }

    public function down(): void
    {
        // Back to plain text for api_key only (the other keys were already encrypted before).
        $this->rewrite(fn (string $value, string $key) => $key === 'api_key' ? ($this->decrypt($value) ?? $value) : $value);
    }

    private function rewrite(callable $transform): void
    {
        DB::table('payment_gateways')->orderBy('id')->each(function ($gateway) use ($transform) {
            $config = json_decode((string) $gateway->config, true);

            if (! is_array($config)) {
                return;
            }

            $changed = false;
            foreach (self::SENSITIVE_KEYS as $key) {
                if (isset($config[$key]) && is_string($config[$key]) && $config[$key] !== '') {
                    $new = $transform($config[$key], $key);
                    $changed = $changed || $new !== $config[$key];
                    $config[$key] = $new;
                }
            }

            if ($changed) {
                DB::table('payment_gateways')->where('id', $gateway->id)->update(['config' => json_encode($config)]);
            }
        });
    }

    private function decrypt(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }
};
