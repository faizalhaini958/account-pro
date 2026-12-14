<?php

namespace App\Services\Payment;

use App\Models\PaymentGateway;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Payments\Chip\ChipClient;
use App\Services\Payments\Chip\ChipException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * CHIP Payment Gateway Integration
 *
 * Documentation: https://github.com/CHIPAsia/chip-php-sdk
 * API Docs: https://developer.chip-in.asia/api
 *
 * Required Configuration:
 * - brand_id: Your CHIP Brand ID (required)
 * - api_key: Your CHIP API Key (required)
 * - webhook_secret: Public key for webhook signature verification (optional, for webhooks)
 *
 * Note: For basic payment processing, only brand_id and api_key are required.
 * The webhook_secret is only needed if you're using webhooks for payment notifications.
 *
 * G4-02: HTTP calls and signature checks go through ChipClient, shared with companies' own CHIP
 * accounts. Behaviour is unchanged, including skipping the signature check when no key is stored
 * (acceptable for the platform's own row; company callbacks always require it, G4-04).
 */
class ChipGateway implements PaymentGatewayInterface
{
    protected PaymentGateway $gatewayModel;

    protected string $brandId;

    protected string $apiKey;

    protected ?string $webhookSecret;

    protected ChipClient $client;

    public function __construct(PaymentGateway $gatewayModel)
    {
        $this->gatewayModel = $gatewayModel;
        $this->brandId = $gatewayModel->getDecryptedConfig('brand_id');
        $this->apiKey = $gatewayModel->getDecryptedConfig('api_key');
        $this->webhookSecret = $gatewayModel->getDecryptedConfig('webhook_secret');
        $this->client = ChipClient::fromGateway($gatewayModel);
    }

    public function createPayment(User $user, float $amount, string $currency, array $metadata = []): array
    {
        $reference = 'ORD-'.time().'-'.uniqid();

        // Convert to cents
        $amountCents = (int) round($amount * 100);

        try {
            // Generate callback URLs
            // CHIP doesn't allow custom ports (only 80/443)
            // For local development, you need to use ngrok or similar tunneling service
            $successCallback = route('checkout.callback', ['gateway' => 'chip']);
            $failureCallback = route('checkout.callback', ['gateway' => 'chip']);
            $cancelCallback = route('subscription.payment.failed');

            // Redirect URLs - where the user is redirected after payment
            $successRedirect = route('subscription.payment.success');
            $failureRedirect = route('subscription.payment.failed');

            // If in local development without proper domain, log warning
            if (app()->environment('local') && (str_contains($successCallback, ':8000') || str_contains($successCallback, 'localhost'))) {
                Log::warning('CHIP Payment: Using local callback URLs. CHIP requires public URLs without custom ports. Use ngrok or skip callbacks in sandbox mode.');

                // For sandbox testing, you can optionally skip callbacks
                // CHIP will still work but won't redirect back automatically
                // Include redirect URLs for user experience
                $payloadData = [
                    'brand_id' => $this->brandId,
                    'client' => [
                        'email' => $user->email,
                        'phone' => $user->phone ?? '000000000',
                        'full_name' => $user->name,
                    ],
                    'purchase' => [
                        'currency' => $currency,
                        'products' => [
                            [
                                'name' => 'Subscription Plan',
                                'price' => $amountCents,
                                'quantity' => 1,
                            ],
                        ],
                    ],
                    'reference' => $reference,
                    // Add redirect URLs for user to be redirected after payment
                    'success_redirect' => $successRedirect,
                    'failure_redirect' => $failureRedirect,
                ];
            } else {
                $payloadData = [
                    'brand_id' => $this->brandId,
                    'client' => [
                        'email' => $user->email,
                        'phone' => $user->phone ?? '000000000',
                        'full_name' => $user->name,
                    ],
                    'purchase' => [
                        'currency' => $currency,
                        'products' => [
                            [
                                'name' => 'Subscription Plan',
                                'price' => $amountCents,
                                'quantity' => 1,
                            ],
                        ],
                    ],
                    'reference' => $reference,
                    'success_callback' => $successCallback,
                    'failure_callback' => $failureCallback,
                    'cancel_callback' => $cancelCallback,
                    // Add redirect URLs for user to be redirected after payment
                    'success_redirect' => $successRedirect,
                    'failure_redirect' => $failureRedirect,
                ];
            }

            try {
                $data = $this->client->createPurchase($payloadData);
            } catch (ChipException $e) {
                Log::error('Chip Payment Error: '.$e->getMessage());
                throw new \Exception('Failed to initiate payment with Chip.', 0, $e);
            }

            // Return URL and Transaction ID if possible
            return [
                'redirect_url' => $data['checkout_url'],
                'transaction_id' => $data['id'],
                'metadata' => $data,
            ];
        } catch (\Exception $e) {
            Log::error('Chip Payment Exception: '.$e->getMessage());
            throw $e;
        }
    }

    public function handleCallback(Request $request): Transaction
    {
        // Verify webhook signature if webhook_secret is configured
        if ($this->webhookSecret) {
            $this->verifyWebhookSignature($request);
        }

        $id = $request->input('id');

        if (! $id) {
            throw new \Exception('Invalid callback data: Missing purchase ID');
        }

        return $this->verifyPurchase($id);
    }

    public function verifyPurchase(string $id): Transaction
    {

        // Verify payment status with CHIP API to ensure authenticity
        try {
            $data = $this->client->getPurchase($id);
        } catch (ChipException $e) {
            Log::error('CHIP: Failed to verify transaction', ['purchase_id' => $id, 'error' => $e->getMessage()]);
            throw new \Exception('Failed to verify transaction with CHIP', 0, $e);
        }

        if (($data['id'] ?? null) !== $id || ! isset($data['payment']['amount'])) {
            throw new \Exception('Invalid CHIP purchase response');
        }
        $status = $this->mapStatus($data['status']);

        // Return transaction data (will be saved by the caller)
        return new Transaction([
            'transaction_id' => $data['id'],
            'status' => $status,
            'amount' => $data['payment']['amount'] / 100, // Convert from cents
            'currency' => $data['purchase']['currency'] ?? 'MYR',
            'metadata' => $data,
        ]);
    }

    /**
     * Verify a CHIP callback/webhook signature (P3-13).
     *
     * CHIP signs the raw request body with RSA-SHA256 and sends the base64 signature in X-Signature.
     * `webhook_secret` holds CHIP's public key (PEM, from the CHIP dashboard / GET /public_key/).
     * A missing or wrong signature is refused. The purchase is still re-fetched from the CHIP API
     * and the amount compared (SubscriptionPaymentService) as a second layer.
     */
    protected function verifyWebhookSignature(Request $request): void
    {
        $signature = $request->header(ChipClient::SIGNATURE_HEADER);

        if (! $signature) {
            Log::warning('CHIP: callback received without signature');
            throw new \Exception('Missing webhook signature');
        }

        if (! ChipClient::isValidPublicKey((string) $this->webhookSecret)) {
            Log::error('CHIP: configured public key (webhook_secret) is not a valid PEM public key');
            throw new \Exception('Invalid CHIP public key configuration');
        }

        $body = $request->getContent();

        // Dashboard webhooks are signed with the webhook's own key (webhook_secret); the
        // success_callback sent with each purchase is signed with the brand's key (GET /public_key/).
        // Both reach this URL, so either key is accepted.
        if (ChipClient::verifySignature($body, $signature, (string) $this->webhookSecret)) {
            return;
        }

        $brandKey = $this->brandPublicKey();
        if ($brandKey && ChipClient::verifySignature($body, $signature, $brandKey)) {
            return;
        }

        Log::warning('CHIP: callback signature verification failed', ['ip' => $request->ip()]);
        throw new \Exception('Invalid webhook signature');
    }

    /** The brand's callback-signing key from CHIP, cached for a day. Null when CHIP can't be reached. */
    protected function brandPublicKey(): ?string
    {
        $cacheKey = 'chip:brand_public_key:'.sha1($this->brandId.'|'.(int) $this->gatewayModel->is_sandbox);

        if ($cached = Cache::get($cacheKey)) {
            return $cached;
        }

        try {
            $key = $this->client->getPublicKey();
        } catch (ChipException $e) {
            Log::warning('CHIP: could not fetch the brand public key', ['error' => $e->getMessage()]);

            return null;
        }

        Cache::put($cacheKey, $key, now()->addDay());

        return $key;
    }

    /** Kept for callers of the old name; the implementation lives in ChipClient (G4-02). */
    public static function normalisePublicKey(string $key): string
    {
        return ChipClient::normalisePublicKey($key);
    }

    protected function mapStatus($chipStatus): string
    {
        return match ($chipStatus) {
            'paid' => 'success',
            'pending' => 'pending',
            'failed', 'cancelled' => 'failed',
            default => 'pending',
        };
    }
}
