<?php

namespace App\Services\Payments\Chip;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP client for ONE set of CHIP credentials (a company's own account, G4-01; the platform's
 * subscription account moves onto it in G4-02, which also adds purchases and signature checks).
 *
 * - CHIP serves sandbox and live from the same URL; which one is decided by the key.
 * - 15 s timeout, one retry on a connection error. Logs never contain the key.
 * - ⚠ unconfirmed: the response shapes of /public_key/ and /payment_methods/ are taken from CHIP's
 *   public API reference; confirm against a sandbox account in G4-07.
 */
class ChipClient
{
    public const BASE_URL = 'https://gate.chip-in.asia/api/v1';

    public function __construct(
        private readonly string $brandId,
        private readonly string $apiKey,
        private readonly bool $sandbox = false,
    ) {}

    /** PEM public key CHIP signs this account's callbacks with. */
    public function getPublicKey(): string
    {
        $body = $this->get('/public_key/')->json();
        $pem = is_string($body) ? $body : (string) ($body['public_key'] ?? '');

        if (! str_contains($pem, 'BEGIN PUBLIC KEY')) {
            throw new ChipException('CHIP did not return a public key.');
        }

        return str_replace('\n', "\n", trim($pem));
    }

    /**
     * Payment methods enabled for the brand, e.g. ['fpx', 'duitnow_qr', 'visa', 'mastercard'].
     *
     * @return list<string>
     */
    public function paymentMethods(string $currency = 'MYR'): array
    {
        $body = $this->get('/payment_methods/', ['brand_id' => $this->brandId, 'currency' => $currency])->json();
        $methods = $body['available_payment_methods'] ?? null;

        if (! is_array($methods)) {
            throw new ChipException('CHIP did not return the payment methods for this Brand ID.');
        }

        return array_values(array_filter($methods, 'is_string'));
    }

    public function isSandbox(): bool
    {
        return $this->sandbox;
    }

    private function get(string $path, array $query = []): Response
    {
        try {
            $response = $this->http()->get(self::BASE_URL.$path, $query);
        } catch (ConnectionException $e) {
            Log::warning('CHIP: connection failed', ['path' => $path, 'brand_id' => $this->brandId]);
            throw new ChipException('Could not reach CHIP. Please try again in a moment.', previous: $e);
        }

        if ($response->successful()) {
            return $response;
        }

        Log::warning('CHIP: request rejected', ['path' => $path, 'status' => $response->status(), 'brand_id' => $this->brandId]);

        throw new ChipException(match (true) {
            in_array($response->status(), [401, 403], true) => 'CHIP rejected the API key. Check you copied the secret key for this Brand ID.',
            $response->status() === 404 || $response->status() === 400 => 'CHIP did not accept this Brand ID. Check it matches the API key.',
            default => 'CHIP returned an error ('.$response->status().'). Please try again later.',
        });
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->apiKey)
            ->acceptJson()
            ->timeout(15)
            ->connectTimeout(5)
            ->retry(2, 500, fn ($e) => $e instanceof ConnectionException, throw: false);
    }
}
