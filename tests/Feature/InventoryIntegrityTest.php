<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-12 (+ COGS posting on sales invoices) */
class InventoryIntegrityTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private Product $product;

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
        $this->product = Product::factory()->create([
            'tenant_id' => $this->tenant->id, 'name' => 'Widget', 'type' => 'product', 'track_inventory' => true,
            'current_stock' => 0, 'purchase_cost' => 0, 'cogs_account_id' => null, 'inventory_account_id' => null,
        ]);
    }

    public function test_selling_posts_fifo_cogs_and_voiding_restores_the_original_layers(): void
    {
        $a = $this->inventory->stockIn($this->product, 3, 10, 'A');
        $b = $this->inventory->stockIn($this->product, 5, 12, 'B');

        $invoice = $this->sell(5);

        // FIFO: 3 × 10 + 2 × 12 = 54
        $this->assertEquals(54, $this->balance('5100'));
        $this->assertEquals(-54, $this->balance('1120'));
        $this->assertEquals(0, (float) $a->fresh()->balance_quantity);
        $this->assertEquals(3, (float) $b->fresh()->balance_quantity);

        $this->post(route('sales.invoices.void', $invoice))->assertSessionHas('success');

        $this->assertEquals(3, (float) $a->fresh()->balance_quantity);
        $this->assertEquals(5, (float) $b->fresh()->balance_quantity);
        $this->assertEquals(8, (float) $this->product->fresh()->current_stock);
        $this->assertEquals(90, $this->inventory->getValuation($this->product->fresh())['value'], 'valuation back to 3×10 + 5×12');
        $this->assertEquals(0, $this->balance('5100'), 'COGS reversed with the invoice');
    }

    public function test_a_stock_movement_can_be_reversed_only_once(): void
    {
        $in = $this->inventory->stockIn($this->product, 4, 10, 'Purchase');
        $this->inventory->reverseMovement($in, 'undo');

        $this->expectException(\App\Exceptions\DocumentStateException::class);
        $this->inventory->reverseMovement($in, 'undo again');
    }

    public function test_editing_a_product_does_not_change_its_stock(): void
    {
        $this->inventory->stockIn($this->product, 7, 10, 'Purchase');

        $this->put(route('master.products.update', $this->product), [
            'name' => 'Widget Pro', 'type' => 'product', 'retail_price' => 20, 'purchase_cost' => 10,
            'track_inventory' => true, 'current_stock' => 999,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Widget Pro', $this->product->fresh()->name);
        $this->assertEquals(7, (float) $this->product->fresh()->current_stock);
    }

    public function test_stock_adjustment_creates_a_movement_and_a_gl_entry(): void
    {
        $this->inventory->stockIn($this->product, 5, 10, 'Purchase');

        $this->post(route('master.products.adjust-stock', $this->product), ['quantity' => -2, 'reason' => 'Damaged'])
            ->assertSessionHas('success');

        $this->assertEquals(3, (float) $this->product->fresh()->current_stock);
        $this->assertEquals(20, $this->balance('5100'), 'Dr COGS 2 × 10');
        $this->assertEquals(-20, $this->balance('1120'));

        $this->post(route('master.products.adjust-stock', $this->product), ['quantity' => -50, 'reason' => 'Oops'])
            ->assertSessionHas('error');
        $this->assertEquals(3, (float) $this->product->fresh()->current_stock, 'no negative stock (D8)');
    }

    public function test_opening_stock_on_create_is_a_layer_with_a_gl_entry(): void
    {
        $this->post(route('master.products.store'), [
            'name' => 'Gadget', 'type' => 'product', 'retail_price' => 30, 'purchase_cost' => 12,
            'track_inventory' => true, 'current_stock' => 4,
        ])->assertSessionHasNoErrors();

        $gadget = Product::where('name', 'Gadget')->firstOrFail();
        $this->assertEquals(4, (float) $gadget->current_stock);
        $this->assertSame(1, StockMovement::where('product_id', $gadget->id)->where('type', 'opening_balance')->count());
        $this->assertEquals(48, $this->balance('1120'));
        $this->assertEquals(-48, $this->balance('3900'));
    }

    public function test_verify_reports_drift(): void
    {
        $this->inventory->stockIn($this->product, 5, 10, 'Purchase');
        $this->artisan('inventory:verify')->assertSuccessful();

        DB::table('products')->where('id', $this->product->id)->update(['current_stock' => 9]);

        $this->artisan('inventory:verify')->expectsOutputToContain('Widget')->assertFailed();
    }

    public function test_baseline_turns_stock_without_movements_into_an_opening_layer_once(): void
    {
        // Legacy: 6 units typed into the old product form, then 4 bought through a purchase.
        DB::table('products')->where('id', $this->product->id)->update(['current_stock' => 6, 'purchase_cost' => 10]);
        $this->inventory->stockIn($this->product->fresh(), 4, 12, 'Purchase');
        $this->assertEquals(10, (float) $this->product->fresh()->current_stock);

        $this->artisan('inventory:baseline-layers')->assertSuccessful();
        $this->assertSame(1, StockMovement::count(), 'dry run');

        $this->artisan('inventory:baseline-layers', ['--apply' => true])->assertSuccessful();

        $this->assertEquals(10, (float) $this->product->fresh()->current_stock, 'stock itself unchanged');
        $this->assertEquals(6, (float) StockMovement::where('type', 'opening_balance')->value('balance_quantity'));
        $this->assertEquals(72, $this->balance('1120'), 'only the 6 legacy units are valued, at the current average cost 12');
        $this->assertEquals(-72, $this->balance('3900'));
        $this->artisan('inventory:verify')->assertSuccessful();

        $this->artisan('inventory:baseline-layers', ['--apply' => true])->expectsOutputToContain('already matches');
    }

    private function sell(float $qty): Invoice
    {
        $invoice = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'status' => 'draft', 'subtotal' => 100, 'tax_amount' => 0, 'total' => 100]);
        $invoice->items()->create(['product_id' => $this->product->id, 'description' => 'Widget', 'quantity' => $qty, 'unit_price' => 20, 'tax_percent' => 0, 'tax_amount' => 0, 'total' => 100]);
        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');

        return $invoice;
    }

    private function balance(string $code): float
    {
        return (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.tenant_id', $this->tenant->id)
            ->where('journal_entries.status', 'posted')
            ->where('chart_of_accounts.code', $code)
            ->selectRaw("SUM(CASE WHEN journal_lines.type='debit' THEN amount ELSE -amount END) as b")
            ->value('b');
    }
}
