<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

class CashTransactionCustomerListTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    public function test_customer_dropdown_lists_only_this_companys_active_customers(): void
    {
        $this->seedRoles();
        $tenant = Tenant::create(['name' => 'Mine', 'slug' => 'mine', 'is_active' => true]);
        $other = Tenant::create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
        $user = $this->memberWithRole($tenant, 'owner');
        $this->subscribe($user);

        Customer::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'name' => 'Beta', 'code' => 'C-2', 'is_active' => true]);
        Customer::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha', 'code' => 'C-1', 'is_active' => true]);
        Customer::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'name' => 'Inactive', 'code' => 'C-3', 'is_active' => false]);
        Customer::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Not Mine', 'code' => 'C-9', 'is_active' => true]);

        TenantContext::setTenant($tenant);

        $this->actingAs($user)->get(route('sales.cash-transactions.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers', 2)
                ->where('customers.0.name', 'Alpha')
                ->where('customers.1.name', 'Beta'));
    }

    public function test_customer_created_from_the_form_comes_back_as_json(): void
    {
        $this->seedRoles();
        $tenant = Tenant::create(['name' => 'Mine', 'slug' => 'mine', 'is_active' => true]);
        $user = $this->memberWithRole($tenant, 'owner');
        $this->subscribe($user);
        TenantContext::setTenant($tenant);

        $this->actingAs($user)
            ->postJson(route('master.customers.store'), ['name' => 'Walk-in Ali'])
            ->assertSuccessful()
            ->assertJsonPath('name', 'Walk-in Ali');

        $this->assertSame($tenant->id, Customer::where('name', 'Walk-in Ali')->value('tenant_id'));
    }
}
