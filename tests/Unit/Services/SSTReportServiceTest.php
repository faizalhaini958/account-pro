<?php

namespace Tests\Unit\Services;

use App\Models\CashTransaction;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\CashTransactionPostingRule;
use App\Services\PostingService;
use App\Services\ReportService;
use App\Services\SSTReportService;
use App\Services\SSTService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** P2-04 + P2-05 */
class SSTReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['sst_enabled' => true]);
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);

        $six = $this->invoice([[1000, 6]]);                // SST 60
        $this->invoice([[500, 8], [200, 6]]);               // SST 40 + 12
        $this->invoice([[9999, 6]], post: false);           // draft: ignored
        $this->cashSale(300, 18);                           // 6 % cash sale

        $cn = CreditNote::create([
            'tenant_id' => $this->tenant->id, 'customer_id' => $six->customer_id, 'invoice_id' => $six->id,
            'number' => 'CN-T-1', 'date' => '2026-12-05', 'subtotal' => 100, 'tax_amount' => 6, 'total' => 106, 'status' => 'draft',
        ]);
        $cn->items()->create(['description' => 'return', 'quantity' => 1, 'unit_price' => 100, 'tax_percent' => 6, 'tax_amount' => 6, 'total' => 106]);
        $this->post(route('sales.credit-notes.post', $cn))->assertSessionHas('success');
    }

    public function test_output_tax_by_rate_includes_cash_sales_and_subtracts_credit_notes(): void
    {
        $report = app(SSTReportService::class)->getSSTSummary(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $byRate = collect($report['sales']['by_rate'])->keyBy(fn ($r) => (string) (float) $r['rate']);

        // 6 %: invoices 60 + 12, cash sale 18, credit note −6.
        $this->assertEquals(90, $byRate['6']['tax']);
        $this->assertEquals(6, $byRate['6']['credit_note_tax']);
        $this->assertEquals(84, $byRate['6']['net_tax']);
        $this->assertEquals(1400, $byRate['6']['taxable_amount'], '1000 + 200 + 300 − 100');
        // 8 %: one line.
        $this->assertEquals(40, $byRate['8']['net_tax']);
        $this->assertEquals(500, $byRate['8']['taxable_amount']);

        $this->assertEquals(130, $report['sales']['total_sst']);
        $this->assertEquals(6, $report['credit_notes']['total_sst']);
        $this->assertEquals(124, $report['summary']['net_sst_payable']);
        $this->assertSame(3, $report['sales']['transaction_count'], 'two issued invoices + one cash sale; the draft is excluded');
    }

    public function test_gl_cross_check_has_no_difference(): void
    {
        $report = app(SSTReportService::class)->getSSTSummary(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

        $this->assertEquals(124, $report['gl_check']['gl_output_tax']);
        $this->assertEquals(0, $report['gl_check']['difference']);
    }

    public function test_summary_page_renders(): void
    {
        $this->withoutVite();

        $this->get(route('reports.sst-summary', ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/SSTSummary')->where('report.summary.net_sst_payable', 124)->etc());
    }

    public function test_drafts_are_excluded_from_ar_aging_sales_report_and_sst_payable(): void
    {
        $aging = app(ReportService::class)->arAging();
        $this->assertEquals(1000 + 60 - 106 + 700 + 52, $aging['grand_total'], 'issued invoices only, net of the credit note');

        $this->get(route('reporting.sales', ['start_date' => '2026-12-01', 'end_date' => '2026-12-31']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('summary.invoice_count', 2)->etc());

        $payable = app(SSTService::class)->getSSTPayable(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
        $this->assertEquals(106, $payable['output_tax'], 'invoice SST 112 − credit note 6; draft excluded');
    }

    private function invoice(array $lines, bool $post = true): Invoice
    {
        $subtotal = array_sum(array_column($lines, 0));
        $tax = array_sum(array_map(fn ($l) => round($l[0] * $l[1] / 100, 2), $lines));
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'date' => '2026-12-03', 'status' => 'draft',
            'subtotal' => $subtotal, 'tax_amount' => $tax, 'total' => $subtotal + $tax,
        ]);
        foreach ($lines as [$net, $rate]) {
            $lineTax = round($net * $rate / 100, 2);
            $invoice->items()->create(['description' => 'x', 'quantity' => 1, 'unit_price' => $net, 'tax_percent' => $rate, 'tax_amount' => $lineTax, 'total' => $net + $lineTax]);
        }
        if ($post) {
            $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');
        }

        return $invoice;
    }

    private function cashSale(float $amount, float $tax): void
    {
        $sale = CashTransaction::create([
            'tenant_id' => $this->tenant->id, 'number' => 'CS-T-1', 'type' => 'cash_sale', 'date' => '2026-12-04',
            'description' => 'walk-in', 'amount' => $amount, 'tax_amount' => $tax, 'total' => $amount + $tax,
            'payment_method' => 'cash', 'status' => 'posted',
        ]);
        app(PostingService::class)->post($sale, new CashTransactionPostingRule(app(GLAccountResolver::class)));
    }
}
