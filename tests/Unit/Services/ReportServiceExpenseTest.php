<?php

namespace Tests\Unit\Services;

use App\Models\Tenant;
use App\Services\ReportService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportServiceExpenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_profit_and_loss_includes_direct_expenses_without_double_counting_linked_journals(): void
    {
        $tenant = Tenant::factory()->create();
        $tid = $tenant->id;
        TenantContext::setTenant($tenant);
        try {
            DB::table('chart_of_accounts')->insert(['id' => 9010, 'tenant_id' => $tid, 'code' => '5999', 'name' => 'General Expense', 'type' => 'expense']);
            DB::table('expense_categories')->insert(['id' => 9020, 'tenant_id' => $tid, 'name' => 'General', 'account_id' => 9010]);
            DB::table('journal_entries')->insert(['id' => 9030, 'tenant_id' => $tid, 'number' => 'JE-1', 'date' => '2026-12-08', 'status' => 'posted']);
            DB::table('journal_lines')->insert(['journal_entry_id' => 9030, 'account_id' => 9010, 'type' => 'debit', 'amount' => 300]);
            DB::table('expenses')->insert([
                ['tenant_id' => $tid, 'expense_category_id' => 9020, 'journal_entry_id' => null, 'date' => '2026-12-08', 'status' => 'posted', 'amount' => 500, 'number' => 'EXP-'.uniqid(), 'description' => 'x', 'payment_method' => 'cash'],
                ['tenant_id' => $tid, 'expense_category_id' => 9020, 'journal_entry_id' => 9030, 'date' => '2026-12-08', 'status' => 'posted', 'amount' => 300, 'number' => 'EXP-'.uniqid(), 'description' => 'x', 'payment_method' => 'cash'],
                ['tenant_id' => $tid, 'expense_category_id' => 9020, 'journal_entry_id' => null, 'date' => '2026-12-08', 'status' => 'draft', 'amount' => 70, 'number' => 'EXP-'.uniqid(), 'description' => 'x', 'payment_method' => 'cash'],
            ]);

            $report = (new ReportService())->profitAndLoss(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

            $this->assertEquals(800, $report['expenses']['total']);
            $this->assertEquals(-800, $report['net_profit']);
        } finally {
            TenantContext::clear();
        }
    }
}
