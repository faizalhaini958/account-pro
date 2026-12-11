<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Services\InventoryService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P4-06: operational and financial reports agree. */
class ReportConsistencyTest extends TestCase
{
    use CreatesTenantMembers;
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    public function test_stock_report_value_matches_inventory_valuation(): void
    {
        $this->seedRoles();
        $tenant = Tenant::factory()->create();
        $owner = $this->memberWithRole($tenant, 'owner');
        TenantContext::setTenant($tenant);

        // Bought 10 @ 4.00 then 5 @ 7.00; the product card still says 3.00.
        $product = Product::create(['name' => 'Gula', 'type' => 'product', 'track_inventory' => true,
            'retail_price' => 9, 'purchase_cost' => 3, 'reorder_level' => 20]);
        $inventory = app(InventoryService::class);
        $inventory->stockIn($product, 10, 4.00, 'Layer 1', 'purchase');
        $inventory->stockIn($product->fresh(), 5, 7.00, 'Layer 2', 'purchase');

        $this->actingAs($owner)->get(route('reporting.stock'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_value', fn ($v) => (float) $v === 75.0)
                ->where('summary.low_stock_count', 1));

        $this->actingAs($owner)->get(route('reports.inventory-valuation'))
            ->assertInertia(fn (Assert $page) => $page->where('report.total_value', fn ($v) => (float) $v === 75.0));
    }
}
