<?php

namespace Tests\Concerns;

use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserSubscription;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;

/**
 * Seeded roles/permissions and members with a given role, for access-control tests (Phase 3).
 */
trait CreatesTenantMembers
{
    protected function seedRoles(): void
    {
        $this->seed(RoleSeeder::class);
    }

    protected function memberWithRole(Tenant $tenant, string $roleSlug, array $attributes = [], bool $active = true): User
    {
        $user = User::factory()->create(array_merge(['current_tenant_id' => $tenant->id], $attributes));
        $user->tenants()->attach($tenant->id, [
            'role_id' => Role::where('slug', $roleSlug)->value('id'),
            'is_active' => $active,
        ]);

        return $user;
    }

    /**
     * An active paid subscription, so plan limits never decide an access-control test.
     */
    protected function subscribe(User $user, string $planCode = 'enterprise', array $attributes = []): UserSubscription
    {
        if (! SubscriptionPlan::where('code', $planCode)->exists()) {
            $this->seed(SubscriptionPlanSeeder::class);
        }

        return UserSubscription::create(array_merge([
            'user_id' => $user->id,
            'plan_id' => SubscriptionPlan::where('code', $planCode)->value('id'),
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ], $attributes));
    }

    protected function roleId(string $slug): int
    {
        return (int) Role::where('slug', $slug)->value('id');
    }
}
