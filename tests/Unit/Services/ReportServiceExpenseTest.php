<?php

namespace Tests\Unit\Services;

use App\Models\Tenant;
use App\Services\ReportService;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReportServiceExpenseTest extends TestCase
{
    public function test_profit_and_loss_includes_direct_expenses_without_double_counting_linked_journals(): void
    {
        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->softDeletes();
        });
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id')->nullable();
        });
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('expense_category_id')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->date('date');
            $table->string('status');
            $table->decimal('amount', 15, 2);
            $table->softDeletes();
        });
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->date('date');
            $table->string('status');
            $table->softDeletes();
        });
        Schema::create('journal_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('journal_entry_id');
            $table->unsignedBigInteger('account_id');
            $table->string('type');
            $table->decimal('amount', 15, 2);
        });

        TenantContext::setTenant((new Tenant())->forceFill(['id' => 1]));
        try {
            DB::table('chart_of_accounts')->insert(['id' => 10, 'tenant_id' => 1, 'code' => '5100', 'name' => 'General Expense', 'type' => 'expense']);
            DB::table('expense_categories')->insert(['id' => 20, 'tenant_id' => 1, 'account_id' => 10]);
            DB::table('journal_entries')->insert(['id' => 30, 'tenant_id' => 1, 'date' => '2026-12-08', 'status' => 'posted']);
            DB::table('journal_lines')->insert(['journal_entry_id' => 30, 'account_id' => 10, 'type' => 'debit', 'amount' => 300]);
            DB::table('expenses')->insert([
                ['tenant_id' => 1, 'expense_category_id' => 20, 'journal_entry_id' => null, 'date' => '2026-12-08', 'status' => 'posted', 'amount' => 500],
                ['tenant_id' => 1, 'expense_category_id' => 20, 'journal_entry_id' => 30, 'date' => '2026-12-08', 'status' => 'posted', 'amount' => 300],
                ['tenant_id' => 1, 'expense_category_id' => 20, 'journal_entry_id' => null, 'date' => '2026-12-08', 'status' => 'draft', 'amount' => 70],
            ]);

            $report = (new ReportService())->profitAndLoss(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

            $this->assertEquals(800, $report['expenses']['total']);
            $this->assertEquals(-800, $report['net_profit']);
        } finally {
            TenantContext::clear();
        }
    }
}
