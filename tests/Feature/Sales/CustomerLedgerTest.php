<?php

namespace Tests\Feature\Sales;

use App\Exports\ARAgingExport;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sales\CustomerLedger;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/** G3-01: CustomerLedger (as-of balances, statement lines, aging) and the AR aging report on top of it. */
class CustomerLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private CustomerLedger $ledger;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-31 12:00'));

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);

        $this->ledger = app(CustomerLedger::class);
    }

    public function test_partial_payment_before_and_after_the_as_of_date(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, 1000, '2026-10-01', '2026-10-31');
        $this->receipt($c, 300, '2026-10-15', [$inv->id => 300]);
        $this->receipt($c, 200, '2026-11-15', [$inv->id => 200]);

        $this->assertSame(700.0, $this->ledger->invoiceOutstandingAsOf($inv, Carbon::parse('2026-11-01')));
        $this->assertSame(500.0, $this->ledger->invoiceOutstandingAsOf($inv, Carbon::parse('2026-11-30')));
        $this->assertSame(1000.0, $this->ledger->invoiceOutstandingAsOf($inv, Carbon::parse('2026-10-14')));
        $this->assertSame(700.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-11-01')));
        $this->assertSame(500.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-12-31')));
        $this->assertSame(0.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-09-30')));
    }

    public function test_credit_notes_linked_and_unlinked(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, 500, '2026-11-01');
        $this->creditNote($c, 100, '2026-11-10', $inv);
        $this->creditNote($c, 50, '2026-11-20');           // not tied to an invoice
        $this->creditNote($c, 999, '2026-11-21', $inv, 'draft'); // drafts don't count

        $this->assertSame(400.0, $this->ledger->invoiceOutstandingAsOf($inv, Carbon::parse('2026-11-30')));
        $this->assertSame(350.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-11-30')));
        $this->assertSame(400.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-11-15')));

        $row = $this->ledger->aging($c, Carbon::parse('2026-11-30'))['customers'][0];
        $this->assertSame(400.0, array_sum($row['buckets']));
        $this->assertSame(-50.0, $row['unapplied']);
        $this->assertSame(350.0, $row['total']);
    }

    public function test_void_receipts_and_void_invoices_are_ignored(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, 400, '2026-11-01');
        $this->invoice($c, 999, '2026-11-02', status: 'void');
        $this->invoice($c, 999, '2026-11-03', status: 'draft');
        $this->receipt($c, 400, '2026-11-05', [$inv->id => 400], status: 'void');

        // Voided after the date still counts as void on the date (statements use current data).
        $this->assertSame(400.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-11-10')));
        $this->assertSame(400.0, $this->ledger->invoiceOutstandingAsOf($inv, Carbon::parse('2026-11-10')));
    }

    public function test_unallocated_receipt_reduces_the_balance_not_the_invoice(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, 1000, '2026-11-01', '2026-11-15');
        $this->receipt($c, 250, '2026-11-20', []);

        $this->assertSame(750.0, $this->ledger->balanceAsOf($c, Carbon::parse('2026-11-30')));
        $this->assertSame(1000.0, $this->ledger->invoiceOutstandingAsOf($inv, Carbon::parse('2026-11-30')));

        $row = $this->ledger->aging(null, Carbon::parse('2026-11-30'))['customers'][0];
        $this->assertSame(1000.0, $row['buckets']['1_30']);
        $this->assertSame(-250.0, $row['unapplied']);
        $this->assertSame(750.0, $row['total']);
    }

    public function test_invoices_dated_after_the_as_of_date_are_left_out(): void
    {
        $c = $this->customer();
        $this->invoice($c, 100, '2026-11-01');
        $this->invoice($c, 900, '2026-12-05');

        $report = $this->ledger->aging(null, Carbon::parse('2026-11-30'));

        $this->assertSame(100.0, $report['grand_total']);
        $this->assertCount(1, $report['customers'][0]['invoices']);
    }

    public function test_buckets_by_days_past_due(): void
    {
        $c = $this->customer();
        $asOf = Carbon::parse('2026-12-31');
        foreach ([-5 => 'current', 0 => 'current', 1 => '1_30', 30 => '1_30', 31 => '31_60', 60 => '31_60', 61 => '61_90', 91 => 'over_90'] as $days => $bucket) {
            $this->invoice($c, 10, $asOf->copy()->subDays(max($days, 0) + 40)->toDateString(), $asOf->copy()->subDays($days)->toDateString());
        }
        $noDueDate = $this->invoice($c, 7, '2026-12-01', null);

        $row = $this->ledger->aging($c, $asOf)['customers'][0];

        // An invoice without a due date is due on its own date: 30 days → 1–30.
        $line = collect($row['invoices'])->firstWhere('id', $noDueDate->id);
        $this->assertSame('1_30', $line['bucket']);
        $this->assertSame(30, $line['days_overdue']);
        $this->assertSame(['current' => 20.0, '1_30' => 27.0, '31_60' => 20.0, '61_90' => 10.0, 'over_90' => 10.0], $row['buckets']);
    }

    public function test_statement_lines_with_opening_running_and_closing_balance(): void
    {
        $c = $this->customer();
        $old = $this->invoice($c, 1000, '2026-10-01', number: 'INV-OLD');
        $this->receipt($c, 400, '2026-10-20', [$old->id => 400]);
        $nov = $this->invoice($c, 500, '2026-11-05', number: 'INV-NOV');
        $this->creditNote($c, 50, '2026-11-05', $nov, number: 'CN-1');
        $this->receipt($c, 300, '2026-11-05', [$old->id => 300], number: 'RC-1');
        $this->receipt($c, 100, '2026-11-12', [], number: 'RC-2', status: 'void');
        $this->invoice($c, 999, '2026-12-01');

        $s = $this->ledger->statementLines($c, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertSame(600.0, $s['opening']);
        $this->assertSame(
            [['invoice', 'INV-NOV', 500.0, 0.0, 1100.0], ['credit_note', 'CN-1', 0.0, 50.0, 1050.0], ['receipt', 'RC-1', 0.0, 300.0, 750.0]],
            array_map(fn ($l) => [$l['type'], $l['number'], $l['debit'], $l['credit'], $l['balance']], $s['lines'])
        );
        $this->assertSame('INV-NOV', $s['lines'][1]['reference']);
        $this->assertSame(750.0, $s['closing']);
        $this->assertSame(500.0, $s['total_debit']);
        $this->assertSame(350.0, $s['total_credit']);
        $this->assertSame($this->ledger->balanceAsOf($c, Carbon::parse('2026-11-30')), $s['closing']);
    }

    public function test_cents_avoid_float_drift(): void
    {
        $c = $this->customer();
        foreach (range(1, 10) as $i) {
            $this->invoice($c, '0.10', '2026-11-01');
        }
        $this->receipt($c, '0.30', '2026-11-02', []);

        $this->assertSame(0.7, $this->ledger->balanceAsOf($c, Carbon::parse('2026-11-30')));
        $this->assertSame(123456, CustomerLedger::cents('1234.56'));
        $this->assertSame(-5, CustomerLedger::cents('-0.05'));
        $this->assertSame(10, CustomerLedger::cents(0.1));
    }

    public function test_other_companies_are_not_included(): void
    {
        $c = $this->customer();
        $this->invoice($c, 100, '2026-11-01');

        $other = Tenant::factory()->create();
        TenantContext::run($other, function () use ($other) {
            $oc = Customer::factory()->create(['tenant_id' => $other->id]);
            Invoice::factory()->create(['tenant_id' => $other->id, 'customer_id' => $oc->id, 'status' => 'posted', 'total' => 5000, 'date' => '2026-11-01', 'due_date' => '2026-11-01']);
        });

        $this->assertSame(100.0, $this->ledger->aging(null, Carbon::parse('2026-11-30'))['grand_total']);
    }

    /**
     * Invariant: Σ customer balances today = Σ outstanding_amount of issued invoices − unallocated
     * receipt money − credit notes not linked to an invoice.
     */
    public function test_balances_agree_with_stored_invoice_balances(): void
    {
        $a = $this->customer('A');
        $b = $this->customer('B');
        $i1 = $this->invoice($a, 1000, '2026-10-01');
        $i2 = $this->invoice($a, 250.55, '2026-11-01');
        $i3 = $this->invoice($b, 80, '2026-11-02');
        $this->receipt($a, 600, '2026-11-03', [$i1->id => 500, $i2->id => 50.55]); // 49.45 unallocated
        $this->receipt($b, 80, '2026-11-04', [$i3->id => 80]);
        $this->receipt($b, 10, '2026-11-05', [$i3->id => 10], status: 'void');
        $this->creditNote($a, 20, '2026-11-06', $i2);
        $this->creditNote($b, 15, '2026-11-07');
        foreach ([$i1, $i2, $i3] as $i) {
            $i->recalculateBalance();
        }

        $today = now();
        $ledgerTotal = $this->ledger->balanceAsOf($a, $today) + $this->ledger->balanceAsOf($b, $today);

        $stored = (float) Invoice::issued()->sum('outstanding_amount');
        $unallocated = (float) Receipt::where('status', '!=', 'void')->sum('amount')
            - (float) ReceiptAllocation::whereHas('receipt', fn ($q) => $q->where('status', '!=', 'void'))->sum('amount');
        $unlinkedCredits = (float) CreditNote::where('status', 'posted')->whereNull('invoice_id')->sum('total');

        $this->assertEqualsWithDelta($stored - $unallocated - $unlinkedCredits, $ledgerTotal, 0.001);
        $this->assertEqualsWithDelta($ledgerTotal, $this->ledger->aging(null, $today)['grand_total'], 0.001);
    }

    // ---- the report -----------------------------------------------------------------------------

    public function test_report_page_as_of_date_and_customer_filter(): void
    {
        $a = $this->customer('Alpha');
        $b = $this->customer('Beta');
        $this->invoice($a, 100, '2026-11-01', '2026-11-10');
        $this->invoice($b, 200, '2026-12-20', '2026-12-30');

        $this->get(route('reports.ar-aging', ['as_of' => '2026-11-30']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/ARAging')
                ->where('filters.as_of', '2026-11-30')
                ->where('report.grand_total', 100)
                ->has('report.customers', 1)
                ->where('report.customers.0.name', 'Alpha')
                ->where('report.customers.0.buckets.1_30', 100)
                ->has('report.customers.0.invoices', 1));

        $this->get(route('reports.ar-aging', ['customer_id' => $b->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.grand_total', 300 - 100)
                ->where('report.customers.0.name', 'Beta')
                ->where('filters.customer_id', $b->id));

        $this->get(route('reports.ar-aging', ['as_of' => 'not-a-date']))->assertSessionHasErrors('as_of');
    }

    public function test_exports_match_the_screen(): void
    {
        $a = $this->customer('Alpha');
        $inv = $this->invoice($a, 1000, '2026-10-01', '2026-10-31');
        $this->receipt($a, 400, '2026-11-01', [$inv->id => 300]); // 100 unapplied
        $this->invoice($this->customer('Beta'), 50.25, '2026-12-30', '2027-01-29');

        $screen = $this->ledger->aging(null, now());

        // Excel: one row per customer + total; same figures.
        $rows = (new ARAgingExport([], 'Test Co', now()->toDateString()))->collection();
        $this->assertCount(3, $rows);
        $this->assertSame(['Alpha', '0.00', '0.00', '0.00', '700.00', '0.00', '-100.00', '600.00'], $rows[0]);
        $this->assertSame(['Beta', '50.25', '0.00', '0.00', '0.00', '0.00', '0.00', '50.25'], $rows[1]);
        $this->assertSame(number_format($screen['grand_total'], 2), $rows[2][7]);

        Excel::fake();
        $this->get(route('reports.ar-aging', ['format' => 'excel', 'as_of' => '2026-12-31']))->assertOk();
        Excel::assertDownloaded('ar-aging-2026-12-31.xlsx');

        $csv = $this->get(route('reports.ar-aging', ['format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Unapplied credits', $csv);
        $this->assertStringContainsString($inv->number, $csv);

        $this->get(route('reports.ar-aging', ['format' => 'pdf']))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    // ---- helpers ----------------------------------------------------------------------------------

    private function customer(string $name = 'Ali Trading'): Customer
    {
        return Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => $name]);
    }

    private function invoice(Customer $c, string|float $total, string $date, ?string $due = 'same', string $status = 'posted', ?string $number = null): Invoice
    {
        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'number' => $number ?? 'INV-'.(++$this->seq),
            'status' => $status,
            'date' => $date,
            'due_date' => $due === 'same' ? $date : $due,
            'subtotal' => $total,
            'total' => $total,
            'outstanding_amount' => $total,
        ]);
    }

    /** @param  array<int, float|int>  $allocations  invoice id => amount */
    private function receipt(Customer $c, string|float $amount, string $date, array $allocations, string $status = 'posted', ?string $number = null): Receipt
    {
        $receipt = Receipt::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'number' => $number ?? 'RC-AUTO-'.(++$this->seq),
            'date' => $date,
            'amount' => $amount,
            'payment_method' => 'bank_transfer',
            'status' => $status,
        ]);
        foreach ($allocations as $invoiceId => $value) {
            ReceiptAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $invoiceId, 'amount' => $value]);
        }

        return $receipt;
    }

    private function creditNote(Customer $c, float $total, string $date, ?Invoice $invoice = null, string $status = 'posted', ?string $number = null): CreditNote
    {
        return CreditNote::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'invoice_id' => $invoice?->id,
            'number' => $number ?? 'CN-AUTO-'.(++$this->seq),
            'date' => $date,
            'subtotal' => $total,
            'total' => $total,
            'status' => $status,
        ]);
    }
}
