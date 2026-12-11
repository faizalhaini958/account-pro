<?php

namespace Tests\Feature\Sales;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-02, P2-06, P2-07 */
class InvoiceBalanceTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
        $this->bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
        ]);
    }

    // --- P2-02 -----------------------------------------------------------

    public function test_posting_twice_is_rejected_and_creates_one_journal_entry(): void
    {
        $invoice = $this->draftInvoice(1000);

        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');
        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('error');

        $this->assertSame(1, JournalEntry::where('reference_type', Invoice::class)->where('reference_id', $invoice->id)->count());
        $this->assertEquals(1000, $invoice->fresh()->outstanding_amount);
    }

    public function test_a_paid_invoice_cannot_be_voided_until_the_receipt_is_voided(): void
    {
        $invoice = $this->postedInvoice(1000);
        $this->receipt($invoice->customer_id, 1000, [[$invoice->id, 1000]])->assertSessionHasNoErrors();

        $this->post(route('sales.invoices.void', $invoice))->assertSessionHas('error');
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    // --- P2-06 -----------------------------------------------------------

    public function test_credit_note_then_receipt_settles_the_invoice_and_ar_is_zero(): void
    {
        $invoice = $this->postedInvoice(1000);

        $cn = $this->creditNote($invoice, 200);
        $this->post(route('sales.credit-notes.post', $cn))->assertSessionHas('success');

        $invoice->refresh();
        $this->assertEquals(800, $invoice->outstanding_amount);
        $this->assertEquals(200, $invoice->credited_amount);
        $this->assertSame('partial', $invoice->status);

        $this->receipt($invoice->customer_id, 800, [[$invoice->id, 800]])->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertEquals(0, $invoice->outstanding_amount);
        $this->assertEquals(800, $invoice->paid_amount);
        $this->assertEquals(0, $this->balance('1110'), 'AR in the GL is cleared');
        $this->assertEquals(200, $this->balance('4900'), 'credit note debits Sales Returns');
    }

    public function test_credit_note_with_sst_reverses_tax(): void
    {
        $invoice = $this->postedInvoice(1060, tax: 60);
        $cn = $this->creditNote($invoice, 100, tax: 6);

        $this->post(route('sales.credit-notes.post', $cn))->assertSessionHas('success');

        $this->assertEquals(-54, $this->balance('2110'), 'SST payable: 60 credit − 6 debit');
        $this->assertEquals(954, $this->balance('1110'));
    }

    public function test_voiding_a_credit_note_restores_the_invoice(): void
    {
        $invoice = $this->postedInvoice(1000);
        $cn = $this->creditNote($invoice, 200);
        $this->post(route('sales.credit-notes.post', $cn));

        $this->post(route('sales.credit-notes.void', $cn))->assertSessionHas('success');

        $invoice->refresh();
        $this->assertSame('posted', $invoice->status);
        $this->assertEquals(1000, $invoice->outstanding_amount);
        $this->assertEquals(0, $this->balance('4900'));
        $this->assertEquals(1000, $this->balance('1110'));
    }

    public function test_credit_note_for_another_customers_invoice_is_rejected(): void
    {
        $invoice = $this->postedInvoice(1000);
        $cn = $this->creditNote($invoice, 100, customerId: Customer::factory()->create(['tenant_id' => $this->tenant->id])->id);

        $this->post(route('sales.credit-notes.post', $cn))->assertSessionHas('error');

        $this->assertSame('draft', $cn->fresh()->status);
        $this->assertSame(0, JournalEntry::where('reference_type', CreditNote::class)->count());
    }

    public function test_credit_note_larger_than_the_outstanding_balance_is_rejected(): void
    {
        $invoice = $this->postedInvoice(1000);
        $cn = $this->creditNote($invoice, 1200);

        $this->post(route('sales.credit-notes.post', $cn))->assertSessionHas('error');
        $this->assertSame('draft', $cn->fresh()->status);
    }

    public function test_credit_note_for_a_draft_invoice_is_rejected(): void
    {
        $invoice = $this->draftInvoice(1000);
        $cn = $this->creditNote($invoice, 100);

        $this->post(route('sales.credit-notes.post', $cn))->assertSessionHas('error');
    }

    // --- P2-07 -----------------------------------------------------------

    public function test_valid_partial_allocation_sets_partial(): void
    {
        $invoice = $this->postedInvoice(1000);

        $this->receipt($invoice->customer_id, 300, [[$invoice->id, 300]])->assertSessionHasNoErrors();

        $this->assertSame('partial', $invoice->fresh()->status);
        $this->assertEquals(700, $invoice->fresh()->outstanding_amount);
    }

    public function test_allocation_over_the_outstanding_balance_is_rejected(): void
    {
        $invoice = $this->postedInvoice(1000);

        $this->receipt($invoice->customer_id, 1200, [[$invoice->id, 1200]])->assertSessionHas('error');

        $this->assertNoReceipt($invoice);
    }

    public function test_allocations_over_the_receipt_amount_are_rejected(): void
    {
        $a = $this->postedInvoice(1000);
        $b = $this->postedInvoice(1000, customerId: $a->customer_id);

        $this->receipt($a->customer_id, 500, [[$a->id, 300], [$b->id, 300]])->assertSessionHas('error');

        $this->assertNoReceipt($a);
    }

    public function test_allocation_to_a_draft_invoice_is_rejected(): void
    {
        $invoice = $this->draftInvoice(1000);

        $this->receipt($invoice->customer_id, 100, [[$invoice->id, 100]])->assertSessionHas('error');

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertNoReceipt($invoice);
    }

    public function test_allocation_to_another_customers_invoice_is_rejected(): void
    {
        $invoice = $this->postedInvoice(1000);
        $other = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->receipt($other->id, 100, [[$invoice->id, 100]])->assertSessionHas('error');

        $this->assertNoReceipt($invoice);
    }

    public function test_allocation_to_another_tenants_invoice_fails_validation(): void
    {
        $foreign = DB::table('invoices')->insertGetId([
            'tenant_id' => Tenant::factory()->create()->id,
            'customer_id' => Customer::factory()->create()->id,
            'number' => 'INV-X', 'date' => '2026-12-01', 'status' => 'posted', 'total' => 100, 'outstanding_amount' => 100,
        ]);
        TenantContext::setTenant($this->tenant);
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->receipt($customer->id, 100, [[$foreign, 100]])->assertSessionHasErrors('allocations.0.invoice_id');
    }

    public function test_recalculate_ignores_void_receipts(): void
    {
        $invoice = $this->postedInvoice(1000);
        $this->receipt($invoice->customer_id, 400, [[$invoice->id, 400]]);
        Receipt::query()->update(['status' => 'void']);

        $invoice->fresh()->recalculateBalance();

        $this->assertEquals(1000, $invoice->fresh()->outstanding_amount);
        $this->assertSame('posted', $invoice->fresh()->status);
    }

    // --- helpers -----------------------------------------------------------

    private function draftInvoice(float $total, float $tax = 0, ?int $customerId = null): Invoice
    {
        return Invoice::factory()->create(array_filter([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customerId,
            'status' => 'draft',
            'subtotal' => $total - $tax,
            'tax_amount' => $tax,
            'total' => $total,
            'outstanding_amount' => $total,
        ], fn ($v) => $v !== null));
    }

    private function postedInvoice(float $total, float $tax = 0, ?int $customerId = null): Invoice
    {
        $invoice = $this->draftInvoice($total, $tax, $customerId);
        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');

        return $invoice->fresh();
    }

    private function creditNote(Invoice $invoice, float $net, float $tax = 0, ?int $customerId = null): CreditNote
    {
        return CreditNote::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customerId ?? $invoice->customer_id,
            'invoice_id' => $invoice->id,
            'number' => 'CN-T-'.uniqid(),
            'date' => '2026-12-11',
            'subtotal' => $net,
            'discount_amount' => 0,
            'tax_amount' => $tax,
            'total' => $net + $tax,
            'status' => 'draft',
        ]);
    }

    private function receipt(int $customerId, float $amount, array $allocations)
    {
        return $this->post(route('sales.receipts.store'), [
            'customer_id' => $customerId,
            'bank_account_id' => $this->bank->id,
            'date' => '2026-12-11',
            'payment_method' => 'Bank Transfer',
            'amount' => $amount,
            'allocations' => array_map(fn ($a) => ['invoice_id' => $a[0], 'amount' => $a[1]], $allocations),
        ]);
    }

    private function assertNoReceipt(Invoice $invoice): void
    {
        $this->assertSame(0, Receipt::count());
        $this->assertEquals(0, $invoice->fresh()->paid_amount);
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
