<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

class ModuleSettingsTest extends TestCase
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
        $this->subscribe($this->owner);
        TenantContext::setTenant($this->tenant);
    }

    /** Index page of each module, to check it opens or is blocked. */
    private const PAGES = [
        'credit_notes' => 'sales.credit-notes.index',
        'bills' => 'purchase.invoices.index',
        'payments' => 'purchase.payments.index',
        'assets' => 'assets.index',
        'einvoice' => 'einvoice.index',
        'whatsapp_reminders' => 'sales.reminders.index',
    ];

    public function test_modules_with_disabled_defaults_start_off(): void
    {
        // DG-10: Letters of Demand stay off until a lawyer has reviewed the wording.
        $expected = array_fill_keys(array_keys(Modules::ALL), true);
        $expected['demand_letters'] = false;
        $expected['whatsapp_reminders'] = false;
        $this->assertSame($expected, Modules::states());
        $this->assertFalse(Modules::enabled('demand_letters'));
        $this->assertFalse(Modules::enabled('whatsapp_reminders'));

        Modules::save(['whatsapp_reminders' => true]);

        foreach (self::PAGES as $route) {
            $this->actingAs($this->owner)->get(route($route))->assertOk();
        }
    }

    public function test_a_module_that_is_off_is_blocked_and_the_others_still_open(): void
    {
        foreach (self::PAGES as $module => $route) {
            Modules::save(array_fill_keys(array_keys(Modules::ALL), true));
            Modules::save([$module => false]);

            $this->actingAs($this->owner)->get(route($route))
                ->assertRedirect(route('dashboard'))
                ->assertSessionHas('error');

            foreach (self::PAGES as $other => $otherRoute) {
                if ($other !== $module) {
                    $this->actingAs($this->owner)->get(route($otherRoute))->assertOk();
                }
            }
        }
    }

    public function test_writes_to_a_module_that_is_off_are_forbidden(): void
    {
        Modules::save(['credit_notes' => false, 'payments' => false]);

        $this->actingAs($this->owner)->post(route('sales.credit-notes.store'), [])->assertForbidden();
        $this->actingAs($this->owner)->post(route('purchase.payments.store'), [])->assertForbidden();
    }

    public function test_pages_receive_the_module_states(): void
    {
        Modules::save(['assets' => false]);

        $this->actingAs($this->owner)->get(route('sales.invoices.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('modules.assets', false)
                ->where('modules.bills', true));
    }

    public function test_super_admin_can_view_and_save_module_settings(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);

        $this->actingAs($admin)->get(route('admin.settings.modules'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Settings/Modules')
                ->has('modules', count(Modules::ALL)));

        $this->actingAs($admin)->post(route('admin.settings.modules.update'), [
            'modules' => ['credit_notes' => true, 'bills' => true, 'payments' => true, 'assets' => false, 'einvoice' => false, 'demand_letters' => true, 'online_payments' => true, 'whatsapp_reminders' => false],
        ])->assertSessionHas('success')->assertSessionHasNoErrors();

        $this->assertFalse(Modules::enabled('assets'));
        $this->assertFalse(Modules::enabled('einvoice'));
        $this->assertTrue(Modules::enabled('bills'));
        $this->assertFalse(Modules::enabled('whatsapp_reminders'));
    }

    public function test_save_requires_every_module(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)->post(route('admin.settings.modules.update'), ['modules' => ['assets' => false]])
            ->assertSessionHasErrors('modules.bills');

        $this->assertTrue(Modules::enabled('assets'));
    }

    public function test_only_a_super_admin_can_change_modules(): void
    {
        $this->actingAs($this->owner)->get(route('admin.settings.modules'))->assertForbidden();
        $this->actingAs($this->owner)->post(route('admin.settings.modules.update'), [
            'modules' => array_fill_keys(array_keys(Modules::ALL), false),
        ])->assertForbidden();

        $this->assertTrue(Modules::enabled('assets'));
    }
}
