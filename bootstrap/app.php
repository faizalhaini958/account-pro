<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: \App\Support\TrustedProxies::all(),
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->validateCsrfTokens(except: ['checkout/callback/*', 'webhooks/chip/*']);
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\CheckTenant::class,
            \App\Http\Middleware\CheckUserStatus::class,
            \App\Http\Middleware\EnsureCompanySetup::class,
        ]);

        $middleware->alias([
            'permission' => \App\Http\Middleware\CheckPermission::class,
            'super-admin' => \App\Http\Middleware\SuperAdminMiddleware::class,
            'module' => \App\Http\Middleware\EnsureModuleEnabled::class,
            'subscription.active' => \App\Http\Middleware\EnsureSubscriptionActive::class,
        ]);

        // Company and permission checks must run before route-model binding: bindings are
        // tenant-scoped, so they need the verified company (P3-01), and a missing permission
        // should be a 403 without loading (or revealing) the record (P3-03).
        $binding = \Illuminate\Routing\Middleware\SubstituteBindings::class;
        $middleware->prependToPriorityList($binding, \App\Http\Middleware\CheckUserStatus::class);
        $middleware->prependToPriorityList($binding, \App\Http\Middleware\CheckTenant::class);
        $middleware->prependToPriorityList($binding, \App\Http\Middleware\CheckPermission::class);
        $middleware->prependToPriorityList($binding, \App\Http\Middleware\SuperAdminMiddleware::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Posting without a mapped GL account must fail loudly, not post to a wrong account.
        $exceptions->render(function (\App\Exceptions\MissingGlAccountException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });

        // Guard failures found after locking a document (P2-02, P2-06/07/08).
        $exceptions->render(function (\App\Exceptions\DocumentStateException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });
    })->create();
