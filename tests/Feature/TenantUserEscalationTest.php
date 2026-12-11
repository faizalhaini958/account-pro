<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Notifications\AddedToCompanyNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-04 (and P3-10 step 3: adding existing accounts) */
class TenantUserEscalationTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create();
        Notification::fake();
    }

    /**
     * actor role × target role × requested role → allowed?
     */
    public static function updateMatrix(): array
    {
        return [
            'owner promotes viewer to admin' => ['owner', 'viewer', 'admin', true],
            'owner makes accountant an owner' => ['owner', 'accountant', 'owner', false],
            'admin promotes viewer to accountant' => ['admin', 'viewer', 'accountant', true],
            'admin promotes viewer to admin' => ['admin', 'viewer', 'admin', false],
            'admin promotes viewer to owner' => ['admin', 'viewer', 'owner', false],
            'admin demotes owner' => ['admin', 'owner', 'viewer', false],
            'admin demotes another admin' => ['admin', 'admin', 'viewer', false],
            'owner demotes admin' => ['owner', 'admin', 'viewer', true],
            'accountant with users.edit promotes clerk' => ['accountant', 'sales_clerk', 'accountant', false],
        ];
    }

    #[DataProvider('updateMatrix')]
    public function test_role_change_matrix(string $actorRole, string $targetRole, string $requested, bool $allowed): void
    {
        $actor = $this->memberWithRole($this->tenant, $actorRole);
        // Second owner so "keep one active owner" never decides these cases.
        $this->memberWithRole($this->tenant, 'owner');
        $target = $this->memberWithRole($this->tenant, $targetRole);

        // Give the accountant users.* so the rank rule, not the missing permission, is what is tested.
        if ($actorRole === 'accountant') {
            $this->grant('accountant', ['users.view', 'users.edit']);
        }

        $response = $this->actingAs($actor)->put(route('master.users.update', $target->id), [
            'role_id' => $this->roleId($requested),
            'is_active' => true,
        ]);

        if ($allowed) {
            $response->assertRedirect(route('master.users.index'));
            $this->assertSame($this->roleId($requested), $this->pivotRoleId($target));
        } else {
            $response->assertForbidden();
            $this->assertSame($this->roleId($targetRole), $this->pivotRoleId($target));
        }
    }

    public function test_nobody_can_change_their_own_role_or_deactivate_themselves(): void
    {
        $admin = $this->memberWithRole($this->tenant, 'admin');

        $this->actingAs($admin)->put(route('master.users.update', $admin->id), [
            'role_id' => $this->roleId('owner'),
            'is_active' => true,
        ])->assertForbidden();

        $this->actingAs($admin)->put(route('master.users.update', $admin->id), [
            'role_id' => $this->roleId('admin'),
            'is_active' => false,
        ])->assertForbidden();

        $this->actingAs($admin)->delete(route('master.users.destroy', $admin->id))->assertForbidden();
    }

    public function test_admin_cannot_remove_the_owner(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $admin = $this->memberWithRole($this->tenant, 'admin');

        $this->actingAs($admin)->delete(route('master.users.destroy', $owner->id))->assertForbidden();
        $this->assertTrue($this->tenant->users()->whereKey($owner->id)->exists());
    }

    public function test_the_last_active_owner_cannot_be_demoted_even_by_a_super_admin(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $super = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);

        $this->actingAs($super)->put(route('master.users.update', $owner->id), [
            'role_id' => $this->roleId('viewer'),
            'is_active' => true,
        ])->assertSessionHasErrors('role_id');

        $this->actingAs($super)->delete(route('master.users.destroy', $owner->id))->assertSessionHasErrors('role_id');

        $this->assertSame($this->roleId('owner'), $this->pivotRoleId($owner));
    }

    public function test_store_cannot_add_a_user_at_or_above_own_rank(): void
    {
        $this->subscribe($this->memberWithRole($this->tenant, 'owner'));
        $admin = $this->memberWithRole($this->tenant, 'admin');

        foreach (['owner', 'admin'] as $role) {
            $this->actingAs($admin)->post(route('master.users.store'), [
                'name' => 'X', 'email' => "{$role}@example.test", 'role_id' => $this->roleId($role),
            ])->assertForbidden();
        }

        $this->actingAs($admin)->post(route('master.users.store'), [
            'name' => 'Akauntan', 'email' => 'acc@example.test', 'role_id' => $this->roleId('accountant'),
        ])->assertRedirect(route('master.users.index'));

        $this->assertDatabaseHas('users', ['email' => 'acc@example.test']);
    }

    public function test_owner_can_add_an_admin_and_the_new_user_gets_a_set_password_link(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($owner);

        $this->actingAs($owner)->post(route('master.users.store'), [
            'name' => 'Pentadbir', 'email' => 'NEW.Admin@Example.test', 'role_id' => $this->roleId('admin'),
        ])->assertRedirect(route('master.users.index'));

        $new = User::where('email', 'new.admin@example.test')->firstOrFail();
        $this->assertSame($this->roleId('admin'), $this->pivotRoleId($new));
        Notification::assertSentTo($new, AddedToCompanyNotification::class, fn ($n) => $n->setPasswordUrl !== null);
    }

    public function test_existing_unverified_account_is_not_attached(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($owner);
        $stranger = User::factory()->unverified()->create(['email' => 'stranger@example.test']);

        $this->actingAs($owner)->post(route('master.users.store'), [
            'name' => 'Stranger', 'email' => 'stranger@example.test', 'role_id' => $this->roleId('viewer'),
        ])->assertSessionHasErrors('email');

        $this->assertFalse($this->tenant->users()->whereKey($stranger->id)->exists());
    }

    public function test_existing_verified_account_is_attached_and_notified(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($owner);
        $existing = User::factory()->create(['email' => 'existing@example.test']);

        $this->actingAs($owner)->post(route('master.users.store'), [
            'name' => 'Existing', 'email' => 'existing@example.test', 'role_id' => $this->roleId('viewer'),
        ])->assertRedirect(route('master.users.index'));

        $this->assertSame($this->roleId('viewer'), $this->pivotRoleId($existing));
        Notification::assertSentTo($existing, AddedToCompanyNotification::class, fn ($n) => $n->setPasswordUrl === null);
    }

    public function test_cannot_edit_a_user_of_another_company(): void
    {
        $owner = $this->memberWithRole($this->tenant, 'owner');
        $elsewhere = Tenant::factory()->create();
        $foreign = $this->memberWithRole($elsewhere, 'viewer');

        $this->actingAs($owner)->put(route('master.users.update', $foreign->id), [
            'role_id' => $this->roleId('accountant'),
            'is_active' => true,
        ])->assertNotFound();
    }

    private function pivotRoleId(User $user): ?int
    {
        $id = DB::table('tenant_user')->where('tenant_id', $this->tenant->id)->where('user_id', $user->id)->value('role_id');

        return $id === null ? null : (int) $id;
    }

    private function grant(string $roleSlug, array $permissionSlugs): void
    {
        $role = \App\Models\Role::where('slug', $roleSlug)->first();
        $role->permissions()->syncWithoutDetaching(\App\Models\Permission::whereIn('slug', $permissionSlugs)->pluck('id'));
        $role->clearUsersPermissionCache();
    }
}
