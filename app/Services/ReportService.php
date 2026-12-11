<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ReportService
{
    /** Account types whose balance is naturally a debit. Everything else is credit-normal. */
    private const DEBIT_NORMAL = ['asset', 'expense', 'cogs'];

    /**
     * Profit & loss for a period (P2-03).
     *
     * Revenue (income) − Cost of Sales (cogs) = Gross Profit; − Operating Expenses = Net Profit.
     * Amounts carry their natural sign: a contra account such as 4900 Sales Returns shows
     * as a negative inside Revenue.
     */
    public function profitAndLoss(Carbon $startDate, Carbon $endDate): array
    {
        $accounts = $this->accounts();
        $balances = $this->balances($startDate->toDateString(), $endDate->toDateString());
        $directExpenses = $this->directExpenses($startDate->toDateString(), $endDate->toDateString());

        $income = $this->section($accounts->where('type', 'income'), $balances);
        $costOfSales = $this->section($accounts->where('type', 'cogs'), $balances);
        $expenses = $this->section($accounts->where('type', 'expense'), $balances, $directExpenses);

        $grossProfit = round($income['total'] - $costOfSales['total'], 2);

        return [
            'period' => [
                'start' => $startDate->format('Y-m-d'),
                'end' => $endDate->format('Y-m-d'),
            ],
            'income' => $income,
            'cost_of_sales' => $costOfSales,
            'gross_profit' => $grossProfit,
            'expenses' => $expenses,
            'net_profit' => round($grossProfit - $expenses['total'], 2),
        ];
    }

    /**
     * Balance sheet as of a date (P2-03): Assets = Liabilities + Equity, where equity
     * includes retained earnings (all profit to date, same maths as the P&L).
     */
    public function balanceSheet(Carbon $asOfDate): array
    {
        $accounts = $this->accounts();
        $balances = $this->balances(null, $asOfDate->toDateString());

        $assets = $this->section($accounts->where('type', 'asset'), $balances);
        $liabilities = $this->section($accounts->where('type', 'liability'), $balances);
        $equity = $this->section($accounts->where('type', 'equity'), $balances);

        $retainedEarnings = $this->profitFromBalances($accounts, $balances, $this->directExpenses(null, $asOfDate->toDateString()));
        if (round($retainedEarnings, 2) != 0) {
            $equity['accounts'][] = [
                'account_code' => 'RE',
                'account_name' => 'Retained Earnings',
                'amount' => $retainedEarnings,
            ];
            $equity['total'] = round($equity['total'] + $retainedEarnings, 2);
        }

        $liabilitiesAndEquity = round($liabilities['total'] + $equity['total'], 2);
        $difference = round($assets['total'] - $liabilitiesAndEquity, 2);

        return [
            'as_of_date' => $asOfDate->format('Y-m-d'),
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'retained_earnings' => $retainedEarnings,
            'total_liabilities_and_equity' => $liabilitiesAndEquity,
            // Must be 0. Non-zero means something posts outside the ledger (e.g. direct expenses before P2-11).
            'difference' => $difference,
            'balanced' => $difference == 0,
        ];
    }

    /**
     * Trial balance as of a date: one row per account with a non-zero balance,
     * shown in the debit or credit column.
     */
    public function trialBalance(Carbon $asOfDate): array
    {
        $accounts = $this->accounts();
        $balances = $this->balances(null, $asOfDate->toDateString());

        $rows = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach ($accounts as $account) {
            $row = $balances->get($account->id);
            $net = $row ? round((float) $row->dr - (float) $row->cr, 2) : 0.0;
            if ($net == 0) {
                continue;
            }

            $debit = $net > 0 ? $net : 0;
            $credit = $net < 0 ? -$net : 0;
            $rows[] = [
                'account_code' => $account->code,
                'account_name' => $account->name,
                'account_type' => $account->type,
                'debit' => $debit,
                'credit' => $credit,
            ];
            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        return [
            'as_of_date' => $asOfDate->format('Y-m-d'),
            'accounts' => $rows,
            'total_debit' => round($totalDebit, 2),
            'total_credit' => round($totalCredit, 2),
            'balanced' => round($totalDebit - $totalCredit, 2) == 0,
        ];
    }

    /**
     * All accounts of the tenant, ordered by code. Soft-deleted accounts are included so
     * their posted lines still count (the books must balance).
     */
    private function accounts(): Collection
    {
        return ChartOfAccount::withTrashed()->orderBy('code')->get(['id', 'code', 'name', 'type']);
    }

    /**
     * Debit and credit totals per account for posted entries in a date range, in ONE query.
     *
     * @return Collection<int, object{account_id:int, dr:string, cr:string}>
     */
    private function balances(?string $from, string $to): Collection
    {
        return JournalLine::query()
            ->join('journal_entries as je', 'je.id', '=', 'journal_lines.journal_entry_id')
            ->where('je.tenant_id', TenantContext::getTenantId())
            ->where('je.status', 'posted')
            ->whereNull('je.deleted_at')
            ->when($from, fn ($q) => $q->where('je.date', '>=', $from))
            ->where('je.date', '<=', $to)
            ->groupBy('journal_lines.account_id')
            ->selectRaw("journal_lines.account_id,
                SUM(CASE WHEN journal_lines.type = 'debit' THEN journal_lines.amount ELSE 0 END) AS dr,
                SUM(CASE WHEN journal_lines.type = 'credit' THEN journal_lines.amount ELSE 0 END) AS cr")
            ->toBase()
            ->get()
            ->keyBy('account_id');
    }

    /** Balance in the account's natural direction (no abs(): contra accounts go negative). */
    private function natural(object $account, ?object $row): float
    {
        if (! $row) {
            return 0.0;
        }

        return in_array($account->type, self::DEBIT_NORMAL, true)
            ? round((float) $row->dr - (float) $row->cr, 2)
            : round((float) $row->cr - (float) $row->dr, 2);
    }

    /**
     * @param  Collection<int, float>|null  $extra  amounts per account id added on top (direct expenses)
     */
    private function section(Collection $accounts, Collection $balances, ?Collection $extra = null): array
    {
        $rows = [];
        $total = 0.0;

        foreach ($accounts as $account) {
            $amount = round($this->natural($account, $balances->get($account->id)) + (float) ($extra?->get($account->id) ?? 0), 2);
            if ($amount == 0) {
                continue;
            }
            $rows[] = ['account_code' => $account->code, 'account_name' => $account->name, 'amount' => $amount];
            $total += $amount;
        }

        // Direct expenses whose category has no (expense) account mapping.
        if ($extra) {
            $known = $accounts->pluck('id')->map(fn ($id) => (string) $id)->all();
            $unmapped = round($extra->reject(fn ($amount, $accountId) => in_array((string) $accountId, $known, true))->sum(), 2);
            if ($unmapped != 0) {
                $rows[] = ['account_code' => 'UNMAPPED', 'account_name' => 'Expenses without an account mapping', 'amount' => $unmapped];
                $total += $unmapped;
            }
        }

        return ['accounts' => $rows, 'total' => round($total, 2)];
    }

    /** Income − cost of sales − expenses (incl. direct expenses), all from one balance set. */
    private function profitFromBalances(Collection $accounts, Collection $balances, Collection $directExpenses): float
    {
        $sum = fn (string $type) => $accounts->where('type', $type)->sum(fn ($a) => $this->natural($a, $balances->get($a->id)));

        return round($sum('income') - $sum('cogs') - $sum('expense') - (float) $directExpenses->sum(), 2);
    }

    /**
     * Expenses saved as "posted" without a journal entry (pre-P2-11 data), per account id.
     * Counted in the P&L AND in retained earnings so both agree. Remove once the
     * expense backfill (P2-11) has run.
     *
     * @return Collection<int|string, float>
     */
    private function directExpenses(?string $from, string $to): Collection
    {
        return Expense::query()
            ->leftJoin('expense_categories', function ($join) {
                $join->on('expense_categories.id', '=', 'expenses.expense_category_id')
                    ->on('expense_categories.tenant_id', '=', 'expenses.tenant_id');
            })
            ->where('expenses.status', 'posted')
            ->whereNull('expenses.journal_entry_id')
            ->when($from, fn ($q) => $q->where('expenses.date', '>=', $from))
            ->where('expenses.date', '<=', $to)
            ->selectRaw('expense_categories.account_id as account_id, SUM(expenses.amount) as total')
            ->groupBy('expense_categories.account_id')
            ->pluck('total', 'account_id')
            ->map(fn ($v) => (float) $v);
    }

    /**
     * Get AR Aging Report
     * 
     * @return array
     */
    public function arAging(): array
    {
        $invoices = \App\Models\Invoice::issued() // P2-04: drafts are not receivables
            ->where('outstanding_amount', '>', 0)
            ->with('customer')
            ->get();
        
        $aging = [
            'current' => [],
            '1_30' => [],
            '31_60' => [],
            '61_90' => [],
            'over_90' => [],
        ];
        
        $totals = [
            'current' => 0,
            '1_30' => 0,
            '31_60' => 0,
            '61_90' => 0,
            'over_90' => 0,
        ];
        
        foreach ($invoices as $invoice) {
            // Whole days (Carbon 3 returns fractions); negative = overdue.
            $daysOverdue = (int) round(now()->startOfDay()->diffInDays($invoice->due_date->copy()->startOfDay(), false));
            $category = $this->getAgingCategory($daysOverdue);
            
            $aging[$category][] = [
                'invoice_number' => $invoice->number, // assuming number column based on prev context
                'customer' => $invoice->customer->name,
                'date' => $invoice->date->format('Y-m-d'),
                'due_date' => $invoice->due_date->format('Y-m-d'),
                'amount' => $invoice->outstanding_amount,
                'days_overdue' => max(0, -$daysOverdue),
            ];
            
            $totals[$category] += $invoice->outstanding_amount;
        }
        
        return [
            'aging' => $aging,
            'totals' => $totals,
            'grand_total' => array_sum($totals),
        ];
    }

    /**
     * Determine aging category
     * 
     * @param int $daysOverdue
     * @return string
     */
    protected function getAgingCategory(int $daysOverdue): string
    {
        if ($daysOverdue >= 0) {
            return 'current';
        } elseif ($daysOverdue >= -30) {
            return '1_30';
        } elseif ($daysOverdue >= -60) {
            return '31_60';
        } elseif ($daysOverdue >= -90) {
            return '61_90';
        } else {
            return 'over_90';
        }
    }

    /**
     * Get AP Aging Report
     * 
     * @return array
     */
    public function apAging(): array
    {
        $invoices = \App\Models\PurchaseInvoice::whereIn('status', ['posted', 'partial'])
            ->where('outstanding_amount', '>', 0)
            ->with('supplier')
            ->get();
        
        $aging = [
            'current' => [],
            '1_30' => [],
            '31_60' => [],
            '61_90' => [],
            'over_90' => [],
        ];
        
        $totals = [
            'current' => 0,
            '1_30' => 0,
            '31_60' => 0,
            '61_90' => 0,
            'over_90' => 0,
        ];
        
        foreach ($invoices as $invoice) {
            // Whole days (Carbon 3 returns fractions); negative = overdue.
            $daysOverdue = (int) round(now()->startOfDay()->diffInDays($invoice->due_date->copy()->startOfDay(), false));
            $category = $this->getAgingCategory($daysOverdue);
            
            $aging[$category][] = [
                'invoice_number' => $invoice->number,
                'supplier' => $invoice->supplier->name,
                'date' => $invoice->date->format('Y-m-d'),
                'due_date' => $invoice->due_date->format('Y-m-d'),
                'amount' => $invoice->outstanding_amount,
                'days_overdue' => max(0, -$daysOverdue),
            ];
            
            $totals[$category] += $invoice->outstanding_amount;
        }
        
        return [
            'aging' => $aging,
            'totals' => $totals,
            'grand_total' => array_sum($totals),
        ];
    }

    /**
     * Get Inventory Valuation Report
     * 
     * @return array
     */
    public function inventoryValuation(): array
    {
        $inventoryService = app(\App\Services\InventoryService::class);
        $valuation = $inventoryService->getTotalValuation();
        
        return $valuation;
    }
}
