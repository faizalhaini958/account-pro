<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Http\Controllers\Master\ProductController;
use App\Services\InventoryService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ServiceProductInventoryTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $this->withoutMiddleware();
        $this->actingAs(\App\Models\User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]));
    }

    public function test_service_inventory_values_are_ignored_on_create_and_update(): void
    {
        $fields = [
            'name' => 'Consulting',
            'type' => 'service',
            'retail_price' => 100,
            'purchase_cost' => 0,
            'track_inventory' => true,
            'current_stock' => 5,
        ];

        $this->post(route('master.products.store'), $fields)
            ->assertRedirect(route('master.products.index'));

        $product = Product::where('name', 'Consulting')->firstOrFail();
        $this->assertFalse($product->track_inventory);
        $this->assertEquals(0, $product->current_stock);

        $product->update(['type' => 'product', 'track_inventory' => true, 'current_stock' => 8]);

        $response = (new ProductController())->update(Request::create('/', 'PUT', $fields), $product);
        $this->assertEquals(route('master.products.index'), $response->getTargetUrl());

        $product->refresh();
        $this->assertFalse($product->track_inventory);
        $this->assertEquals(0, $product->current_stock);
    }

    public function test_legacy_service_is_excluded_from_low_stock_products(): void
    {
        Product::factory()->create(['type' => 'service', 'track_inventory' => true, 'current_stock' => 2]);
        $physicalProduct = Product::factory()->create(['type' => 'product', 'track_inventory' => true, 'current_stock' => 2]);

        $products = (new InventoryService())->getLowStockProducts();

        $this->assertCount(1, $products);
        $this->assertEquals($physicalProduct->id, $products->first()->id);
    }
}
