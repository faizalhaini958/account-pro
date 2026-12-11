<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-01 / P3-02 */
class TenantMembershipTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create(['name' => 'Syarikat A']);
    }

    public function test_removed_member_is_locked_out_on_the_next_request(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');

        // Warm the permission cache, as a real session would.
        $this->actingAs($clerk)->get(route('sales.invoices.index'))->assertOk();

        $this->actingAs($owner)->delete(route('master.users.destroy', $clerk->id))->assertRedirect();

        $this->assertNull($clerk->fresh()->current_tenant_id);
        $this->actingAs($clerk->fresh())->get(route('sales.invoices.index'))
            ->assertRedirect(route('companies.index'));
        $this->assertSame([], $clerk->fresh()->getPermissions());
    }

    public function test_stale_current_tenant_id_is_not_trusted(): void
    {
        $outsider = User::factory()->create(['current_tenant_id' => $this->tenant->id]);

        $this->actingAs($outsider)->get(route('sales.invoices.index'))
            ->assertRedirect(route('companies.index'));
        $this->assertNull($outsider->fresh()->current_tenant_id);
    }

    public function test_deactivated_member_is_locked_out_and_moved_to_another_company(): void
    {
        $other = Tenant::factory()->create(['name' => 'Syarikat B']);
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');
        $clerk->tenants()->attach($other->id, ['role_id' => $this->roleId('viewer'), 'is_active' => true]);

        $this->actingAs($clerk)->get(route('sales.invoices.index'))->assertOk();

        $this->actingAs($owner)->put(route('master.users.update', $clerk->id), [
            'role_id' => $this->roleId('sales_clerk'),
            'is_active' => false,
        ])->assertRedirect(route('master.users.index'));

        $response = $this->actingAs($clerk->fresh())->post(route('sales.invoices.store'), []);

        // Now working in company B as a Viewer: cannot create invoices there.
        $this->assertSame($other->id, $clerk->fresh()->current_tenant_id);
        $response->assertForbidden();
    }

    public function test_inactive_membership_has_no_permissions_and_cannot_be_switched_to(): void
    {
        $other = Tenant::factory()->create();
        $user = $this->memberWithRole($this->tenant, 'owner');
        $user->tenants()->attach($other->id, ['role_id' => $this->roleId('owner'), 'is_active' => false]);

        $this->assertSame([], $user->permissionsInTenant($other->id));
        $this->assertNull($user->roleInTenant($other->id));

        $this->actingAs($user)->post(route('tenant.switch'), ['tenant_id' => $other->id])->assertForbidden();
    }

    public function test_switcher_lists_only_active_memberships(): void
    {
        $other = Tenant::factory()->create(['name' => 'Tidak Aktif']);
        $user = $this->memberWithRole($this->tenant, 'owner');
        $user->tenants()->attach($other->id, ['role_id' => $this->roleId('owner'), 'is_active' => false]);

        $this->actingAs($user)->get(route('companies.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('auth.tenants', 1)
                ->where('auth.tenants.0.id', $this->tenant->id)
                ->has('companies', 1));
    }

    public function test_super_admin_keeps_access_without_membership(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);

        $this->actingAs($admin)->get(route('sales.invoices.index'))->assertOk();
        $this->assertSame($this->tenant->id, $admin->fresh()->current_tenant_id);
    }

    public function test_revoked_role_permission_is_denied_immediately(): void
    {
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');
        $role = Role::where('slug', 'sales_clerk')->first();

        $this->actingAs($clerk)->get(route('sales.invoices.index'))->assertOk();

        $remaining = $role->permissions()->where('slug', '!=', 'sales.view')->pluck('permissions.id')->all();
        $role->syncPermissionsWithAudit($remaining);

        $this->actingAs($clerk)->get(route('sales.invoices.index'))->assertForbidden();
    }

    public function test_granted_role_permission_applies_immediately(): void
    {
        $viewer = $this->memberWithRole($this->tenant, 'viewer');
        $role = Role::where('slug', 'viewer')->first();

        $this->assertFalse($viewer->hasPermission('sales.create'));

        $role->syncPermissionsWithAudit(
            $role->permissions()->pluck('permissions.id')->push(Permission::where('slug', 'sales.create')->value('id'))->all()
        );

        $this->assertTrue($viewer->fresh()->hasPermission('sales.create'));
    }

    public function test_role_change_by_an_admin_applies_on_the_next_request(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $accountant = $this->memberWithRole($this->tenant, 'accountant');

        $this->actingAs($accountant)->get(route('accounting.journals.index'))->assertOk();

        $this->actingAs($owner)->put(route('master.users.update', $accountant->id), [
            'role_id' => $this->roleId('viewer'),
            'is_active' => true,
        ])->assertRedirect(route('master.users.index'));

        $this->actingAs($accountant->fresh())->post(route('accounting.journals.store'), [])->assertForbidden();
    }

    public function test_one_cache_key_is_used_everywhere(): void
    {
        $user = $this->memberWithRole($this->tenant, 'viewer');
        $user->getPermissions();

        $this->assertTrue(cache()->has(User::permissionCacheKeyFor($user->id, $this->tenant->id)));

        Role::where('slug', 'viewer')->first()->clearUsersPermissionCache();

        $this->assertFalse(cache()->has(User::permissionCacheKeyFor($user->id, $this->tenant->id)));
    }

    public function test_deleting_the_last_tenant_membership_row_directly_still_locks_out(): void
    {
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');
        $this->actingAs($clerk)->get(route('sales.invoices.index'))->assertOk();

        DB::table('tenant_user')->where('user_id', $clerk->id)->delete();

        $this->actingAs($clerk)->get(route('sales.invoices.index'))->assertRedirect(route('companies.index'));
    }
}
