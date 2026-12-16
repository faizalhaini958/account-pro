<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CashTransaction;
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

    public function test_transaction_details_can_load_as_json_for_the_modal_and_as_a_direct_page(): void
    {
        $this->seedRoles();
        $tenant = Tenant::create(['name' => 'Mine', 'slug' => 'mine', 'is_active' => true]);
        $user = $this->memberWithRole($tenant, 'owner');
        $this->subscribe($user);
        TenantContext::setTenant($tenant);

        $transaction = CashTransaction::create([
            'tenant_id' => $tenant->id,
            'number' => 'CS-MODAL-1',
            'type' => 'cash_sale',
            'date' => '2026-12-15',
            'description' => 'Modal sale',
            'amount' => 300,
            'total' => 300,
            'payment_method' => 'credit',
            'status' => 'posted',
        ]);

        $url = route('sales.cash-transactions.show', $transaction);
        $this->actingAs($user)->getJson($url)
            ->assertOk()
            ->assertJsonPath('transaction.id', $transaction->id)
            ->assertJsonPath('transaction.balance_due', 300)
            ->assertJsonStructure(['transaction' => ['payments'], 'bankAccounts']);

        $this->actingAs($user)->get($url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/CashTransactions/Show')
                ->where('transaction.id', $transaction->id)
                ->etc());
    }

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
            ->postJson(route('master.customers.store'), ['name' => 'Walk-in Ali', 'phone' => '0123456789'])
            ->assertSuccessful()
            ->assertJsonPath('name', 'Walk-in Ali');

        $this->assertSame($tenant->id, Customer::where('name', 'Walk-in Ali')->value('tenant_id'));
    }

    public function test_customer_directory_finds_phone_across_pages_and_still_finds_names(): void
    {
        $this->seedRoles();
        $tenant = Tenant::create(['name' => 'Mine', 'slug' => 'mine', 'is_active' => true]);
        $user = $this->memberWithRole($tenant, 'owner');
        $this->subscribe($user);
        TenantContext::setTenant($tenant);

        Customer::create(['name' => 'Ali', 'phone' => '+60 12-345 6789']);
        Customer::create(['name' => 'Siti', 'phone' => '0198887777']);
        foreach (range(1, 12) as $number) {
            Customer::create(['name' => 'Other '.$number, 'phone' => '0110000'.str_pad((string) $number, 3, '0', STR_PAD_LEFT)]);
        }

        $this->actingAs($user)->get(route('master.customers.index', ['search' => '123456789']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Master/Customers/Index')
                ->has('customers.data', 1)
                ->where('customers.data.0.name', 'Ali')
                ->etc());

        $this->actingAs($user)->get(route('master.customers.index', ['search' => 'Siti']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.phone', '0198887777')
                ->etc());
    }
}
