<?php

namespace Tests\Concerns;

use App\Models\Tenant;
use App\Services\ReportService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * P4-07: the "books balance" invariant, checked after every test of a class that uses this trait.
 *
 *  - every journal entry balances (Σ debit = Σ credit), whatever its status;
 *  - per company, posted debits = posted credits;
 *  - per company, the balance sheet difference is 0 (as of a far-future date).
 *
 * Use it in accounting feature tests. A test that deliberately builds unbalanced data can opt out
 * with $this->skipBooksBalanceCheck = true.
 */
trait AssertsBooksBalance
{
    protected bool $skipBooksBalanceCheck = false;

    /**
     * Runs before the framework tears the application down (an #[After] hook would run too late).
     * Skipped when the test already failed, so its own message is the one reported.
     */
    protected function tearDown(): void
    {
        $this->checkBooksBalance();

        parent::tearDown();
    }

    /** Classes with their own tearDown() call this first. */
    protected function checkBooksBalance(): void
    {
        if (! $this->skipBooksBalanceCheck && ! $this->status()->isFailure() && ! $this->status()->isError()
            && $this->app !== null) {
            $this->assertBooksBalance();
        }
    }

    protected function assertBooksBalance(): void
    {
        $unbalancedEntries = DB::table('journal_lines')
            ->select('journal_entry_id')
            ->selectRaw("ROUND(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 2) AS diff")
            ->groupBy('journal_entry_id')
            ->havingRaw("ROUND(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 2) <> 0")
            ->pluck('diff', 'journal_entry_id')
            ->all();

        $this->assertSame([], $unbalancedEntries, 'Journal entries whose debits and credits differ (entry id => difference)');

        $tenantIds = DB::table('journal_entries')->distinct()->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            $posted = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_entries.tenant_id', $tenantId)
                ->where('journal_entries.status', 'posted')
                ->whereNull('journal_entries.deleted_at')
                ->selectRaw("ROUND(COALESCE(SUM(CASE WHEN journal_lines.type = 'debit' THEN journal_lines.amount ELSE -journal_lines.amount END), 0), 2) AS diff")
                ->value('diff');

            $this->assertEquals(0, (float) $posted, "Company {$tenantId}: posted debits and credits differ by {$posted}");

            $tenant = Tenant::withTrashed()->find($tenantId);
            if ($tenant) {
                $sheet = TenantContext::run($tenant, fn () => app(ReportService::class)->balanceSheet(now()->addYears(5)));
                $this->assertEquals(0, (float) $sheet['difference'], "Company {$tenantId}: balance sheet is out by {$sheet['difference']}");
            }
        }
    }
}
