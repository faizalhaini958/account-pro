<?php

namespace App\Http\Middleware;

use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage: ->middleware('module:assets'). Blocks the route when the super admin has turned the
 * module off. Page visits go back to the dashboard with a message; anything else gets a 403.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        if (Modules::enabled($module)) {
            return $next($request);
        }

        $message = Modules::ALL[$module]['label'].' is turned off for this site.';

        if ($request->isMethod('GET') && ! $request->expectsJson()) {
            return redirect()->route('dashboard')->with('error', $message);
        }

        abort(403, $message);
    }
}
