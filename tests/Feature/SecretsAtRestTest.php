<?php

namespace Tests\Feature;

use App\Models\PaymentGateway;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-06 */
class SecretsAtRestTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private function chip(array $config): PaymentGateway
    {
        return PaymentGateway::create([
            'code' => 'chip', 'name' => 'CHIP', 'is_active' => true, 'is_sandbox' => true, 'config' => $config,
        ]);
    }

    private function rawConfig(PaymentGateway $gateway): array
    {
        return json_decode(DB::table('payment_gateways')->where('id', $gateway->id)->value('config'), true);
    }

    public function test_api_key_is_encrypted_at_rest_and_readable_by_the_gateway(): void
    {
        $gateway = $this->chip([]);
        $gateway->setSecureConfig(['brand_id' => 'brand-1', 'api_key' => 'live-api-key']);
        $gateway->save();

        $raw = $this->rawConfig($gateway);
        $this->assertNotSame('live-api-key', $raw['api_key']);
        $this->assertSame('brand-1', $raw['brand_id']);
        $this->assertSame('live-api-key', $gateway->fresh()->getDecryptedConfig('api_key'));
        $this->assertArrayNotHasKey('config', $gateway->fresh()->toArray());
    }

    public function test_saving_the_admin_form_with_masked_secrets_does_not_encrypt_twice(): void
    {
        $gateway = $this->chip([]);
        $gateway->setSecureConfig(['brand_id' => 'brand-1', 'api_key' => 'live-api-key', 'webhook_secret' => 'whsec']);
        $gateway->save();

        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)->get(route('admin.settings.payment-gateways.edit', $gateway))
            ->assertInertia(fn (Assert $page) => $page
                ->where('gateway.config.api_key', PaymentGateway::MASK)
                ->where('gateway.config.webhook_secret', PaymentGateway::MASK));

        $this->actingAs($admin)->patch(route('admin.settings.payment-gateways.update', $gateway), [
            'name' => 'CHIP',
            'is_active' => true,
            'is_sandbox' => true,
            'config' => ['brand_id' => 'brand-2', 'api_key' => PaymentGateway::MASK, 'webhook_secret' => PaymentGateway::MASK],
        ])->assertSessionHasNoErrors();

        $fresh = $gateway->fresh();
        $this->assertSame('live-api-key', $fresh->getDecryptedConfig('api_key'));
        $this->assertSame('whsec', $fresh->getDecryptedConfig('webhook_secret'));
        $this->assertSame('brand-2', $fresh->getDecryptedConfig('brand_id'));
    }

    public function test_migration_encrypts_plain_keys_and_repairs_double_encryption(): void
    {
        $gateway = $this->chip([]);
        DB::table('payment_gateways')->where('id', $gateway->id)->update(['config' => json_encode([
            'brand_id' => 'brand-1',
            'api_key' => 'plain-api-key',
            'webhook_secret' => Crypt::encryptString(Crypt::encryptString('whsec')),
        ])]);

        $migration = require database_path('migrations/2026_12_13_000001_encrypt_payment_gateway_sensitive_config.php');
        $migration->up();
        $migration->up(); // idempotent

        $fresh = $gateway->fresh();
        $this->assertNotSame('plain-api-key', $this->rawConfig($gateway)['api_key']);
        $this->assertSame('plain-api-key', $fresh->getDecryptedConfig('api_key'));
        $this->assertSame('whsec', $fresh->getDecryptedConfig('webhook_secret'));
        $this->assertSame('brand-1', $this->rawConfig($gateway)['brand_id']);
    }

    public function test_shared_auth_user_is_trimmed(): void
    {
        $this->seedRoles();
        $tenant = Tenant::factory()->create();
        $user = $this->memberWithRole($tenant, 'owner');
        $user->forceFill(['admin_notes' => 'internal', 'last_login_ip' => '10.1.2.3', 'ban_reason' => 'x'])->save();

        $this->actingAs($user)->get(route('companies.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.id', $user->id)
                ->missing('auth.user.admin_notes')
                ->missing('auth.user.last_login_ip')
                ->missing('auth.user.ban_reason')
                ->missing('auth.user.is_super_admin')
                ->missing('auth.user.status'));
    }

    public function test_warning_flash_is_shared(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(['warning' => 'Langganan tamat'])->get(route('companies.index'))
            ->assertInertia(fn (Assert $page) => $page->where('flash.warning', 'Langganan tamat'));
    }

    public function test_super_admin_flag_and_status_are_not_mass_assignable(): void
    {
        $user = User::factory()->create(['is_super_admin' => false, 'status' => 'active']);

        $user->fill(['is_super_admin' => true, 'status' => 'banned', 'admin_notes' => 'x'])->save();

        $fresh = $user->fresh();
        $this->assertFalse($fresh->isSuperAdmin());
        $this->assertSame('active', $fresh->status);

        $fresh->ban('spam', null);
        $this->assertTrue($fresh->fresh()->isBanned());
        $fresh->unban();
        $this->assertSame('active', $fresh->fresh()->status);
    }
}
