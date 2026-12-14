<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;

class SubscriptionLimitService
{
    /**
     * Check if user can create a new company
     *
     * @return array ['allowed' => bool, 'message' => string, 'current' => int, 'limit' => int]
     */
    public function canCreateCompany(User $user): array
    {
        $subscription = $user->activeSubscription;

        if (! $subscription || ! $subscription->plan) {
            return [
                'allowed' => false,
                'message' => 'No active subscription found. Please subscribe to a plan to create companies.',
                'current' => 0,
                'limit' => 0,
            ];
        }

        $plan = $subscription->plan;
        // Only companies the user owns count: being invited into someone else's company
        // does not use up the user's own plan (same rule as fitsPlan()).
        $currentCount = $this->ownedTenantCount($user);
        $limit = $plan->max_tenants;

        if ($currentCount >= $limit) {
            return [
                'allowed' => false,
                'message' => "You have reached the maximum number of companies ({$limit}) allowed in your {$plan->name} plan. Please upgrade to create more companies.",
                'current' => $currentCount,
                'limit' => $limit,
            ];
        }

        return [
            'allowed' => true,
            'message' => 'You can create a new company.',
            'current' => $currentCount,
            'limit' => $limit,
        ];
    }

    /**
     * Check if a tenant can add a new user
     *
     * @param  User  $owner  User who owns the tenant (to check their subscription)
     * @return array ['allowed' => bool, 'message' => string, 'current' => int, 'limit' => int]
     */
    public function canAddUser(Tenant $tenant, User $owner): array
    {
        $subscription = $owner->activeSubscription;

        if (! $subscription || ! $subscription->plan) {
            return [
                'allowed' => false,
                'message' => 'No active subscription found. Please subscribe to a plan to add users.',
                'current' => 0,
                'limit' => 0,
            ];
        }

        $plan = $subscription->plan;
        $currentCount = $tenant->users()->count();
        $limit = $plan->max_users_per_tenant;

        if ($currentCount >= $limit) {
            return [
                'allowed' => false,
                'message' => "You have reached the maximum number of users ({$limit}) per company allowed in your {$plan->name} plan. Please upgrade to add more users.",
                'current' => $currentCount,
                'limit' => $limit,
            ];
        }

        return [
            'allowed' => true,
            'message' => 'You can add a new user.',
            'current' => $currentCount,
            'limit' => $limit,
        ];
    }

    /**
     * Check if a tenant can create a new invoice this month
     *
     * @param  User  $owner  User who owns the tenant (to check their subscription)
     * @return array ['allowed' => bool, 'message' => string, 'current' => int, 'limit' => int|null]
     */
    public function canCreateInvoice(Tenant $tenant, User $owner): array
    {
        $subscription = $owner->activeSubscription;

        if (! $subscription || ! $subscription->plan) {
            return [
                'allowed' => false,
                'message' => 'No active subscription found. Please subscribe to a plan to create invoices.',
                'current' => 0,
                'limit' => 0,
            ];
        }

        $plan = $subscription->plan;
        $limit = $plan->max_invoices_per_month;

        // If limit is null, it means unlimited
        if ($limit === null) {
            return [
                'allowed' => true,
                'message' => 'You have unlimited invoices.',
                'current' => 0,
                'limit' => null,
            ];
        }

        // Count invoices created this month
        $currentCount = Invoice::where('tenant_id', $tenant->id)
            ->whereYear('created_at', Carbon::now()->year)
            ->whereMonth('created_at', Carbon::now()->month)
            ->count();

        if ($currentCount >= $limit) {
            return [
                'allowed' => false,
                'message' => "You have reached the maximum number of invoices ({$limit}) per month allowed in your {$plan->name} plan. Please upgrade to create more invoices.",
                'current' => $currentCount,
                'limit' => $limit,
            ];
        }

        return [
            'allowed' => true,
            'message' => 'You can create a new invoice.',
            'current' => $currentCount,
            'limit' => $limit,
        ];
    }

    /**
     * Get the owner of a tenant (first user with owner role or first user)
     */
    public function getTenantOwner(Tenant $tenant): ?User
    {
        // Try to find user with owner role
        $ownerRole = \App\Models\Role::where('slug', 'owner')->first();

        if ($ownerRole) {
            $owner = $tenant->users()
                ->wherePivot('role_id', $ownerRole->id)
                ->first();

            if ($owner) {
                return $owner;
            }
        }

        // Fallback: return the first user
        return $tenant->users()->first();
    }

    /**
     * P3-11 / D11: a company is read-only when its owner's subscription history exists but none is
     * active (expired, cancelled or suspended and not renewed). Owners with no subscription rows at all
     * (accounts older than subscriptions) are left alone.
     */
    public function isReadOnly(Tenant $tenant): bool
    {
        $owner = $this->getTenantOwner($tenant);

        if (! $owner || $owner->isSuperAdmin()) {
            return false;
        }

        return $owner->subscriptions()->exists() && ! $owner->activeSubscription()->exists();
    }

    /**
     * G2-03 / DG-11: features for paying customers only (the WhatsApp reminder queue).
     *
     * Restricted only when we know the company is not paying: its owner has subscription history and
     * no active paid plan (price > 0). Like isReadOnly(), companies with no owner, a super-admin
     * owner, or an owner from before subscriptions existed are left alone.
     */
    public function onPaidPlan(Tenant $tenant): bool
    {
        $owner = $this->getTenantOwner($tenant);

        if (! $owner || $owner->isSuperAdmin() || ! $owner->subscriptions()->exists()) {
            return true;
        }

        $plan = $owner->activeSubscription?->plan;

        return $plan !== null && ((float) $plan->price_monthly > 0 || (float) $plan->price_yearly > 0);
    }

    /**
     * Whether everything the user owns fits within a plan's limits (used to downgrade on expiry).
     */
    public function ownedTenantCount(User $user): int
    {
        $ownerRoleId = \App\Models\Role::where('slug', 'owner')->value('id');

        return $user->tenants()->wherePivot('role_id', $ownerRoleId)->count();
    }

    public function fitsPlan(User $user, \App\Models\SubscriptionPlan $plan): bool
    {
        $ownerRoleId = \App\Models\Role::where('slug', 'owner')->value('id');
        $owned = $user->tenants()->wherePivot('role_id', $ownerRoleId)->get();

        if ($owned->count() > $plan->max_tenants) {
            return false;
        }

        foreach ($owned as $tenant) {
            if ($tenant->users()->count() > $plan->max_users_per_tenant) {
                return false;
            }
        }

        return true;
    }
}
