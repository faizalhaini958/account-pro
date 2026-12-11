<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-11 (D11: read-only when the owner's subscription has run out) */
class SubscriptionReadOnlyTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create();
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
    }

    private function expire(): void
    {
        $this->subscribe($this->owner, 'basic', ['status' => 'expired', 'ends_at' => now()->subDay()]);
    }

    public function test_expired_company_can_read_but_not_write(): void
    {
        $this->expire();

        $this->actingAs($this->owner)->get(route('sales.invoices.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('reports.profit-and-loss'))->assertOk();

        $this->actingAs($this->owner)->post(route('master.customers.store'), ['name' => 'Pelanggan Baru'])
            ->assertRedirect(route('checkout.index'))
            ->assertSessionHas('warning');
        $this->assertDatabaseMissing('customers', ['name' => 'Pelanggan Baru']);
    }

    public function test_expired_company_members_are_read_only_too(): void
    {
        $this->expire();
        $accountant = $this->memberWithRole($this->tenant, 'accountant');

        $this->actingAs($accountant)->post(route('master.customers.store'), ['name' => 'X'])
            ->assertRedirect(route('checkout.index'));
    }

    public function test_billing_is_reachable_while_read_only(): void
    {
        $this->expire();

        $this->actingAs($this->owner)->get(route('checkout.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('sales.invoices.index'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.read_only', true));
    }

    public function test_active_subscription_writes_normally(): void
    {
        $this->subscribe($this->owner, 'basic');

        $this->actingAs($this->owner)->post(route('master.customers.store'), ['name' => 'Pelanggan Aktif'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customers', ['name' => 'Pelanggan Aktif', 'tenant_id' => $this->tenant->id]);
    }

    public function test_accounts_without_any_subscription_history_are_not_locked(): void
    {
        $this->actingAs($this->owner)->post(route('master.customers.store'), ['name' => 'Pelanggan Lama'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customers', ['name' => 'Pelanggan Lama']);
    }

    public function test_super_admin_is_never_blocked(): void
    {
        $this->expire();
        $admin = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);

        $this->actingAs($admin)->post(route('master.customers.store'), ['name' => 'Oleh Admin'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customers', ['name' => 'Oleh Admin']);
    }
}
