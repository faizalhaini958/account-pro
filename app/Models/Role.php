<?php

namespace App\Models;

use App\Observers\RoleObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[ObservedBy([RoleObserver::class])]
class Role extends Model
{
    protected $guarded = ['id'];

    /**
     * Seniority used for user management (P3-04): you may only manage users, and assign roles,
     * strictly below your own rank. Unknown roles rank lowest.
     */
    public const RANKS = [
        'owner' => 100,
        'admin' => 90,
        'accountant' => 50,
        'sales_clerk' => 30,
        'purchase_clerk' => 30,
        'viewer' => 10,
    ];

    public static function rankOf(?string $slug): int
    {
        return $slug === null ? 0 : (self::RANKS[$slug] ?? 0);
    }

    public function rank(): int
    {
        return self::rankOf($this->slug);
    }

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permission');
    }

    /**
     * Sync permissions with audit logging
     */
    public function syncPermissionsWithAudit(array $permissionIds): array
    {
        $oldPermissionIds = $this->permissions()->pluck('permissions.id')->toArray();

        $changes = $this->permissions()->sync($permissionIds);

        // Get permission names for logging
        $addedNames = Permission::whereIn('id', $changes['attached'])->pluck('name')->toArray();
        $removedNames = Permission::whereIn('id', $changes['detached'])->pluck('name')->toArray();

        if (! empty($addedNames) || ! empty($removedNames)) {
            RoleObserver::logPermissionSync($this, $addedNames, $removedNames);

            // Clear permission cache for all users with this role
            $this->clearUsersPermissionCache();
        }

        return $changes;
    }

    /**
     * Clear permission cache for all users with this role
     */
    public function clearUsersPermissionCache(): void
    {
        // Same key as User::getPermissions() (P3-02); the old "user_permissions_*" key was never read.
        \DB::table('tenant_user')
            ->where('role_id', $this->id)
            ->get(['user_id', 'tenant_id'])
            ->each(fn ($row) => User::forgetPermissionCacheFor((int) $row->user_id, (int) $row->tenant_id));
    }
}
