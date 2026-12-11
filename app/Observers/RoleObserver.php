<?php

namespace App\Observers;

use App\Models\Role;
use App\Models\AuditLog;
use App\Services\TenantContext;

class RoleObserver
{
    /**
     * Handle the Role "created" event.
     */
    public function created(Role $role): void
    {
        $this->logAudit('created', $role, null, $role->toArray());
    }

    /**
     * Handle the Role "updated" event.
     */
    public function updated(Role $role): void
    {
        $oldValues = $role->getOriginal();
        $newValues = $role->getChanges();

        // Don't log if only timestamps changed
        $significantChanges = array_diff_key($newValues, ['updated_at' => true, 'created_at' => true]);
        if (empty($significantChanges)) {
            return;
        }

        $this->logAudit('updated', $role, $oldValues, $newValues);
        $role->clearUsersPermissionCache();
    }

    /**
     * Handle the Role "deleted" event.
     */
    public function deleting(Role $role): void
    {
        // Pivot rows lose role_id on delete; forget the cached permissions while we can still find them.
        $role->clearUsersPermissionCache();
    }

    public function deleted(Role $role): void
    {
        $this->logAudit('deleted', $role, $role->toArray(), null);
    }

    /**
     * Handle permission sync (when permissions are attached/detached)
     */
    public static function logPermissionSync(Role $role, array $oldPermissions, array $newPermissions): void
    {
        if ($oldPermissions === $newPermissions) {
            return;
        }

        $tenantId = TenantContext::getId();
        if ($tenantId === null) {
            return;
        }

        AuditLog::create([
            'tenant_id' => $tenantId,
            'user_id' => auth()->id(),
            'model_type' => Role::class,
            'model_id' => $role->id,
            'action' => 'permissions_synced',
            'old_values' => ['permissions' => $oldPermissions],
            'new_values' => ['permissions' => $newPermissions],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    /**
     * Log audit entry
     */
    protected function logAudit(string $event, Role $role, ?array $oldValues, ?array $newValues): void
    {
        $tenantId = TenantContext::getId();
        if ($tenantId === null) {
            return;
        }

        AuditLog::create([
            'tenant_id' => $tenantId,
            'user_id' => auth()->id(),
            'model_type' => Role::class,
            'model_id' => $role->id,
            'action' => $event,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
