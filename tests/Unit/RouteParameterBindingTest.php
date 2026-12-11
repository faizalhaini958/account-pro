<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/**
 * P1-06: catches route/controller mismatches that make Laravel inject an empty
 * model (parameter named differently from the route segment) or 500 at runtime
 * (action method missing).
 */
class RouteParameterBindingTest extends TestCase
{
    public function test_every_controller_action_exists_and_model_parameters_match_route_parameters(): void
    {
        $problems = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();
            if (! str_contains($action, '@') || ! str_starts_with($action, 'App\\')) {
                continue;
            }

            [$class, $method] = explode('@', $action);
            $label = implode('|', $route->methods()).' '.$route->uri()." → {$action}";

            // P4-03: no exemption any more; resources declare only the actions that exist.
            if (! method_exists($class, $method)) {
                $problems[] = "{$label}: method does not exist";

                continue;
            }

            $routeParams = $route->parameterNames();

            foreach ((new ReflectionMethod($class, $method))->getParameters() as $param) {
                $type = $param->getType();
                if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }
                if (! is_subclass_of($type->getName(), Model::class)) {
                    continue;
                }
                // Laravel also matches $deliveryOrder to {delivery_order}.
                $name = $param->getName();
                if (! in_array($name, $routeParams, true) && ! in_array(Str::snake($name), $routeParams, true)) {
                    $problems[] = "{$label}: \${$param->getName()} has no matching route parameter (route has: "
                        .(implode(', ', $routeParams) ?: 'none').')';
                }
            }
        }

        $this->assertSame([], $problems, "Route binding problems:\n".implode("\n", $problems));
    }

    /**
     * P4-03: every Inertia page a controller (or route closure) renders must exist, so no route
     * answers with a blank page or a Vite manifest 500.
     */
    public function test_every_rendered_inertia_page_exists(): void
    {
        $missing = [];
        $files = array_merge(
            glob(app_path('Http/Controllers/*.php')),
            glob(app_path('Http/Controllers/*/*.php')),
            [base_path('routes/web.php')],
        );

        foreach ($files as $file) {
            preg_match_all("/(?:Inertia::render|inertia)\\(\\s*'([^']+)'/", file_get_contents($file), $matches);

            foreach ($matches[1] as $page) {
                if (! file_exists(resource_path("js/Pages/{$page}.tsx")) && ! file_exists(resource_path("js/Pages/{$page}.jsx"))) {
                    $missing[] = basename($file).": {$page}";
                }
            }
        }

        $this->assertSame([], $missing, "Rendered pages that do not exist:\n".implode("\n", $missing));
    }
}
