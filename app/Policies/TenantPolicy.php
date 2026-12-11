<?php

namespace App\Policies;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Company (tenant) settings and deletion (P3-05). Permissions are checked in *that* company,
 * not the one the user is currently working in.
 */
class TenantPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function update(User $user, Tenant $tenant): Response
    {
        if (! $user->isActiveMemberOf($tenant->id)) {
            return Response::deny(__('Anda tiada akses ke syarikat ini.'));
        }

        return $user->hasPermissionInTenant('settings.edit', $tenant->id)
            ? Response::allow()
            : Response::deny(__('Anda tiada kebenaran untuk mengubah tetapan syarikat ini.'));
    }

    public function delete(User $user, Tenant $tenant): Response
    {
        if (! $user->isActiveMemberOf($tenant->id)) {
            return Response::deny(__('Anda tiada akses ke syarikat ini.'));
        }

        return $user->roleInTenant($tenant->id)?->slug === 'owner'
            ? Response::allow()
            : Response::deny(__('Hanya Pemilik boleh memadam syarikat.'));
    }
}
