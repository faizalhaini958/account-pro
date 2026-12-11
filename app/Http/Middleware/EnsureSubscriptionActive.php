<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionLimitService;
use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only mode for a company whose owner's subscription has run out (P3-11, D11).
 *
 * Reads (GET/HEAD, including exports and PDFs) keep working; writes are refused with a pointer to
 * the billing page. Billing, profile and the steps that bring usage back within limits stay open.
 * Super admins are never blocked.
 */
class EnsureSubscriptionActive
{
    /** Writes allowed while read-only. */
    protected const ALWAYS_ALLOWED = [
        'checkout.*',
        'subscription.*',
        'profile.*',
        'tenant.switch',
        'logout',
        'stop-impersonating',
        'admin.*',
        'verification.*',
        'password.*',
        // Reducing usage so the account fits a smaller plan.
        'companies.store',
        'companies.destroy',
        'master.users.destroy',
    ];

    public function __construct(protected SubscriptionLimitService $limits)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = TenantContext::getTenant();

        if (!$user || !$tenant || $user->isSuperAdmin() || $request->isMethodSafe()) {
            return $next($request);
        }

        if ($request->routeIs(...self::ALWAYS_ALLOWED) || !$this->limits->isReadOnly($tenant)) {
            return $next($request);
        }

        $message = __('Langganan syarikat ini telah tamat. Anda masih boleh melihat dan mengeksport data, tetapi perlu memperbaharui langganan untuk membuat perubahan.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 402);
        }

        return redirect()->route('checkout.index')->with('warning', $message);
    }
}
