<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ReportService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceVoidAndStockTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    private function draftInvoice(?Product $product = null, float $qty = 1): Invoice
    {
        $tenant = TenantContext::getTenant() ?? Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]));

        $invoice = Invoice::factory()->create(['tenant_id' => $tenant->id, 'status' => 'draft', 'subtotal' => 1000, 'total' => 1000, 'outstanding_amount' => 1000]);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'product_id' => $product?->id,
            'description' => 'Item',
            'quantity' => $qty,
            'unit_price' => 1000 / $qty,
            'total' => 1000,
        ]);

        return $invoice;
    }

    public function test_voided_invoice_does_not_appear_in_profit_and_loss(): void
    {
        $invoice = $this->draftInvoice();

        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');
        $report = (new ReportService())->profitAndLoss(Carbon::now()->startOfYear(), Carbon::now()->endOfYear());
        $this->assertEquals(1000, $report['income']['total']);

        $this->post(route('sales.invoices.void', $invoice))->assertSessionHas('success');
        $report = (new ReportService())->profitAndLoss(Carbon::now()->startOfYear(), Carbon::now()->endOfYear());
        $this->assertEquals(0, $report['income']['total']);
    }

    public function test_invoice_cannot_be_posted_when_stock_is_not_enough(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $product = Product::factory()->create(['tenant_id' => $tenant->id, 'type' => 'product', 'track_inventory' => true, 'current_stock' => 500]);
        $invoice = $this->draftInvoice($product, 5000);

        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('error');
        $this->assertEquals('draft', $invoice->fresh()->status);
        $this->assertEquals(500, $product->fresh()->current_stock);
    }
}
