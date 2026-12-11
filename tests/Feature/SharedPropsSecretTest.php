<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** P1-03 */
class SharedPropsSecretTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'super-secret-myinvois-value';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create([
            'myinvois_client_id' => 'client-id-123',
            'myinvois_client_secret' => self::SECRET,
            'einvoice_config' => ['token' => 'cfg-token-value'],
        ]);
        TenantContext::setTenant($this->tenant);

        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    public function test_secret_and_settings_are_not_in_shared_props(): void
    {
        $response = $this->get(route('dashboard'))->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->where('auth.current_tenant.id', $this->tenant->id)
            ->where('auth.current_tenant.name', $this->tenant->name)
            ->missing('auth.current_tenant.myinvois_client_secret')
            ->missing('auth.current_tenant.einvoice_config')
            ->missing('auth.current_tenant.settings')
            ->missing('auth.user.current_tenant.myinvois_client_secret')
            ->missing('auth.user.current_tenant.settings')
            ->etc());

        $response->assertDontSee(self::SECRET);
        $response->assertDontSee('cfg-token-value');
    }

    public function test_secret_is_encrypted_at_rest_and_round_trips(): void
    {
        $raw = DB::table('tenants')->where('id', $this->tenant->id)->value('myinvois_client_secret');

        $this->assertNotSame(self::SECRET, $raw);
        $this->assertSame(self::SECRET, Crypt::decryptString($raw));
        $this->assertSame(self::SECRET, $this->tenant->fresh()->myinvois_client_secret);
    }

    public function test_einvoice_settings_page_masks_the_secret(): void
    {
        $this->get(route('einvoice.settings'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('settings.myinvois_client_secret', '********')
                ->etc())
            ->assertDontSee(self::SECRET);
    }

    public function test_migration_encrypts_existing_plaintext_and_is_idempotent(): void
    {
        DB::table('tenants')->where('id', $this->tenant->id)->update(['myinvois_client_secret' => 'plain-old-secret']);

        $migration = require database_path('migrations/2026_12_11_000003_encrypt_tenant_myinvois_client_secret.php');
        $migration->up();
        $once = DB::table('tenants')->where('id', $this->tenant->id)->value('myinvois_client_secret');
        $migration->up();
        $twice = DB::table('tenants')->where('id', $this->tenant->id)->value('myinvois_client_secret');

        $this->assertSame($once, $twice);
        $this->assertSame('plain-old-secret', $this->tenant->fresh()->myinvois_client_secret);
    }
}
