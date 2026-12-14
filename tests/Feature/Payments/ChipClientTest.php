<?php

namespace Tests\Feature\Payments;

use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Services\Payments\Chip\ChipClient;
use App\Services\Payments\Chip\ChipException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** G4-02: the one CHIP client used by subscriptions and by companies' own accounts. */
class ChipClientTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-chip-key-not-real-0123456789abcdef';

    public function test_create_purchase_sends_the_brand_and_key_and_returns_the_checkout(): void
    {
        Http::fake(['gate.chip-in.asia/api/v1/purchases/' => Http::response([
            'id' => 'a1b2c3', 'checkout_url' => 'https://gate.chip-in.asia/p/a1b2c3/', 'status' => 'created',
        ], 201)]);

        $purchase = $this->client()->createPurchase([
            'client' => ['email' => 'ali@pelanggan.my'],
            'purchase' => ['currency' => 'MYR', 'products' => [['name' => 'Invoice INV-1', 'price' => 12345]]],
            'reference' => 'INV-1',
        ]);

        $this->assertSame('a1b2c3', $purchase['id']);
        $this->assertSame('https://gate.chip-in.asia/p/a1b2c3/', $purchase['checkout_url']);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === 'https://gate.chip-in.asia/api/v1/purchases/'
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY)
            && $r['brand_id'] === 'brand-1'
            && $r['purchase']['products'][0]['price'] === 12345
            && $r['reference'] === 'INV-1');
    }

    public function test_create_purchase_is_never_retried(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('timed out');
        });

        try {
            $this->client()->createPurchase(['reference' => 'INV-1']);
            $this->fail('expected ChipException');
        } catch (ChipException $e) {
            $this->assertSame('Could not reach CHIP. Please try again in a moment.', $e->getMessage());
        }
        $this->assertSame(1, $calls, 'a lost reply must not create a second purchase');
    }

    public function test_reads_are_retried_once_on_a_connection_error(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                throw new ConnectionException('reset');
            }

            return Http::response(['id' => 'a1b2c3', 'status' => 'paid', 'payment' => ['amount' => 500]]);
        });

        $this->assertSame('paid', $this->client()->getPurchase('a1b2c3')['status']);
        $this->assertSame(2, $calls);
    }

    public function test_get_purchase_rejects_bad_ids_and_mismatched_answers(): void
    {
        Http::fake(['gate.chip-in.asia/api/v1/purchases/*' => Http::response(['id' => 'someone-else', 'status' => 'paid'])]);

        try {
            $this->client()->getPurchase('../public_key');
            $this->fail('expected ChipException');
        } catch (ChipException) {
            Http::assertNothingSent();
        }

        $this->expectException(ChipException::class);
        $this->client()->getPurchase('a1b2c3');
    }

    public function test_errors_are_friendly_and_logs_never_hold_the_key(): void
    {
        Log::spy();
        Http::fake([
            'gate.chip-in.asia/api/v1/purchases/missing1/' => Http::response(['detail' => 'Not found'], 404),
            'gate.chip-in.asia/api/v1/purchases/' => Http::response(['brand_id' => ['invalid']], 400),
            'gate.chip-in.asia/api/v1/public_key/' => Http::response([], 401),
        ]);

        $this->assertChipError(fn () => $this->client()->getPurchase('missing1'), 'CHIP has no such purchase.', 404);
        $this->assertChipError(fn () => $this->client()->createPurchase([]), 'CHIP did not accept this Brand ID. Check it matches the API key.', 400);
        $this->assertChipError(fn () => $this->client()->getPublicKey(), 'CHIP rejected the API key. Check you copied the secret key for this Brand ID.', 401);

        Log::shouldHaveReceived('warning')->times(3)->withArgs(function (string $message, array $context) {
            $flat = json_encode($context);

            return ! str_contains($flat, self::KEY) && $context['brand_id'] === 'brand-1'
                && ! str_contains($flat, 'missing1'); // purchase ids are reduced to :id
        });
    }

    public function test_signature_verification(): void
    {
        $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $pem = openssl_pkey_get_details($private)['key'];
        $body = '{"id":"a1b2c3","status":"paid"}';
        openssl_sign($body, $raw, $private, OPENSSL_ALGO_SHA256);
        $signature = base64_encode($raw);

        $this->assertTrue(ChipClient::verifySignature($body, $signature, $pem));
        // Pasted on one line, or with literal \n: still the same key.
        $this->assertTrue(ChipClient::verifySignature($body, $signature, str_replace("\n", ' ', $pem)));
        $this->assertTrue(ChipClient::verifySignature($body, $signature, addcslashes($pem, "\n")));

        $this->assertFalse(ChipClient::verifySignature($body.' ', $signature, $pem), 'tampered body');
        $this->assertFalse(ChipClient::verifySignature($body, null, $pem), 'no signature');
        $this->assertFalse(ChipClient::verifySignature($body, '%%%not-base64%%%', $pem));
        $this->assertFalse(ChipClient::verifySignature($body, $signature, ''), 'no key: never accepted');
        $this->assertFalse(ChipClient::verifySignature($body, $signature, 'garbage'));

        $other = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]))['key'];
        $this->assertFalse(ChipClient::verifySignature($body, $signature, $other), 'signed by another account');

        $this->assertTrue(ChipClient::isValidPublicKey($pem));
        $this->assertFalse(ChipClient::isValidPublicKey('garbage'));
    }

    public function test_built_from_the_platform_row_or_a_company_account(): void
    {
        $gateway = PaymentGateway::create(['code' => 'chip', 'name' => 'CHIP', 'is_active' => true, 'is_sandbox' => true, 'config' => []]);
        $gateway->setSecureConfig(['brand_id' => 'platform-brand', 'api_key' => self::KEY]);
        $gateway->save();

        $platform = ChipClient::fromGateway($gateway->fresh());
        $this->assertSame('platform-brand', $platform->brandId());
        $this->assertTrue($platform->isSandbox());

        $tenant = Tenant::factory()->create();
        $account = TenantPaymentAccount::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenant->id, 'provider' => 'chip', 'brand_id' => 'company-brand', 'api_key' => self::KEY,
            'api_key_last4' => 'cdef', 'status' => 'active', 'is_sandbox' => false,
        ]);

        $company = ChipClient::fromAccount($account);
        $this->assertSame('company-brand', $company->brandId());
        $this->assertFalse($company->isSandbox());

        Http::fake(['*' => Http::response(['available_payment_methods' => ['fpx']])]);
        $company->paymentMethods();
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer '.self::KEY) && str_contains($r->url(), 'brand_id=company-brand'));
    }

    private function client(): ChipClient
    {
        return new ChipClient('brand-1', self::KEY, true);
    }

    private function assertChipError(\Closure $call, string $message, int $code): void
    {
        try {
            $call();
            $this->fail("expected ChipException: {$message}");
        } catch (ChipException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($code, $e->getCode());
        }
    }
}
