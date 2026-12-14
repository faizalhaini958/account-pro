<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\SubscriptionPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSubscription;
use App\Services\Payment\ChipGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** P3-13 */
class ChipWebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private \OpenSSLAsymmetricKey $privateKey;

    private string $publicPem;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->publicPem = openssl_pkey_get_details($this->privateKey)['key'];

        $this->seed(\Database\Seeders\SubscriptionPlanSeeder::class);
        $basic = SubscriptionPlan::where('code', 'basic')->firstOrFail();
        $this->user = User::factory()->create();
        UserSubscription::create([
            'user_id' => $this->user->id, 'plan_id' => SubscriptionPlan::where('code', 'free')->value('id'),
            'status' => 'active', 'billing_cycle' => 'monthly', 'price' => 0, 'starts_at' => now(),
        ]);
        Transaction::create([
            'user_id' => $this->user->id, 'plan_id' => $basic->id, 'gateway' => 'chip', 'transaction_id' => 'purchase-9',
            'amount' => 49, 'currency' => 'MYR', 'status' => 'pending', 'metadata' => ['billing_cycle' => 'monthly'],
        ]);

        Http::fake(['gate.chip-in.asia/api/v1/purchases/purchase-9/' => Http::response([
            'id' => 'purchase-9', 'status' => 'paid', 'payment' => ['amount' => 4900], 'purchase' => ['currency' => 'MYR'],
        ])]);
    }

    private function gateway(?string $publicKey): void
    {
        $gateway = PaymentGateway::create(['code' => 'chip', 'name' => 'CHIP', 'is_active' => true, 'is_sandbox' => true, 'config' => []]);
        $gateway->setSecureConfig(['brand_id' => 'brand', 'api_key' => 'key', 'webhook_secret' => $publicKey]);
        $gateway->save();
    }

    private function postCallback(?string $signature, string $body = '{"id":"purchase-9","status":"paid"}')
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== null) {
            $headers['HTTP_X_SIGNATURE'] = $signature;
        }

        return $this->call('POST', route('checkout.callback', 'chip'), [], [], [], $headers, $body);
    }

    private function sign(string $body): string
    {
        openssl_sign($body, $raw, $this->privateKey, OPENSSL_ALGO_SHA256);

        return base64_encode($raw);
    }

    private function planCode(): string
    {
        return $this->user->subscription()->first()->plan->code;
    }

    public function test_correctly_signed_callback_is_accepted(): void
    {
        $this->gateway($this->publicPem);
        $body = '{"id":"purchase-9","status":"paid"}';

        $this->postCallback($this->sign($body), $body)->assertOk();

        $this->assertSame('basic', $this->planCode());
    }

    public function test_forged_or_unsigned_callbacks_are_refused(): void
    {
        $this->gateway($this->publicPem);
        $body = '{"id":"purchase-9","status":"paid"}';

        $this->postCallback(null, $body)->assertStatus(422);
        $this->postCallback(base64_encode('not-a-signature'), $body)->assertStatus(422);
        // Signature of a different body.
        $this->postCallback($this->sign('{"id":"purchase-1"}'), $body)->assertStatus(422);

        $this->assertSame('free', $this->planCode());
        // The brand key may be looked up, but the purchase is never fetched or applied.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'purchases/'));
    }

    public function test_callback_signed_with_the_brand_key_is_accepted_when_a_webhook_key_is_stored(): void
    {
        // webhook_secret holds the dashboard webhook's key; per-purchase success_callbacks are
        // signed with the brand's key from GET /public_key/.
        $webhookKey = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]))['key'];
        $this->gateway($webhookKey);
        Http::fake(['gate.chip-in.asia/api/v1/public_key/' => Http::response(json_encode($this->publicPem))]);
        $body = '{"id":"purchase-9","status":"paid"}';

        $this->postCallback($this->sign($body), $body)->assertOk();

        $this->assertSame('basic', $this->planCode());
    }

    public function test_key_pasted_on_one_line_still_works(): void
    {
        $oneLine = str_replace("\n", ' ', $this->publicPem);
        $this->gateway($oneLine);
        $body = '{"id":"purchase-9","status":"paid"}';

        $this->postCallback($this->sign($body), $body)->assertOk();
        $this->assertNotFalse(openssl_pkey_get_public(ChipGateway::normalisePublicKey(addcslashes($this->publicPem, "\n"))));
    }

    public function test_without_a_configured_key_the_api_refetch_still_guards(): void
    {
        $this->gateway(null);

        $this->postCallback(null)->assertOk();

        // Upgrade only happens because CHIP's API confirmed the paid amount.
        $this->assertSame('basic', $this->planCode());
        Http::assertSent(fn ($request) => str_contains($request->url(), 'purchases/purchase-9/'));
    }
}
