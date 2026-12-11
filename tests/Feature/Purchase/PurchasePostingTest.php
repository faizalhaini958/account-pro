<?php

namespace Tests\Feature\Purchase;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-09 + P2-10 */
class PurchasePostingTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private Supplier $supplier;

    private Product $stockItem;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);

        $this->supplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->stockItem = Product::factory()->create([
            'tenant_id' => $this->tenant->id, 'type' => 'product', 'track_inventory' => true,
            'current_stock' => 0, 'purchase_cost' => 0, 'cogs_account_id' => null, 'inventory_account_id' => null,
        ]);
        $this->bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id, 'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
        ]);
    }

    public function test_posting_a_bill_debits_inventory_and_expense_and_credits_ap(): void
    {
        $bill = $this->bill();

        $this->post(route('purchase.invoices.post', $bill))->assertSessionHas('success');

        // Stock line 10 × 10 + 6 % SST = 106 (D2: SST is cost); service line 50.
        $this->assertEquals(106, $this->balance('1120'));
        $this->assertEquals(50, $this->balance('5100'));
        $this->assertEquals(-156, $this->balance('2101'));

        $bill->refresh();
        $this->assertSame('posted', $bill->status);
        $this->assertEquals(156, $bill->outstanding_amount);

        $this->stockItem->refresh();
        $this->assertEquals(10, $this->stockItem->current_stock);
        $this->assertEquals(10.6, round((float) $this->stockItem->purchase_cost, 2), 'unit cost includes non-claimable SST');
    }

    public function test_posting_twice_is_rejected(): void
    {
        $bill = $this->bill();

        $this->post(route('purchase.invoices.post', $bill))->assertSessionHas('success');
        $this->post(route('purchase.invoices.post', $bill))->assertSessionHas('error');

        $this->assertSame(1, JournalEntry::where('reference_type', PurchaseInvoice::class)->count());
        $this->assertEquals(10, $this->stockItem->fresh()->current_stock);
    }

    public function test_void_reverses_gl_and_stock(): void
    {
        $bill = $this->bill();
        $this->post(route('purchase.invoices.post', $bill));

        $this->post(route('purchase.invoices.void', $bill))->assertSessionHas('success');

        $this->assertSame('void', $bill->fresh()->status);
        $this->assertEquals(0, $this->balance('1120'));
        $this->assertEquals(0, $this->balance('2101'));
        $this->assertEquals(0, $this->stockItem->fresh()->current_stock);

        $this->post(route('purchase.invoices.void', $bill))->assertSessionHas('error');
        $this->assertEquals(0, $this->stockItem->fresh()->current_stock, 'a second void changes nothing');
    }

    public function test_void_is_refused_once_the_stock_was_sold(): void
    {
        $bill = $this->bill();
        $this->post(route('purchase.invoices.post', $bill));

        $sale = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'status' => 'draft', 'subtotal' => 200, 'tax_amount' => 0, 'total' => 200]);
        $sale->items()->create(['product_id' => $this->stockItem->id, 'description' => 'x', 'quantity' => 4, 'unit_price' => 50, 'tax_percent' => 0, 'tax_amount' => 0, 'total' => 200]);
        $this->post(route('sales.invoices.post', $sale))->assertSessionHas('success');

        $this->post(route('purchase.invoices.void', $bill))->assertSessionHas('error');

        $this->assertSame('posted', $bill->fresh()->status);
        $this->assertEquals(6, $this->stockItem->fresh()->current_stock);
    }

    public function test_payment_across_two_bills_sets_partial_and_paid_and_ap_matches_outstanding(): void
    {
        $a = $this->postedBill();
        $b = $this->postedBill();

        $this->pay(200, [[$a->id, 156], [$b->id, 44]])->assertSessionHasNoErrors();

        $this->assertSame('paid', $a->fresh()->status);
        $this->assertSame('partial', $b->fresh()->status);
        $this->assertEquals(112, $b->fresh()->outstanding_amount);

        $outstanding = PurchaseInvoice::sum('outstanding_amount');
        $this->assertEquals(-$outstanding, $this->balance('2101'), 'AP in the GL equals open bills');
        $this->assertEquals(-200, $this->balance('1102'));
    }

    public function test_payment_guards(): void
    {
        $bill = $this->postedBill();
        $other = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);
        $draft = $this->bill();

        $this->pay(500, [[$bill->id, 200]])->assertSessionHas('error');                 // over the balance
        $this->pay(100, [[$bill->id, 150]])->assertSessionHas('error');                 // over the payment
        $this->pay(50, [[$draft->id, 50]])->assertSessionHas('error');                  // draft bill
        $this->pay(50, [[$bill->id, 50]], supplierId: $other->id)->assertSessionHas('error'); // another supplier

        $this->assertSame(0, SupplierPayment::count());
        $this->assertEquals(156, $bill->fresh()->outstanding_amount);
    }

    public function test_deleting_a_payment_reverses_gl_and_reopens_the_bill(): void
    {
        $bill = $this->postedBill();
        $this->pay(156, [[$bill->id, 156]]);
        $payment = SupplierPayment::firstOrFail();

        $this->delete(route('purchase.payments.destroy', $payment))->assertRedirect(route('purchase.payments.index'));

        $this->assertSame('posted', $bill->fresh()->status);
        $this->assertEquals(156, $bill->fresh()->outstanding_amount);
        $this->assertEquals(0, $this->balance('1102'));
        $this->assertEquals(-156, $this->balance('2101'));
    }

    public function test_backfill_posts_old_bills_and_payments_once(): void
    {
        // Old data: posted without any GL entry.
        $bill = $this->bill();
        DB::table('purchase_invoices')->where('id', $bill->id)->update(['status' => 'posted', 'outstanding_amount' => 156]);
        $paymentId = DB::table('supplier_payments')->insertGetId([
            'tenant_id' => $this->tenant->id, 'number' => 'PV-OLD', 'date' => '2026-11-05', 'supplier_id' => $this->supplier->id,
            'amount' => 56, 'payment_method' => 'bank_transfer', 'bank_account_id' => $this->bank->id,
        ]);

        $this->artisan('accounting:backfill-purchase-postings')->assertSuccessful();
        $this->assertSame(0, JournalEntry::count(), 'dry run');

        $this->artisan('accounting:backfill-purchase-postings', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, JournalEntry::where('reference_type', PurchaseInvoice::class)->where('reference_id', $bill->id)->count());
        $this->assertSame(1, JournalEntry::where('reference_type', SupplierPayment::class)->where('reference_id', $paymentId)->count());
        $this->assertSame('2026-11-05', JournalEntry::where('reference_type', SupplierPayment::class)->value('date')->toDateString());
        $this->assertEquals(-100, $this->balance('2101'));

        $this->artisan('accounting:backfill-purchase-postings', ['--apply' => true])->expectsOutput('Nothing to backfill.');
        $this->assertSame(2, JournalEntry::count());
    }

    private function bill(): PurchaseInvoice
    {
        $bill = PurchaseInvoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'supplier_id' => $this->supplier->id, 'status' => 'draft',
            'date' => '2026-11-01', 'subtotal' => 150, 'tax_amount' => 6, 'total' => 156, 'outstanding_amount' => 156,
        ]);
        $bill->items()->create(['product_id' => $this->stockItem->id, 'description' => 'Stock', 'quantity' => 10, 'unit_price' => 10, 'tax_percent' => 6, 'tax_amount' => 6, 'total' => 106]);
        $bill->items()->create(['product_id' => null, 'description' => 'Delivery', 'quantity' => 1, 'unit_price' => 50, 'tax_percent' => 0, 'tax_amount' => 0, 'total' => 50]);

        return $bill;
    }

    private function postedBill(): PurchaseInvoice
    {
        $bill = $this->bill();
        $this->post(route('purchase.invoices.post', $bill))->assertSessionHas('success');

        return $bill->fresh();
    }

    private function pay(float $amount, array $allocations, ?int $supplierId = null)
    {
        return $this->post(route('purchase.payments.store'), [
            'supplier_id' => $supplierId ?? $this->supplier->id,
            'bank_account_id' => $this->bank->id,
            'date' => '2026-11-20',
            'reference_number' => 'TRF-1',
            'amount' => $amount,
            'payment_method' => 'bank_transfer',
            'allocations' => array_map(fn ($a) => ['invoice_id' => $a[0], 'amount' => $a[1]], $allocations),
        ]);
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
