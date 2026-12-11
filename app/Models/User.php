<?php

namespace App\Models;

use App\Notifications\ResetPassword;
use App\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'current_tenant_id',
        'last_login_at',
        'last_login_ip',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // P3-06: admin-only fields never go to the browser by serialisation.
        'admin_notes',
        'ban_reason',
        'banned_by',
        'last_login_ip',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_super_admin' => 'boolean',
        'banned_at' => 'datetime',
        'last_login_at' => 'datetime',
    ];

    public function tenants()
    {
        return $this->belongsToMany(Tenant::class)->withPivot('role_id', 'is_active');
    }

    /**
     * Companies the user may actually work in: the membership must be active (P3-01).
     * Use this for switcher lists, shared props and every access decision.
     */
    public function activeTenants()
    {
        return $this->tenants()->wherePivot('is_active', true);
    }

    public function currentTenant()
    {
        return $this->belongsTo(Tenant::class, 'current_tenant_id');
    }

    public function isActiveMemberOf(?int $tenantId): bool
    {
        return $tenantId !== null && $this->activeTenants()->whereKey($tenantId)->exists();
    }

    /**
     * The one cache key for a user's permissions in a company (P3-02).
     * Every writer and every invalidation must go through these helpers.
     */
    public static function permissionCacheKeyFor(int $userId, int $tenantId): string
    {
        return "user:{$userId}:tenant:{$tenantId}:permissions";
    }

    public static function roleCacheKeyFor(int $userId, int $tenantId): string
    {
        return "user:{$userId}:tenant:{$tenantId}:role";
    }

    public function permissionCacheKey(?int $tenantId = null): string
    {
        return static::permissionCacheKeyFor($this->id, (int) ($tenantId ?? $this->current_tenant_id));
    }

    /**
     * Forget cached permissions and role for one company (default: the current one).
     */
    public static function forgetPermissionCacheFor(int $userId, int $tenantId): void
    {
        Cache::forget(static::permissionCacheKeyFor($userId, $tenantId));
        Cache::forget(static::roleCacheKeyFor($userId, $tenantId));
    }

    public function forgetPermissionCache(?int $tenantId = null): void
    {
        $tenantId ??= $this->current_tenant_id;

        if ($tenantId) {
            static::forgetPermissionCacheFor($this->id, (int) $tenantId);
        }
    }

    /**
     * @deprecated use forgetPermissionCache()
     */
    public function clearPermissionCache(): void
    {
        $this->forgetPermissionCache();
    }

    /**
     * Role id of the user's *active* membership in a company, or null.
     */
    protected function activeRoleIdIn(int $tenantId): ?int
    {
        $roleId = \Illuminate\Support\Facades\DB::table('tenant_user')
            ->where('user_id', $this->id)
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->value('role_id');

        return $roleId ? (int) $roleId : null;
    }

    /**
     * Permissions in a given company (cached). Inactive memberships have none.
     *
     * @return array<string>
     */
    public function permissionsInTenant(?int $tenantId): array
    {
        if (! $tenantId) {
            return [];
        }

        return Cache::remember(static::permissionCacheKeyFor($this->id, $tenantId), now()->addMinutes(30), function () use ($tenantId) {
            $roleId = $this->activeRoleIdIn($tenantId);

            if (! $roleId) {
                return [];
            }

            $role = Role::with('permissions')->find($roleId);

            return $role ? $role->permissions->pluck('slug')->values()->all() : [];
        });
    }

    /**
     * Get all permissions for current tenant context (cached)
     *
     * @return array<string>
     */
    public function getPermissions(): array
    {
        return $this->permissionsInTenant($this->current_tenant_id);
    }

    public function hasPermissionInTenant(string $permissionSlug, ?int $tenantId): bool
    {
        return $this->isSuperAdmin() || in_array($permissionSlug, $this->permissionsInTenant($tenantId), true);
    }

    /**
     * The user's role in a company (active memberships only).
     */
    public function roleInTenant(?int $tenantId): ?Role
    {
        if (! $tenantId) {
            return null;
        }

        return Cache::remember(static::roleCacheKeyFor($this->id, $tenantId), now()->addMinutes(30), function () use ($tenantId) {
            $roleId = $this->activeRoleIdIn($tenantId);

            return $roleId ? Role::find($roleId) : null;
        });
    }

    /**
     * Get user's current role in tenant
     */
    public function getCurrentRole(): ?Role
    {
        return $this->roleInTenant($this->current_tenant_id);
    }

    /**
     * Check if user has permission in current tenant context (uses cache)
     */
    public function hasPermission(string $permissionSlug): bool
    {
        return in_array($permissionSlug, $this->getPermissions(), true);
    }

    /**
     * Alias for hasPermission to work with Laravel's authorization
     */
    public function can($abilities, $arguments = []): bool
    {
        // If it's super admin, allow everything
        if ($this->isSuperAdmin()) {
            return true;
        }

        // Permission slugs ("sales.view") are checked directly; policy abilities go through the Gate.
        if (is_string($abilities) && str_contains($abilities, '.') && empty($arguments)) {
            return $this->hasPermission($abilities);
        }

        return parent::can($abilities, $arguments);
    }

    /**
     * Check if user has any of the given permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        return count(array_intersect($permissions, $this->getPermissions())) > 0;
    }

    /**
     * Check if user has all of the given permissions
     */
    public function hasAllPermissions(array $permissions): bool
    {
        return count(array_diff($permissions, $this->getPermissions())) === 0;
    }

    public function isSuperAdmin(): bool
    {
        return (bool) ($this->is_super_admin ?? false);
    }

    /**
     * Get the active subscription for this user
     */
    public function activeSubscription()
    {
        return $this->hasOne(UserSubscription::class)->active()->latest();
    }

    /**
     * Get all subscriptions for this user
     */
    public function subscriptions()
    {
        return $this->hasMany(UserSubscription::class);
    }

    /**
     * Get the latest subscription for this user
     */
    public function subscription()
    {
        return $this->hasOne(UserSubscription::class)->latestOfMany();
    }

    /**
     * Get payment transactions for this user
     */
    public function paymentTransactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Check if user is active
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Check if user is banned
     */
    public function isBanned(): bool
    {
        return $this->status === 'banned' || $this->banned_at !== null;
    }

    /**
     * Ban the user
     */
    public function ban(string $reason, ?int $bannedById = null): void
    {
        // Status and ban fields are not mass assignable (P3-06): set them explicitly.
        $this->forceFill([
            'status' => 'banned',
            'banned_at' => now(),
            'ban_reason' => $reason,
            'banned_by' => $bannedById,
        ])->save();
    }

    /**
     * Unban the user
     */
    public function unban(): void
    {
        $this->forceFill([
            'status' => 'active',
            'banned_at' => null,
            'ban_reason' => null,
            'banned_by' => null,
        ])->save();
    }

    /**
     * Disable the user
     */
    public function disable(): void
    {
        $this->forceFill(['status' => 'inactive'])->save();
    }

    /**
     * Enable the user
     */
    public function enable(): void
    {
        $this->forceFill(['status' => 'active'])->save();
    }

    /**
     * Record login activity
     */
    public function recordLogin(?string $ipAddress = null): void
    {
        $this->update([
            'last_login_at' => now(),
            'last_login_ip' => $ipAddress,
        ]);
    }

    /**
     * Send the email verification notification.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmail);
    }

    /**
     * Send the password reset notification.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPassword($token));
    }
}
