<?php

namespace Tests\Feature\Purchase;

use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** P1-06 */
class PurchaseInvoiceCrudTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
    }

    public function test_supplier_can_be_quick_created_from_the_purchase_form(): void
    {
        $this->postJson(route('purchase.suppliers.store'), ['name' => 'Kedai Kertas', 'payment_terms' => 30])
            ->assertCreated()
            ->assertJsonPath('name', 'Kedai Kertas')
            ->assertJsonStructure(['id', 'name', 'company_name', 'payment_terms']);

        $this->assertDatabaseHas('suppliers', ['name' => 'Kedai Kertas', 'tenant_id' => $this->tenant->id]);
    }

    public function test_quick_create_supplier_reports_validation_errors_as_json(): void
    {
        $this->postJson(route('purchase.suppliers.store'), ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_supplier_page_form_still_redirects(): void
    {
        $this->post(route('purchase.suppliers.store'), ['name' => 'Pembekal Biasa'])
            ->assertRedirect(route('purchase.suppliers.index'));
    }

    public function test_edit_page_shows_the_saved_invoice(): void
    {
        $invoice = $this->invoice(['number' => 'BILL-00007']);

        $this->get(route('purchase.invoices.edit', $invoice))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchase/Invoices/Edit')
                ->where('invoice.id', $invoice->id)
                ->where('invoice.number', 'BILL-00007')
                ->etc());
    }

    public function test_draft_invoice_can_be_updated(): void
    {
        $invoice = $this->invoice();

        $this->put(route('purchase.invoices.update', $invoice), [
            'supplier_id' => $this->supplier->id,
            'date' => '2026-12-01',
            'due_date' => '2026-12-31',
            'reference_number' => 'SUP-991',
            'items' => [['description' => 'Paper', 'quantity' => 2, 'unit_price' => 50, 'tax_percent' => 0]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('purchase.invoices.index'));

        $invoice->refresh();
        $this->assertSame('SUP-991', $invoice->supplier_invoice_number);
        $this->assertEquals(100, $invoice->total);
        $this->assertCount(1, $invoice->items);
    }

    public function test_draft_invoice_can_be_deleted(): void
    {
        $invoice = $this->invoice();

        $this->delete(route('purchase.invoices.destroy', $invoice))
            ->assertRedirect(route('purchase.invoices.index'));

        $this->assertSoftDeleted($invoice);
    }

    public function test_payment_delete_deletes_and_reverses_allocations(): void
    {
        $invoice = $this->invoice(['status' => 'paid', 'total' => 100, 'paid_amount' => 100, 'outstanding_amount' => 0]);
        $payment = SupplierPayment::create([
            'tenant_id' => $this->tenant->id, 'number' => 'PV-00001', 'date' => '2026-12-01',
            'supplier_id' => $this->supplier->id, 'amount' => 100, 'payment_method' => 'cash',
        ]);
        $payment->allocations()->create(['purchase_invoice_id' => $invoice->id, 'amount' => 100]);

        $this->get(route('purchase.payments.show', $payment))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('payment.id', $payment->id)->etc());

        $this->delete(route('purchase.payments.destroy', $payment))
            ->assertRedirect(route('purchase.payments.index'));

        $this->assertSoftDeleted($payment);
        $invoice->refresh();
        $this->assertEquals(0, $invoice->paid_amount);
        $this->assertEquals(100, $invoice->outstanding_amount);
        $this->assertSame('posted', $invoice->status);
    }

    public function test_payment_list_shows_the_current_balance_of_linked_bills(): void
    {
        $partPaid = $this->invoice(['status' => 'partial', 'total' => 1000, 'paid_amount' => 500, 'outstanding_amount' => 500]);
        $paid = $this->invoice(['status' => 'paid', 'total' => 100, 'paid_amount' => 100, 'outstanding_amount' => 0]);

        $payment = SupplierPayment::create([
            'tenant_id' => $this->tenant->id, 'number' => 'PV-PART', 'date' => '2026-12-03',
            'supplier_id' => $this->supplier->id, 'amount' => 500, 'payment_method' => 'cash',
        ]);
        $payment->allocations()->create(['purchase_invoice_id' => $partPaid->id, 'amount' => 500]);

        $fullPayment = SupplierPayment::create([
            'tenant_id' => $this->tenant->id, 'number' => 'PV-FULL', 'date' => '2026-12-02',
            'supplier_id' => $this->supplier->id, 'amount' => 100, 'payment_method' => 'cash',
        ]);
        $fullPayment->allocations()->create(['purchase_invoice_id' => $paid->id, 'amount' => 100]);

        SupplierPayment::create([
            'tenant_id' => $this->tenant->id, 'number' => 'PV-ACCOUNT', 'date' => '2026-12-01',
            'supplier_id' => $this->supplier->id, 'amount' => 50, 'payment_method' => 'cash',
        ]);

        $this->get(route('purchase.payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchase/Payments/Index')
                ->where('payments.data.0.bill_balance_due', 500)
                ->where('payments.data.1.bill_balance_due', 0)
                ->where('payments.data.2.bill_balance_due', null)
                ->etc());
    }

    public function test_open_bill_can_prefill_a_supplier_payment(): void
    {
        $open = $this->invoice(['status' => 'partial', 'total' => 1000, 'paid_amount' => 500, 'outstanding_amount' => 500]);
        $paid = $this->invoice(['status' => 'paid', 'total' => 100, 'paid_amount' => 100, 'outstanding_amount' => 0]);

        $this->get(route('purchase.payments.index', ['invoice' => $open->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchase/Payments/Index')
                ->where('paymentPrefill.invoice_id', $open->id)
                ->where('paymentPrefill.supplier_id', $this->supplier->id)
                ->where('paymentPrefill.amount', 500)
                ->etc());

        $this->get(route('purchase.payments.index', ['invoice' => $paid->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Purchase/Payments/Index')
                ->where('paymentPrefill', null)
                ->etc());
    }

    public function test_outstanding_endpoint_returns_open_invoices_of_the_supplier(): void
    {
        $open = $this->invoice(['number' => 'BILL-1', 'status' => 'posted', 'outstanding_amount' => 100]);
        $this->invoice(['number' => 'BILL-2', 'status' => 'paid', 'outstanding_amount' => 0]);
        $this->invoice(['number' => 'BILL-3', 'status' => 'draft', 'outstanding_amount' => 100]);
        $this->invoice(['number' => 'BILL-4', 'status' => 'posted', 'outstanding_amount' => 50,
            'supplier_id' => Supplier::factory()->create(['tenant_id' => $this->tenant->id])->id]);

        $this->getJson(route('purchase.suppliers.outstanding-invoices', $this->supplier))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', $open->id)
            ->assertJsonPath('0.number', 'BILL-1')
            ->assertJsonPath('0.reference_number', 'BILL-1');
    }

    private function invoice(array $attributes = []): PurchaseInvoice
    {
        return PurchaseInvoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'supplier_id' => $this->supplier->id,
            ...$attributes,
        ]);
    }
}
