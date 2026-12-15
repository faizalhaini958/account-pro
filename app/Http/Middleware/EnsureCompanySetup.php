<?php

namespace App\Http\Middleware;

use App\Services\CompanySetup;
use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanySetup
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user() || ! $request->route() || ! in_array('auth', $request->route()->gatherMiddleware(), true)) {
            return $next($request);
        }

        // Email verification takes precedence; setup starts after the user can enter the app.
        if (config('features.require_email_verification') && ! $request->user()->hasVerifiedEmail()) {
            return $next($request);
        }

        $step = app(CompanySetup::class)->step(TenantContext::getTenant());
        if (! $step) {
            return $next($request);
        }

        // Keep account access, company switching and subscription recovery available.
        if ($request->routeIs('logout', 'profile.*', 'verification.*', 'checkout.*', 'subscription.*', 'tenant.switch', 'admin.*', 'stop-impersonating')) {
            return $next($request);
        }

        $allowed = $step === 'bank'
            ? $request->routeIs('accounting.bank-accounts.index', 'accounting.bank-accounts.store')
            : $request->routeIs('master.settings.index', 'master.settings.update');

        if ($allowed) {
            return $next($request);
        }

        $target = $step === 'bank' ? 'accounting.bank-accounts.index' : 'master.settings.index';
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Complete company setup before using this feature.'], 403);
        }

        return redirect()->route($target);
    }
}
