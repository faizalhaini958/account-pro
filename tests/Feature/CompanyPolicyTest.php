<?php

namespace Tests\Feature;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-05 */
class CompanyPolicyTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    private Tenant $spare;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Runcit Ali', 'sst_rate' => 6]);
        $this->spare = Tenant::factory()->create(['name' => 'Kedai Kedua']);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge(['name' => 'Kedai Runcit Ali', 'sst_enabled' => true, 'sst_rate' => 10], $overrides);
    }

    public function test_viewer_cannot_edit_or_update_company_settings(): void
    {
        $viewer = $this->memberWithRole($this->tenant, 'viewer');

        $this->actingAs($viewer)->get(route('companies.edit', $this->tenant))->assertForbidden();
        $this->actingAs($viewer)->patch(route('companies.update', $this->tenant), $this->payload())->assertForbidden();

        $this->assertEquals(6, (float) $this->tenant->fresh()->sst_rate);
    }

    public function test_accountant_without_settings_edit_cannot_update(): void
    {
        $accountant = $this->memberWithRole($this->tenant, 'accountant');

        $this->actingAs($accountant)->patch(route('companies.update', $this->tenant), $this->payload())->assertForbidden();
    }

    public function test_admin_with_settings_edit_can_update(): void
    {
        $admin = $this->memberWithRole($this->tenant, 'admin');

        $this->actingAs($admin)->get(route('companies.edit', $this->tenant))->assertOk();
        $this->actingAs($admin)->patch(route('companies.update', $this->tenant), $this->payload())
            ->assertRedirect(route('companies.index'));

        $this->assertEquals(10, (float) $this->tenant->fresh()->sst_rate);
    }

    public function test_permission_is_checked_in_the_target_company_not_the_current_one(): void
    {
        // Owner of company A, Viewer of company B, currently working in A.
        $user = $this->memberWithRole($this->tenant, 'owner');
        $user->tenants()->attach($this->spare->id, ['role_id' => $this->roleId('viewer'), 'is_active' => true]);

        $this->actingAs($user)->patch(route('companies.update', $this->spare), $this->payload(['name' => 'Kedai Kedua']))
            ->assertForbidden();
    }

    public function test_only_the_owner_can_delete_and_must_type_the_name(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $owner->tenants()->attach($this->spare->id, ['role_id' => $this->roleId('owner'), 'is_active' => true]);
        $owner->forceFill(['current_tenant_id' => $this->spare->id])->save();

        $admin = $this->memberWithRole($this->tenant, 'admin');
        $admin->tenants()->attach($this->spare->id, ['role_id' => $this->roleId('admin'), 'is_active' => true]);
        $admin->forceFill(['current_tenant_id' => $this->spare->id])->save();

        $this->actingAs($admin)->delete(route('companies.destroy', $this->tenant), ['confirm_name' => 'Kedai Runcit Ali'])
            ->assertForbidden();

        $this->actingAs($owner)->delete(route('companies.destroy', $this->tenant), ['confirm_name' => 'salah'])
            ->assertSessionHasErrors('confirm_name');
        $this->assertNotSoftDeleted($this->tenant);

        $this->actingAs($owner)->delete(route('companies.destroy', $this->tenant), ['confirm_name' => 'Kedai Runcit Ali'])
            ->assertRedirect(route('companies.index'));
        $this->assertSoftDeleted($this->tenant);
    }

    public function test_non_member_cannot_touch_the_company(): void
    {
        $outsider = $this->memberWithRole($this->spare, 'owner');

        $this->actingAs($outsider)->get(route('companies.edit', $this->tenant))->assertForbidden();
        $this->actingAs($outsider)->delete(route('companies.destroy', $this->tenant), ['confirm_name' => 'Kedai Runcit Ali'])
            ->assertForbidden();
    }
}
