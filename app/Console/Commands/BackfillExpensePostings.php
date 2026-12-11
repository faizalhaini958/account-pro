<?php

namespace App\Console\Commands;

use App\Exceptions\DocumentStateException;
use App\Exceptions\MissingGlAccountException;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\Tenant;
use App\Services\Posting\Rules\ExpensePostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * P2-11: post a journal entry for every posted expense saved before expenses
 * reached the GL (status posted, no journal_entry_id). Each entry is dated on the
 * expense date: Dr the category's account / Cr the bank's GL account or Cash in Hand.
 *
 * Expenses that cannot be posted (category without a GL account, bank account not
 * linked, no payment account) are listed and skipped; fix them and re-run.
 *
 * Dry run by default. --apply writes, keeps a report file of the entries created
 * in storage/app/repairs and logs one audit row per tenant. Safe to re-run.
 *
 * Ships together with the removal of the "direct expenses" block in ReportService:
 * after the deploy the P&L reads only the GL, so run this with --apply right away.
 */
class BackfillExpensePostings extends Command
{
    protected $signature = 'accounting:backfill-expense-postings
        {--tenant= : Only this tenant id}
        {--apply : Write the journal entries (default is a dry run)}';

    protected $description = 'Post GL journal entries for posted expenses that have none (dry run by default)';

    public function handle(PostingService $postingService, ExpensePostingRule $rule): int
    {
        $apply = (bool) $this->option('apply');
        $summary = [];
        $skipped = [];
        $created = [];
        $failed = false;

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        foreach ($tenants as $tenant) {
            TenantContext::setTenant($tenant);

            $postable = [];
            $total = '0.00';
            $skippedTotal = '0.00';
            $skippedCount = 0;

            $this->unposted($tenant->id)->each(function (Expense $expense) use ($rule, $tenant, &$postable, &$total, &$skipped, &$skippedTotal, &$skippedCount) {
                try {
                    $rule->getJournalLines($expense);
                    $postable[] = $expense->id;
                    $total = bcadd($total, (string) $expense->amount, 2);
                } catch (DocumentStateException|MissingGlAccountException $e) {
                    $skipped[] = [$tenant->id, $expense->number, $expense->date->toDateString(), $expense->amount, $e->getMessage()];
                    $skippedTotal = bcadd($skippedTotal, (string) $expense->amount, 2);
                    $skippedCount++;
                }
            });

            if ($postable === [] && $skippedCount === 0) {
                continue;
            }

            $summary[] = [$tenant->id, $tenant->name, count($postable), $total, $skippedCount, $skippedTotal];

            if (! $apply || $postable === []) {
                continue;
            }

            try {
                $rows = DB::transaction(function () use ($tenant, $postable, $total, $skippedCount, $postingService, $rule) {
                    $rows = [];

                    foreach ($postable as $id) {
                        // Re-check under lock: another run or a user edit may have posted it already.
                        $expense = Expense::whereKey($id)->lockForUpdate()->first();
                        if (! $expense || $expense->status !== 'posted' || $expense->journal_entry_id) {
                            continue;
                        }

                        $expense->load(['category', 'bankAccount']);
                        $entry = $postingService->post($expense, $rule);

                        $expense->timestamps = false;
                        $expense->forceFill(['journal_entry_id' => $entry->id])->saveQuietly();

                        $rows[] = [
                            'tenant_id' => $tenant->id,
                            'expense_id' => $expense->id,
                            'expense_number' => $expense->number,
                            'journal_entry_id' => $entry->id,
                            'journal_entry_number' => $entry->number,
                            'date' => $expense->date->toDateString(),
                            'amount' => (string) $expense->amount,
                        ];
                    }

                    AuditLog::create([
                        'tenant_id' => $tenant->id,
                        'user_id' => null,
                        'action' => 'expense_posting_backfill',
                        'model_type' => Tenant::class,
                        'model_id' => $tenant->id,
                        'new_values' => [
                            'expenses_posted' => count($rows),
                            'total' => $total,
                            'skipped' => $skippedCount,
                            'journal_entry_ids' => array_column($rows, 'journal_entry_id'),
                            'command' => 'accounting:backfill-expense-postings',
                        ],
                    ]);

                    return $rows;
                });

                array_push($created, ...$rows);
            } catch (Throwable $e) {
                $failed = true;
                $this->error("Tenant {$tenant->id}: {$e->getMessage()} — nothing written for this tenant.");
            }
        }

        TenantContext::clear();

        if ($summary === []) {
            $this->info('Every posted expense already has a journal entry.');

            return self::SUCCESS;
        }

        $this->table(['tenant', 'name', 'to post', 'total', 'skipped', 'skipped total'], $summary);

        if ($skipped !== []) {
            $this->warn('Skipped (cannot be posted until fixed):');
            $this->table(['tenant', 'expense', 'date', 'amount', 'reason'], $skipped);
        }

        if (! $apply) {
            $this->warn('Dry run only. Back up the database, then re-run with --apply.');

            return self::SUCCESS;
        }

        $this->info(count($created).' journal entr'.(count($created) === 1 ? 'y' : 'ies').' created.');

        if ($created !== []) {
            $dir = storage_path('app/repairs');
            is_dir($dir) || mkdir($dir, 0755, true);
            $path = $dir.'/backfill-expense-postings-'.now()->format('Ymd-His').'.json';
            file_put_contents($path, json_encode($created, JSON_PRETTY_PRINT));
            $this->info("Entries created are listed in {$path} (to undo: delete those journal entries and clear expenses.journal_entry_id).");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Posted expenses of the tenant that have no journal entry yet. */
    private function unposted(int $tenantId)
    {
        return Expense::with(['category', 'bankAccount'])
            ->where('tenant_id', $tenantId)
            ->where('status', 'posted')
            ->whereNull('journal_entry_id')
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }
}
