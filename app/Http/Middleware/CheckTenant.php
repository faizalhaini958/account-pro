<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the company (tenant) for the request — but only one the user is an *active* member of (P3-01).
 *
 * `current_tenant_id` is a preference, not a grant: when the membership was removed or deactivated
 * the user is moved to another active company, or (with none left) to the companies page.
 */
class CheckTenant
{
    /** Routes a signed-in user may use without any company. */
    protected const TENANT_FREE_ROUTES = [
        'companies.*',
        'profile.*',
        'checkout.*',
        'subscription.*',
        'tenant.switch',
        'logout',
        'verification.*',
        'password.*',
        'admin.*',
        'stop-impersonating',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $tenant = $this->resolveTenant($user);
        TenantContext::setTenant($tenant);

        if (! $tenant && $this->routeNeedsTenant($request)) {
            $message = __('Anda tiada akses ke mana-mana syarikat.');

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 403);
            }

            // Super admins work across companies from the admin area.
            $target = $user->isSuperAdmin() ? 'admin.dashboard' : 'companies.index';

            return redirect()->route($target)->with('error', $message);
        }

        return $next($request);
    }

    protected function resolveTenant(User $user): ?Tenant
    {
        $currentId = $user->current_tenant_id;

        if ($currentId) {
            // Super admins may enter any company (support); everyone else needs an active membership.
            $allowed = $user->isSuperAdmin() || $user->isActiveMemberOf($currentId);
            $tenant = $allowed ? $user->currentTenant : null;

            if ($tenant) {
                return $tenant;
            }

            // Membership gone or deactivated, or the company was deleted: drop what was cached for it.
            $user->forgetPermissionCache($currentId);
        }

        $next = $user->activeTenants()->first();

        if ((int) $currentId !== (int) $next?->id) {
            $user->forceFill(['current_tenant_id' => $next?->id])->saveQuietly();
            $user->setRelation('currentTenant', $next);
        }

        return $next;
    }

    protected function routeNeedsTenant(Request $request): bool
    {
        $route = $request->route();

        if (! $route || ! in_array('auth', $route->gatherMiddleware(), true)) {
            return false;
        }

        return ! $request->routeIs(...self::TENANT_FREE_ROUTES);
    }
}
