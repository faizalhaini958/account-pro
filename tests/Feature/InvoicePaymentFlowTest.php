<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicePaymentFlowTest extends TestCase
{
    use \Tests\Concerns\AssertsBooksBalance;
    use RefreshDatabase;

    public function test_payment_page_opens_and_payment_is_recorded(): void
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);

        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]);
        $this->actingAs($user);

        $invoice = Invoice::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'posted',
            'total' => 100,
            'outstanding_amount' => 100,
            'paid_amount' => 0,
        ]);
        $bank = BankAccount::factory()->create([
            'tenant_id' => $tenant->id,
            'account_id' => \App\Models\ChartOfAccount::where('type', 'asset')->firstOrFail()->id,
        ]);

        $this->get(route('sales.invoices.payment', $invoice))->assertOk();

        $this->post(route('sales.receipts.store'), [
            'customer_id' => $invoice->customer_id,
            'bank_account_id' => $bank->id,
            'date' => now()->toDateString(),
            'payment_method' => 'Cash',
            'amount' => 100,
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => 100]],
        ])->assertSessionHasNoErrors()->assertRedirect(route('sales.receipts.index'));

        $this->assertEquals('paid', $invoice->fresh()->status);
    }

    public function test_receipt_pdf_downloads(): void
    {
        $this->setUpPaid();
        $receipt = \App\Models\Receipt::firstOrFail();

        $this->get(route('sales.receipts.pdf', $receipt))->assertOk();
    }

    private function setUpPaid(): Invoice
    {
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]));

        $invoice = Invoice::factory()->create([
            'tenant_id' => $tenant->id, 'status' => 'posted', 'total' => 100,
            'outstanding_amount' => 100, 'paid_amount' => 0,
        ]);
        $bank = BankAccount::factory()->create([
            'tenant_id' => $tenant->id,
            'account_id' => \App\Models\ChartOfAccount::where('type', 'asset')->firstOrFail()->id,
        ]);
        $this->post(route('sales.receipts.store'), [
            'customer_id' => $invoice->customer_id, 'bank_account_id' => $bank->id,
            'date' => now()->toDateString(), 'payment_method' => 'Cash', 'amount' => 100,
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => 100]],
        ])->assertSessionHasNoErrors();

        return $invoice;
    }
}
