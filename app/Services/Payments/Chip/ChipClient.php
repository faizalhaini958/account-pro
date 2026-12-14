<?php

namespace App\Services\Payments\Chip;

use App\Models\PaymentGateway;
use App\Models\TenantPaymentAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * G4-02: HTTP client for ONE set of CHIP credentials. Used by the platform's subscription checkout
 * (ChipGateway, global `payment_gateways` row) and by each company's own account (G4-01/G4-03/G4-04),
 * so both share one tested implementation of purchases and callback signatures.
 *
 * - CHIP serves sandbox and live from the same URL; which one is decided by the key.
 * - 15 s timeout, 5 s connect timeout. Read-only GETs are retried once on a connection error.
 *   createPurchase() is NOT retried: if the request reached CHIP and only the reply was lost, a
 *   second POST would create a second purchase.
 * - Logs carry the path, status and brand ID, never the key or the response body.
 * - Every failure is a ChipException whose message is safe to show.
 */
class ChipClient
{
    public const BASE_URL = 'https://gate.chip-in.asia/api/v1';

    public const SIGNATURE_HEADER = 'X-Signature';

    public function __construct(
        private readonly string $brandId,
        private readonly string $apiKey,
        private readonly bool $sandbox = false,
    ) {}

    /** The platform's own account (subscriptions). */
    public static function fromGateway(PaymentGateway $gateway): self
    {
        return new self(
            (string) $gateway->getDecryptedConfig('brand_id'),
            (string) $gateway->getDecryptedConfig('api_key'),
            (bool) $gateway->is_sandbox,
        );
    }

    /** A company's own account (G4-01). */
    public static function fromAccount(TenantPaymentAccount $account): self
    {
        return new self($account->brand_id, $account->api_key, $account->is_sandbox);
    }

    public function brandId(): string
    {
        return $this->brandId;
    }

    public function isSandbox(): bool
    {
        return $this->sandbox;
    }

    // ---- purchases ---------------------------------------------------------------------------------

    /**
     * POST /purchases/. `brand_id` is filled in. Returns CHIP's purchase (id, checkout_url, status…).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPurchase(array $payload): array
    {
        $data = $this->send('post', '/purchases/', ['brand_id' => $this->brandId] + $payload, retry: false)->json();

        if (! is_array($data) || empty($data['id']) || empty($data['checkout_url'])) {
            throw new ChipException('CHIP did not return a checkout link.');
        }

        return $data;
    }

    /**
     * GET /purchases/{id}/. Callers must trust only this, never the callback body.
     *
     * @return array<string, mixed>
     */
    public function getPurchase(string $id): array
    {
        if (! preg_match('/^[A-Za-z0-9-]{1,100}$/', $id)) {
            throw new ChipException('Invalid CHIP purchase id.', 422);
        }

        $data = $this->send('get', '/purchases/'.$id.'/')->json();

        if (! is_array($data) || ($data['id'] ?? null) !== $id) {
            throw new ChipException('CHIP returned a different purchase than the one asked for.', 422);
        }

        return $data;
    }

    // ---- account -----------------------------------------------------------------------------------

    /** PEM public key CHIP signs this account's callbacks with. */
    public function getPublicKey(): string
    {
        $body = $this->send('get', '/public_key/')->json();
        $pem = is_string($body) ? $body : (string) ($body['public_key'] ?? '');

        if (! str_contains($pem, 'BEGIN PUBLIC KEY')) {
            throw new ChipException('CHIP did not return a public key.');
        }

        return self::normalisePublicKey($pem);
    }

    /**
     * Payment methods enabled for the brand, e.g. ['fpx', 'duitnow_qr', 'visa', 'mastercard'].
     *
     * @return list<string>
     */
    public function paymentMethods(string $currency = 'MYR'): array
    {
        $body = $this->send('get', '/payment_methods/', ['brand_id' => $this->brandId, 'currency' => $currency])->json();
        $methods = $body['available_payment_methods'] ?? null;

        if (! is_array($methods)) {
            throw new ChipException('CHIP did not return the payment methods for this Brand ID.');
        }

        return array_values(array_filter($methods, 'is_string'));
    }

    // ---- callback signatures -------------------------------------------------------------------------

    /**
     * CHIP signs the raw callback body with RSA PKCS#1 v1.5 over SHA-256 and sends the base64
     * signature in X-Signature. False for a missing/garbled signature, a bad key or a mismatch.
     * ⚠ confirm the header name for Collect callbacks in the sandbox (G4-07).
     */
    public static function verifySignature(string $rawBody, ?string $signature, string $publicKeyPem): bool
    {
        if ($signature === null || $signature === '' || trim($publicKeyPem) === '') {
            return false;
        }

        $key = openssl_pkey_get_public(self::normalisePublicKey($publicKeyPem));
        $raw = base64_decode($signature, true);

        return $key !== false && $raw !== false
            && openssl_verify($rawBody, $raw, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** True when the PEM (in any of the pasted forms normalisePublicKey() accepts) is a usable key. */
    public static function isValidPublicKey(string $publicKeyPem): bool
    {
        return trim($publicKeyPem) !== '' && openssl_pkey_get_public(self::normalisePublicKey($publicKeyPem)) !== false;
    }

    /**
     * Accepts the key as pasted into a one-line admin field: rebuilds a valid PEM block (64-character
     * lines between the BEGIN/END markers), also from literal "\n" sequences.
     */
    public static function normalisePublicKey(string $key): string
    {
        // Removes the markers, literal backslash-n sequences and all whitespace (real line breaks).
        $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\\\\n|\s+/', '', $key);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split((string) $body, 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    // ---- transport ---------------------------------------------------------------------------------

    private function send(string $method, string $path, array $data = [], bool $retry = true): Response
    {
        $request = Http::withToken($this->apiKey)->acceptJson()->timeout(15)->connectTimeout(5);
        if ($retry) {
            $request = $request->retry(2, 500, fn ($e) => $e instanceof ConnectionException, throw: false);
        }

        try {
            /** @var PendingRequest $request */
            $response = $method === 'post'
                ? $request->asJson()->post(self::BASE_URL.$path, $data)
                : $request->get(self::BASE_URL.$path, $data);
        } catch (ConnectionException $e) {
            Log::warning('CHIP: connection failed', ['method' => $method, 'path' => $this->logPath($path), 'brand_id' => $this->brandId]);
            throw new ChipException('Could not reach CHIP. Please try again in a moment.', previous: $e);
        }

        if ($response->successful()) {
            return $response;
        }

        Log::warning('CHIP: request rejected', ['method' => $method, 'path' => $this->logPath($path), 'status' => $response->status(), 'brand_id' => $this->brandId]);

        throw new ChipException(match (true) {
            in_array($response->status(), [401, 403], true) => 'CHIP rejected the API key. Check you copied the secret key for this Brand ID.',
            $response->status() === 404 && str_starts_with($path, '/purchases/') => 'CHIP has no such purchase.',
            in_array($response->status(), [400, 404], true) => 'CHIP did not accept this Brand ID. Check it matches the API key.',
            default => 'CHIP returned an error ('.$response->status().'). Please try again later.',
        }, $response->status());
    }

    /** Purchase ids are not secret, but keep logs uniform: /purchases/{id}/ → /purchases/:id/. */
    private function logPath(string $path): string
    {
        return preg_replace('#^/purchases/[^/]+/$#', '/purchases/:id/', $path) ?? $path;
    }
}
