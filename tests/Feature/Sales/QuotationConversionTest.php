<?php

namespace Tests\Feature\Sales;

use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-08 */
class QuotationConversionTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    public function test_converting_twice_creates_one_invoice(): void
    {
        $quotation = $this->quotation('accepted');

        $this->post(route('sales.quotations.convert', $quotation))->assertSessionHas('success');
        $this->post(route('sales.quotations.convert', $quotation))->assertSessionHas('error');

        $this->assertSame(1, Invoice::count());
        $quotation->refresh();
        $this->assertSame('converted', $quotation->status);
        $this->assertSame(Invoice::first()->id, $quotation->converted_to_invoice_id);
    }

    public function test_converted_invoice_copies_tax_links_back_and_is_payable_once_posted(): void
    {
        $quotation = $this->quotation('sent');

        $this->post(route('sales.quotations.convert', $quotation))->assertSessionHas('success');

        $invoice = Invoice::firstOrFail();
        $this->assertSame($quotation->id, $invoice->quotation_id);
        $this->assertEquals(60, $invoice->tax_amount);
        $this->assertEquals(1060, $invoice->total);
        $this->assertSame('draft', $invoice->status);
        $this->assertMatchesRegularExpression('/^INV-\d{8}-\d{4}$/', $invoice->number);

        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');

        $this->assertEquals(1060, $invoice->fresh()->outstanding_amount);
        $this->getJson(route('sales.customers.outstanding-invoices', $invoice->customer_id))
            ->assertOk()
            ->assertJsonPath('0.id', $invoice->id);
    }

    public function test_draft_quotation_cannot_be_converted(): void
    {
        $quotation = $this->quotation('draft');

        $this->post(route('sales.quotations.convert', $quotation))->assertSessionHas('error');

        $this->assertSame(0, Invoice::count());
    }

    public function test_converted_quotation_cannot_be_edited_or_deleted(): void
    {
        $quotation = $this->quotation('accepted');
        $this->post(route('sales.quotations.convert', $quotation));

        $this->put(route('sales.quotations.update', $quotation), [
            'customer_id' => $quotation->customer_id,
            'date' => '2026-12-11',
            'items' => [['description' => 'changed', 'quantity' => 1, 'unit_price' => 1]],
        ])->assertSessionHas('error');

        $this->delete(route('sales.quotations.destroy', $quotation))->assertSessionHas('error');

        $this->assertNotSoftDeleted($quotation);
        $this->assertEquals(1060, $quotation->fresh()->total);
    }

    public function test_recalculate_command_repairs_old_converted_invoices_with_zero_balance(): void
    {
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'status' => 'posted', 'total' => 500, 'outstanding_amount' => 0, 'paid_amount' => 0,
        ]);

        $this->artisan('invoices:recalculate-balances')->assertSuccessful();
        $this->assertEquals(0, $invoice->fresh()->outstanding_amount, 'dry run');

        $this->artisan('invoices:recalculate-balances', ['--apply' => true])->assertSuccessful();
        $this->assertEquals(500, $invoice->fresh()->outstanding_amount);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'invoice_balance_recalculation')->count());

        foreach (glob(storage_path('app/repairs/recalculate-invoice-balances-*.json')) ?: [] as $file) {
            @unlink($file);
        }
    }

    private function quotation(string $status): Quotation
    {
        $quotation = Quotation::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => $status,
            'subtotal' => 1000,
            'tax_amount' => 60,
            'total' => 1060,
        ]);
        $quotation->items()->create([
            'description' => 'Service', 'quantity' => 1, 'unit_price' => 1000,
            'tax_percent' => 6, 'tax_amount' => 60, 'total' => 1060,
        ]);

        return $quotation;
    }
}
