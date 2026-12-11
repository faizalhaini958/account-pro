<?php

namespace Tests\Unit\Services;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Services\ReportService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** P2-03: signs by normal balance, cost of sales, P&L = balance sheet, one query for balances. */
class ReportMathsTest extends TestCase
{
    use RefreshDatabase;

    private ReportService $reports;

    protected function setUp(): void
    {
        parent::setUp();

        TenantContext::setTenant(Tenant::factory()->create());
        $this->reports = app(ReportService::class);

        $this->je([['1102', 'debit', 10000], ['3100', 'credit', 10000]]);   // capital
        $this->je([['1110', 'debit', 3000], ['4100', 'credit', 3000]]);     // sale on credit
    }

    public function test_drawings_reduce_equity_and_the_balance_sheet_balances(): void
    {
        $this->je([['3300', 'debit', 500], ['1102', 'credit', 500]]);

        $bs = $this->reports->balanceSheet($this->asOf());

        $this->assertEquals(-500, $this->row($bs['equity'], '3300'));
        $this->assertEquals(12500, $bs['assets']['total']);
        $this->assertEquals(12500, $bs['equity']['total'], '10000 capital − 500 drawings + 3000 profit');
        $this->assertSame(0.0, (float) $bs['difference']);
        $this->assertTrue($bs['balanced']);
    }

    public function test_accumulated_depreciation_reduces_total_assets(): void
    {
        $this->je([['6290', 'debit', 200], ['1210', 'credit', 200]]);

        $bs = $this->reports->balanceSheet($this->asOf());

        $this->assertEquals(-200, $this->row($bs['assets'], '1210'));
        $this->assertEquals(12800, $bs['assets']['total']);
        $this->assertTrue($bs['balanced']);
    }

    public function test_cogs_and_freight_are_cost_of_sales_and_count_in_retained_earnings(): void
    {
        $this->je([['5100', 'debit', 1000], ['1120', 'credit', 1000]]);
        $this->je([['5200', 'debit', 150], ['1102', 'credit', 150]]);
        $this->je([['6200', 'debit', 400], ['1102', 'credit', 400]]);

        $pl = $this->reports->profitAndLoss($this->periodStart(), $this->asOf());

        $this->assertEquals(1150, $pl['cost_of_sales']['total']);
        $this->assertEquals(1850, $pl['gross_profit']);
        $this->assertEquals(400, $pl['expenses']['total']);
        $this->assertEquals(1450, $pl['net_profit']);

        $bs = $this->reports->balanceSheet($this->asOf());
        $this->assertEquals($pl['net_profit'], $bs['retained_earnings'], 'P&L profit = balance sheet profit');
        $this->assertTrue($bs['balanced']);
    }

    public function test_sales_returns_show_as_negative_revenue(): void
    {
        $this->je([['4900', 'debit', 300], ['1110', 'credit', 300]]);

        $pl = $this->reports->profitAndLoss($this->periodStart(), $this->asOf());

        $this->assertEquals(-300, $this->row($pl['income'], '4900'));
        $this->assertEquals(2700, $pl['income']['total']);
    }

    public function test_overdrawn_bank_is_a_negative_asset(): void
    {
        $this->je([['6200', 'debit', 12000], ['1102', 'credit', 12000]]);

        $bs = $this->reports->balanceSheet($this->asOf());

        $this->assertEquals(-2000, $this->row($bs['assets'], '1102'));
        $this->assertTrue($bs['balanced']);
    }

    public function test_drafts_void_and_future_entries_are_ignored(): void
    {
        $this->je([['1102', 'debit', 999], ['4100', 'credit', 999]], status: 'draft');
        $this->je([['1102', 'debit', 999], ['4100', 'credit', 999]], status: 'void');
        $this->je([['1102', 'debit', 999], ['4100', 'credit', 999]], date: '2027-01-05');

        $pl = $this->reports->profitAndLoss($this->periodStart(), $this->asOf());

        $this->assertEquals(3000, $pl['income']['total']);
    }

    public function test_balance_sheet_uses_a_handful_of_queries(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->reports->balanceSheet($this->asOf());

        $this->assertLessThanOrEqual(5, count(DB::getQueryLog()));
    }

    private function je(array $lines, string $status = 'posted', string $date = '2026-06-30'): void
    {
        static $n = 0;
        $entry = JournalEntry::create([
            'number' => 'T-'.(++$n).'-'.uniqid(), 'date' => $date, 'status' => $status, 'description' => 'test',
        ]);
        foreach ($lines as [$code, $type, $amount]) {
            JournalLine::create([
                'journal_entry_id' => $entry->id,
                'account_id' => ChartOfAccount::where('code', $code)->value('id'),
                'type' => $type,
                'amount' => $amount,
            ]);
        }
    }

    private function row(array $section, string $code): ?float
    {
        $row = collect($section['accounts'])->firstWhere('account_code', $code);

        return $row ? (float) $row['amount'] : null;
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse('2026-01-01');
    }

    private function asOf(): Carbon
    {
        return Carbon::parse('2026-12-31');
    }
}
