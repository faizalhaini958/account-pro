<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                // P3-06: only what the UI needs; admin notes, ban details and login IPs stay server-side.
                'user' => $user?->only(['id', 'name', 'email', 'avatar_url', 'current_tenant_id', 'email_verified_at']),
                // Whitelist: the full model would expose credentials and settings to every member.
                'current_tenant' => $user?->currentTenant?->only(['id', 'name', 'slug', 'logo_url']),
                'tenants' => $user ? $user->activeTenants()->select('tenants.id', 'tenants.name')->get() : [],
                'role' => $user ? $user->getCurrentRole()?->only(['id', 'name', 'slug']) : null,
                'permissions' => $user ? $user->getPermissions() : [],
                'is_super_admin' => $user ? $user->isSuperAdmin() : false,
                'subscription' => $user?->subscription?->only([
                    'id', 'plan_id', 'status', 'billing_cycle', 'starts_at', 'ends_at', 'trial_ends_at', 'cancelled_at',
                ]),
                // Lets the company switcher suggest an upgrade before showing the create form.
                'company_limit' => fn () => $user
                    ? \Illuminate\Support\Arr::only(
                        app(\App\Services\SubscriptionLimitService::class)->canCreateCompany($user),
                        ['allowed', 'message', 'current', 'limit'],
                    )
                    : null,
                'read_only' => $user && ! $user->isSuperAdmin() && \App\Services\TenantContext::getTenant()
                    ? app(\App\Services\SubscriptionLimitService::class)->isReadOnly(\App\Services\TenantContext::getTenant())
                    : false,
                'company_setup_step' => $user
                    ? app(\App\Services\CompanySetup::class)->step(\App\Services\TenantContext::getTenant())
                    : null,
            ],
            'features' => [
                'einvoice_submission' => (bool) config('features.einvoice_submission'),
                'online_payments' => (bool) config('features.online_payments'),
            ],
            // Site-wide module switches (Admin > Modules); the menus hide what is off.
            'modules' => fn () => \App\Support\Modules::states(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
        ];
    }
}
