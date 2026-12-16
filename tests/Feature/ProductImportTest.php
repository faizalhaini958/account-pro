<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $this->withoutMiddleware();
        $this->actingAs(\App\Models\User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]));
    }

    private function upload(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('items.csv', implode(',', \App\Http\Controllers\Master\ProductImportController::headings())."\n".$rows);
    }

    public function test_import_is_atomic_when_a_row_is_invalid(): void
    {
        $file = $this->upload("Valid,V-1,product,20,10,,1,0,1\nBroken,B-1,product,wrong,10,,1,0,1\n");
        $this->post(route('inventory.products.import'), ['file' => $file])->assertSessionHasErrors('file');
        $this->assertSame(0, Product::count());
    }

    public function test_import_creates_products_and_rejects_existing_sku(): void
    {
        $file = $this->upload("Valid,V-1,product,20,10,,1,0,1\n");
        $this->post(route('inventory.products.import'), ['file' => $file])->assertSessionHasNoErrors();
        $this->assertSame(1, Product::count());
        $this->post(route('inventory.products.import'), ['file' => $this->upload("Other,V-1,product,20,10,,1,0,1\n")])->assertSessionHasErrors('file');
        $this->assertSame(1, Product::count());
    }
}
