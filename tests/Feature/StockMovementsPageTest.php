<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Inventory → Stock Movements: the stock card list. */
class StockMovementsPageTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private InventoryService $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);

        $this->inventory = app(InventoryService::class);
    }

    private function product(string $name, ?Tenant $tenant = null): Product
    {
        return Product::factory()->create([
            'tenant_id' => ($tenant ?? $this->tenant)->id, 'name' => $name, 'sku' => strtoupper($name), 'type' => 'product',
            'track_inventory' => true, 'current_stock' => 0, 'purchase_cost' => 0,
            'cogs_account_id' => null, 'inventory_account_id' => null,
        ]);
    }

    public function test_lists_movements_newest_first_with_a_running_balance_and_totals(): void
    {
        $widget = $this->product('Widget');
        $this->inventory->stockIn($widget, 10, 5, 'Purchase Invoice #P1');
        $this->inventory->stockOut($widget, 4, 'Sales Invoice #S1');
        $this->inventory->stockIn($widget, 2, 6, 'Purchase Invoice #P2');

        $this->get(route('inventory.movements.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Inventory/Movements/Index')
                ->has('movements.data', 3)
                ->where('movements.data.0.reference', 'Purchase Invoice #P2')
                ->where('movements.data.0.balance_after', 8)
                ->where('movements.data.1.type', 'sale')
                ->where('movements.data.1.quantity', -4)
                ->where('movements.data.1.balance_after', 6)
                ->where('movements.data.2.balance_after', 10)
                ->where('summary.entries', 3)
                ->where('summary.qty_in', 12)
                ->where('summary.qty_out', 4)
                ->where('summary.value_in', 62)
                ->where('summary.value_out', 20)
                ->etc());
    }

    public function test_filters_by_product_type_and_search_and_keeps_the_balance_unfiltered(): void
    {
        $widget = $this->product('Widget');
        $gadget = $this->product('Gadget');
        $this->inventory->stockIn($widget, 10, 5, 'Purchase Invoice #P1');
        $this->inventory->stockIn($gadget, 3, 7, 'Purchase Invoice #P2');
        $this->inventory->stockOut($widget, 4, 'Sales Invoice #S1');

        $this->get(route('inventory.movements.index', ['product_id' => $widget->id, 'type' => 'sale']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 1)
                ->where('movements.data.0.reference', 'Sales Invoice #S1')
                ->where('movements.data.0.balance_after', 6)
                ->where('filters.product_id', $widget->id)
                ->etc());

        $this->get(route('inventory.movements.index', ['search' => 'gadg']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 1)
                ->where('movements.data.0.product.name', 'Gadget')
                ->etc());

        // Unknown values are ignored instead of breaking the page.
        $this->get(route('inventory.movements.index', ['type' => 'bogus', 'from_date' => 'yesterday']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('movements.data', 3)->etc());
    }

    public function test_hides_fifo_bookkeeping_rows_and_flags_reversed_movements(): void
    {
        $widget = $this->product('Widget');
        $this->inventory->stockIn($widget, 5, 10, 'Purchase Invoice #P1');
        $sale = $this->inventory->stockOut($widget, 2, 'Sales Invoice #S1')['movement'];
        $this->inventory->reverseMovement($sale, 'Void Invoice #S1');

        StockMovement::create([
            'product_id' => $widget->id, 'type' => 'adjustment_in', 'quantity' => 0, 'unit_cost' => 10,
            'total_cost' => 0, 'balance_quantity' => 1, 'reference' => 'X (restored layer)', 'date' => now(),
        ]);

        $this->get(route('inventory.movements.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 3)
                ->where('movements.data.0.type', 'sale_return')
                ->where('movements.data.0.balance_after', 5)
                ->where('movements.data.1.reversed', true)
                ->etc());
    }

    public function test_links_a_manual_adjustment_to_its_product_and_shows_no_other_company_data(): void
    {
        $widget = $this->product('Widget');
        $this->inventory->stockIn($widget, 3, 10, 'Opening stock', 'opening_balance', $widget);

        $other = Tenant::factory()->create();
        $foreign = $this->product('Foreign', $other);
        StockMovement::create([
            'tenant_id' => $other->id, 'product_id' => $foreign->id, 'type' => 'purchase', 'quantity' => 9,
            'unit_cost' => 1, 'total_cost' => 9, 'reference' => 'Other company', 'date' => now(),
        ]);

        $this->get(route('inventory.movements.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 1)
                ->where('movements.data.0.source_url', route('inventory.products.edit', $widget->id))
                ->has('products', 1)
                ->etc());
    }
}
