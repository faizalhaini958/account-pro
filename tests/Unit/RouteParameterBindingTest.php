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
    /** Resource verbs without a controller method are dead routes, handled in P4-03. */
    private const RESOURCE_VERBS = ['index', 'create', 'store', 'show', 'edit', 'update', 'destroy'];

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

            if (! method_exists($class, $method)) {
                if (! in_array($method, self::RESOURCE_VERBS, true)) {
                    $problems[] = "{$label}: method does not exist";
                }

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
}
