<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-03 */
class PermissionMatrixTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    /**
     * Write routes a Viewer may legitimately call (their own account, billing, switching company,
     * creating their own company) — or that would destroy the test user.
     */
    private const ALLOWED_FOR_VIEWER = [
        'logout',
        'profile.update',
        'profile.destroy',
        'password.update',
        'password.confirm',
        'password.confirm.store',
        'verification.send',
        'subscription.cancel',
        'tenant.switch',
        'checkout.store',
        'companies.store',
        'stop-impersonating',
    ];

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create();
    }

    public function test_viewer_gets_403_on_every_write_route_in_the_app(): void
    {
        $viewer = $this->memberWithRole($this->tenant, 'viewer');
        $checked = [];
        $failures = [];

        foreach ($this->writeRoutes() as [$route, $method]) {
            $name = $route->getName() ?? $route->uri();

            if (in_array($name, self::ALLOWED_FOR_VIEWER, true)) {
                continue;
            }

            TenantContext::clear();
            $status = $this->actingAs($viewer)->call($method, $this->urlFor($route))->getStatusCode();
            $checked[] = $name;

            if ($status !== 403) {
                $failures[] = "{$method} {$name} → {$status}";
            }
        }

        $this->assertGreaterThan(80, count($checked), 'the route walk found too few routes');
        $this->assertSame([], $failures, "Viewer reached write routes:\n".implode("\n", $failures));
    }

    public function test_every_tenant_write_route_declares_a_permission_or_a_policy(): void
    {
        // Routes whose controller authorizes with a policy (company) rather than route middleware.
        $policyGuarded = ['companies.update', 'companies.destroy', 'inventory.products.store', 'master.products.store'];
        $missing = [];

        foreach ($this->writeRoutes() as [$route, $method]) {
            $name = $route->getName() ?? $route->uri();

            if (in_array($name, self::ALLOWED_FOR_VIEWER, true) || in_array($name, $policyGuarded, true)
                || Str::startsWith($name, 'admin.')) {
                continue;
            }

            $hasPermission = collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && Str::startsWith($m, 'permission:')
                && ! Str::endsWith($m, '.view'));

            if (! $hasPermission) {
                $missing[] = "{$method} {$name}";
            }
        }

        $this->assertSame([], $missing, "Write routes guarded only by a .view permission (or none):\n".implode("\n", $missing));
    }

    public function test_sales_clerk_may_quick_create_only_non_stock_items(): void
    {
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');

        $this->actingAs($clerk)->postJson(route('master.products.store'), [
            'name' => 'Servis Pasang', 'type' => 'product', 'retail_price' => 50, 'purchase_cost' => 10,
            'track_inventory' => true, 'current_stock' => 25,
        ])->assertOk();

        TenantContext::setTenant($this->tenant);
        $product = Product::where('name', 'Servis Pasang')->firstOrFail();
        $this->assertFalse((bool) $product->track_inventory);
        $this->assertEquals(0, (float) $product->current_stock);
        $this->assertDatabaseMissing('journal_entries', ['tenant_id' => $this->tenant->id]);
    }

    public function test_sales_clerk_cannot_edit_or_delete_products(): void
    {
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');
        TenantContext::setTenant($this->tenant);
        $product = Product::create(['name' => 'Kopi', 'type' => 'product', 'retail_price' => 5, 'purchase_cost' => 2]);
        TenantContext::clear();

        $this->actingAs($clerk)->put(route('master.products.update', $product), ['name' => 'X'])->assertForbidden();
        $this->actingAs($clerk)->delete(route('master.products.destroy', $product))->assertForbidden();
        $this->actingAs($clerk)->post(route('master.products.adjust-stock', $product), [])->assertForbidden();
    }

    public function test_viewer_cannot_quick_create_products(): void
    {
        $viewer = $this->memberWithRole($this->tenant, 'viewer');

        $this->actingAs($viewer)->postJson(route('master.products.store'), [
            'name' => 'X', 'type' => 'service', 'retail_price' => 1, 'purchase_cost' => 0,
        ])->assertForbidden();
    }

    public function test_accountant_can_post_but_sales_clerk_cannot(): void
    {
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');

        // Route-level: the clerk is stopped before the invoice is even loaded.
        $this->actingAs($clerk)->post(route('sales.invoices.post', 999999))->assertForbidden();
        $this->actingAs($clerk)->post(route('einvoice.submit', 999999))->assertForbidden();

        $accountant = $this->memberWithRole($this->tenant, 'accountant');
        $this->actingAs($accountant)->post(route('sales.invoices.post', 999999))->assertNotFound();
    }

    /**
     * @return iterable<array{0: RoutingRoute, 1: string}>
     */
    private function writeRoutes(): iterable
    {
        foreach (Route::getRoutes() as $route) {
            // Route::redirect() routes answer every verb with a redirect and touch nothing.
            if (! in_array('auth', $route->gatherMiddleware(), true)
                || $route->getActionName() === '\\Illuminate\\Routing\\RedirectController') {
                continue;
            }

            foreach (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                yield [$route, $method];
            }
        }
    }

    private function urlFor(RoutingRoute $route): string
    {
        $uri = preg_replace_callback('/\{(\w+)\??\}/', function ($m) {
            return $m[1] === 'company' ? (string) $this->tenant->id : '999999';
        }, $route->uri());

        return '/'.ltrim($uri, '/');
    }
}
