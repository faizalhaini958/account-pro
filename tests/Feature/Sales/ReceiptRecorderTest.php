<?php

namespace Tests\Feature\Sales;

use App\Exceptions\DocumentStateException;
use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sales\ReceiptData;
use App\Services\Sales\ReceiptRecorder;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** G0-02: ReceiptRecorder records receipts the same way with or without a signed-in user. */
class ReceiptRecorderTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private User $user;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $this->user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
        ]);
    }

    public function test_recording_without_a_user_matches_the_form_path(): void
    {
        $viaForm = $this->postedInvoice(500);
        $viaRecorder = $this->postedInvoice(500, $viaForm->customer_id);

        $this->actingAs($this->user)->post(route('sales.receipts.store'), [
            'customer_id' => $viaForm->customer_id,
            'bank_account_id' => $this->bank->id,
            'date' => '2026-12-13',
            'payment_method' => 'Bank Transfer',
            'amount' => 500,
            'allocations' => [['invoice_id' => $viaForm->id, 'amount' => 500]],
        ])->assertSessionHasNoErrors();

        // As a webhook would run it: no user, tenant context only.
        auth()->logout();
        TenantContext::clear();
        $receipt = TenantContext::run($this->tenant, fn () => app(ReceiptRecorder::class)->record(new ReceiptData(
            customerId: $viaRecorder->customer_id,
            bankAccountId: $this->bank->id,
            date: '2026-12-13',
            paymentMethod: 'fpx',
            amount: 500,
            allocations: [['invoice_id' => $viaRecorder->id, 'amount' => 500]],
            referenceNumber: 'chip-purchase-123',
            source: ReceiptData::SOURCE_CHIP,
        )));
        TenantContext::setTenant($this->tenant);

        $formReceipt = Receipt::where('id', '!=', $receipt->id)->firstOrFail();

        $this->assertSame('chip', $receipt->fresh()->source);
        $this->assertSame('manual', $formReceipt->source);
        $this->assertNull($receipt->fresh()->created_by);
        $this->assertSame('fpx', $receipt->payment_method);
        $this->assertSame('chip-purchase-123', $receipt->reference_number);
        $this->assertSame('paid', $viaRecorder->fresh()->status);
        $this->assertEquals(0, $viaRecorder->fresh()->outstanding_amount);

        $this->assertSame($this->journalShape($formReceipt), $this->journalShape($receipt));
        $this->assertBooksBalance();
    }

    public function test_it_needs_a_tenant_context(): void
    {
        TenantContext::clear();

        $this->expectException(\LogicException::class);
        app(ReceiptRecorder::class)->record($this->data(1, 100));
    }

    public function test_a_customer_of_another_company_is_refused_and_nothing_is_written(): void
    {
        $other = Tenant::factory()->create();
        $foreign = Customer::withoutGlobalScope('tenant')->create(['tenant_id' => $other->id, 'name' => 'Foreign']);

        try {
            app(ReceiptRecorder::class)->record($this->data($foreign->id, 100));
            $this->fail('Expected DocumentStateException');
        } catch (DocumentStateException) {
        }

        $this->assertSame(0, Receipt::withoutGlobalScope('tenant')->count());
    }

    public function test_an_inactive_bank_account_is_refused_and_nothing_is_written(): void
    {
        $invoice = $this->postedInvoice(100);
        $this->bank->update(['is_active' => false]);

        try {
            app(ReceiptRecorder::class)->record($this->data($invoice->customer_id, 100, [[$invoice->id, 100]]));
            $this->fail('Expected DocumentStateException');
        } catch (DocumentStateException) {
        }

        $this->assertSame(0, Receipt::count());
        $this->assertSame('posted', $invoice->fresh()->status);
    }

    public function test_an_allocation_above_the_balance_rolls_everything_back(): void
    {
        $invoice = $this->postedInvoice(100);

        try {
            app(ReceiptRecorder::class)->record($this->data($invoice->customer_id, 150, [[$invoice->id, 150]]));
            $this->fail('Expected DocumentStateException');
        } catch (DocumentStateException) {
        }

        $this->assertSame(0, Receipt::count());
        $this->assertSame(0, JournalEntry::where('reference_type', Receipt::class)->count());
        $this->assertEquals(100, $invoice->fresh()->outstanding_amount);
    }

    private function data(int $customerId, float $amount, array $allocations = []): ReceiptData
    {
        return new ReceiptData(
            customerId: $customerId,
            bankAccountId: $this->bank->id,
            date: '2026-12-13',
            paymentMethod: 'Bank Transfer',
            amount: $amount,
            allocations: array_map(fn ($a) => ['invoice_id' => $a[0], 'amount' => $a[1]], $allocations),
        );
    }

    private function postedInvoice(float $total, ?int $customerId = null): Invoice
    {
        $invoice = Invoice::factory()->create(array_filter([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customerId,
            'status' => 'draft',
            'subtotal' => $total,
            'tax_amount' => 0,
            'total' => $total,
            'outstanding_amount' => $total,
        ], fn ($v) => $v !== null));

        $this->actingAs($this->user)->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');

        return $invoice->fresh();
    }

    /** Account / side / amount of each line of the receipt's journal entry, order-independent. */
    private function journalShape(Receipt $receipt): array
    {
        $entry = JournalEntry::where('reference_type', Receipt::class)->where('reference_id', $receipt->id)->firstOrFail();

        return $entry->lines()->get()
            ->map(fn ($line) => $line->account_id.'|'.$line->type.'|'.$line->amount)
            ->sort()->values()->all();
    }
}
