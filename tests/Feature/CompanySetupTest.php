<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

class CompanySetupTest extends TestCase
{
    use CreatesTenantMembers, RefreshDatabase;

    public function test_new_company_must_add_bank_then_save_company_settings(): void
    {
        $this->seedRoles();
        $tenant = Tenant::create(['name' => 'New Company', 'slug' => 'new-company', 'setup_required' => true]);
        $user = $this->memberWithRole($tenant, 'owner');
        $this->subscribe($user);
        $this->actingAs($user);

        $bankUrl = route('accounting.bank-accounts.index');
        $settingsUrl = route('master.settings.index');
        $this->get('/dashboard')->assertRedirect($bankUrl);
        $this->get($bankUrl)->assertOk();
        $this->get($settingsUrl)->assertRedirect($bankUrl);
        $this->get(route('sales.invoices.index'))->assertRedirect($bankUrl);
        $this->post(route('master.settings.update'), ['name' => 'Skip'])->assertRedirect($bankUrl);

        $bankGl = ChartOfAccount::where('code', '1102')->firstOrFail();
        $this->post(route('accounting.bank-accounts.store'), [
            'name' => 'Operating',
            'bank_name' => 'Maybank',
            'account_number' => '1234567890',
            'chart_of_account_id' => $bankGl->id,
            'is_active' => true,
        ])->assertRedirect($bankUrl);

        $this->get('/dashboard')->assertRedirect($settingsUrl);
        $this->get($settingsUrl)->assertOk();
        $this->get(route('sales.invoices.index'))->assertRedirect($settingsUrl);
        $this->post(route('master.settings.update'), [
            'name' => 'New Company', 'sst_rate' => 6,
        ])->assertSessionHasErrors(['phone', 'address_1', 'city', 'state', 'postcode']);

        $this->post(route('master.settings.update'), [
            'name' => 'New Company', 'sst_rate' => 6,
            'phone' => '0123456789', 'address_1' => '1 Main Street',
            'city' => 'Shah Alam', 'state' => 'Selangor', 'postcode' => '40000',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($tenant->fresh()->setup_required);
        $this->get('/dashboard')->assertOk();
    }

    public function test_existing_company_does_not_enter_setup(): void
    {
        $this->seedRoles();
        $tenant = Tenant::create(['name' => 'Existing Company', 'slug' => 'existing-company']);
        $user = $this->memberWithRole($tenant, 'owner');
        $this->subscribe($user);

        $this->actingAs($user)->get('/dashboard')->assertOk();
    }
}
