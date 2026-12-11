<?php

namespace App\Policies;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;

/**
 * User management inside one company (P3-04). Blocks role escalation:
 *  - you may only assign roles ranked strictly below your own (Owner may assign Admin, never Owner);
 *  - you may only change or remove users ranked strictly below you, and never yourself.
 *
 * Registered as gate abilities `tenant-users.assign-role` and `tenant-users.manage`.
 * Super admins pass through Gate::before. Keeping at least one active Owner is enforced by
 * TenantUserController because it applies to super admins too.
 */
class TenantUserPolicy
{
    public static function actorRank(User $actor, Tenant $tenant): int
    {
        if ($actor->isSuperAdmin()) {
            return PHP_INT_MAX;
        }

        return $actor->roleInTenant($tenant->id)?->rank() ?? 0;
    }

    public function assignRole(User $actor, Tenant $tenant, Role $role): Response
    {
        return $role->rank() < self::actorRank($actor, $tenant)
            ? Response::allow()
            : Response::deny(__('Anda tidak boleh memberikan peranan yang setaraf atau lebih tinggi daripada peranan anda.'));
    }

    public function manage(User $actor, Tenant $tenant, User $target): Response
    {
        if ($actor->is($target)) {
            return Response::deny(__('Anda tidak boleh menukar peranan atau status akaun anda sendiri.'));
        }

        if ($target->isSuperAdmin()) {
            return Response::deny(__('Anda tidak boleh mengubah Pentadbir Super.'));
        }

        // Read the pivot directly: an inactive member still has a role that ranks them.
        $targetRoleId = DB::table('tenant_user')
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $target->id)
            ->value('role_id');
        $targetRank = $targetRoleId ? (Role::find($targetRoleId)?->rank() ?? 0) : 0;

        return $targetRank < self::actorRank($actor, $tenant)
            ? Response::allow()
            : Response::deny(__('Anda tidak boleh mengubah pengguna yang setaraf atau lebih tinggi daripada anda.'));
    }

    /**
     * Roles the actor may hand out in this company (for the forms).
     */
    public static function assignableRoles(User $actor, Tenant $tenant)
    {
        $rank = self::actorRank($actor, $tenant);

        return Role::orderBy('id')->get()->filter(fn (Role $role) => $role->rank() < $rank)->values();
    }
}
