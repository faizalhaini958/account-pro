<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminPaymentGatewayStoreTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_super_admin' => true]);
    }

    public function test_index_offers_catalog_gateways_not_yet_added(): void
    {
        PaymentGateway::create(['code' => 'chip'] + PaymentGateway::catalog()['chip']);

        $this->actingAs($this->admin())->get(route('admin.settings.payment-gateways'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('gateways', 1)
                ->has('available', 1)
                ->where('available.0.code', 'kipple_pay'));
    }

    public function test_admin_can_add_a_catalog_gateway_inactive_in_sandbox(): void
    {
        $response = $this->actingAs($this->admin())
            ->post(route('admin.settings.payment-gateways.store'), ['code' => 'chip']);

        $gateway = PaymentGateway::findByCode('chip');
        $this->assertNotNull($gateway);
        $this->assertFalse($gateway->is_active);
        $this->assertTrue($gateway->is_sandbox);
        $this->assertSame('CHIP Payment Gateway', $gateway->name);
        $response->assertRedirect(route('admin.settings.payment-gateways.edit', $gateway));
    }

    public function test_unknown_or_duplicate_codes_are_rejected(): void
    {
        $admin = $this->admin();
        PaymentGateway::create(['code' => 'chip'] + PaymentGateway::catalog()['chip']);

        $this->actingAs($admin)->post(route('admin.settings.payment-gateways.store'), ['code' => 'stripe'])
            ->assertSessionHasErrors('code');
        $this->actingAs($admin)->post(route('admin.settings.payment-gateways.store'), ['code' => 'chip'])
            ->assertSessionHasErrors('code');

        $this->assertSame(1, PaymentGateway::count());
    }

    public function test_non_admin_cannot_add_a_gateway(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => false]))
            ->post(route('admin.settings.payment-gateways.store'), ['code' => 'chip']);

        $this->assertSame(0, PaymentGateway::count());
    }

    public function test_seeder_does_not_overwrite_configured_credentials(): void
    {
        $gateway = PaymentGateway::create(['code' => 'chip'] + PaymentGateway::catalog()['chip']);
        $gateway->setSecureConfig(['brand_id' => 'brand-1', 'api_key' => 'live-key']);
        $gateway->save();

        $this->seed(\Database\Seeders\PaymentGatewaySeeder::class);

        $this->assertSame('live-key', $gateway->fresh()->getDecryptedConfig('api_key'));
        $this->assertSame(2, PaymentGateway::count());
    }
}
