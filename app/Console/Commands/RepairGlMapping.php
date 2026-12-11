<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P1-02: one-off reclassification of journal lines posted to the wrong accounts by
 * the old GL fallbacks.
 *
 * On the TenantObserver chart, 1200 is Fixed Assets and 2102 is Credit Card Payable,
 * but invoices and receipts were posted there as AR and SST. Lines are moved in
 * place (1200 → 1110, 2102 → 2110) so each entry stays in its original period.
 *
 * - Only system-generated entries that reference an Invoice or Receipt are touched,
 *   including their REV- reversals, so void pairs stay symmetrical.
 * - Receipts never post SST, so only their 1200 (AR) lines move; a receipt line on
 *   2102 is the bank side of a bank account linked to that account and stays.
 * - Dry run by default. --apply writes an undo file and an audit log per tenant.
 */
class RepairGlMapping extends Command
{
    protected $signature = 'accounting:repair-gl-mapping
        {--tenant= : Only this tenant id}
        {--apply : Write the changes (default is a dry run)}
        {--undo= : Path of an undo file from a previous --apply run, to move the lines back}';

    protected $description = 'Move invoice/receipt journal lines from 1200/2102 to AR 1110 / SST 2110 on the default chart (dry run by default)';

    private const WATCHED_CODES = ['1110', '1200', '2102', '2110'];

    public function handle(): int
    {
        if ($undo = $this->option('undo')) {
            return $this->undo($undo);
        }

        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        $undoRows = [];
        $touchedTenants = 0;

        foreach ($tenants as $tenant) {
            $result = $this->processTenant($tenant);
            if ($result === null) {
                continue;
            }
            if ($result === false) {
                return self::FAILURE;
            }
            if ($result !== []) {
                $touchedTenants++;
                array_push($undoRows, ...$result);
            }
        }

        if ($touchedTenants === 0) {
            $this->info('Nothing to fix.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn('Dry run only. Back up the database, then re-run with --apply.');

            return self::SUCCESS;
        }

        $path = $this->writeUndoFile($undoRows);
        $this->info("Done. Undo file: {$path}");

        return self::SUCCESS;
    }

    /**
     * @return array|false|null rows moved (empty if none), false on a guard failure, null if skipped
     */
    private function processTenant(Tenant $tenant): array|false|null
    {
        $accounts = DB::table('chart_of_accounts')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->whereIn('code', self::WATCHED_CODES)
            ->get(['id', 'code', 'name', 'subtype'])
            ->keyBy('code');

        // Only the TenantObserver chart has the mapping bug.
        if (($accounts['1200']->subtype ?? null) !== 'fixed_asset') {
            return null;
        }

        if (! isset($accounts['1110'], $accounts['2110'])) {
            $this->warn("Tenant {$tenant->id} ({$tenant->name}): 1110 or 2110 is missing; skipped, fix by hand.");

            return null;
        }

        $map = [$accounts['1200']->id => $accounts['1110']->id];
        if (isset($accounts['2102'])) {
            $map[$accounts['2102']->id] = $accounts['2110']->id;
        }

        $candidates = $this->candidateLines($tenant->id, $accounts);

        if ($candidates->isEmpty()) {
            return [];
        }

        // Guard: the filter must never pick up a manual journal.
        if ($candidates->contains(fn ($line) => ! $line->is_system_generated || $line->reference_type === null)) {
            $this->error("Tenant {$tenant->id}: a candidate line belongs to a manual journal entry. Aborting without changes.");

            return false;
        }

        $this->line('');
        $this->info("Tenant {$tenant->id} ({$tenant->name}): {$candidates->count()} line(s)");

        $this->table(
            ['from', 'to', 'lines', 'debit moved', 'credit moved'],
            $candidates->groupBy('account_id')->map(fn (Collection $lines, $accountId) => [
                $this->codeOf($accounts, $accountId),
                $this->codeOf($accounts, $map[$accountId]),
                $lines->count(),
                number_format($lines->where('type', 'debit')->sum('amount'), 2),
                number_format($lines->where('type', 'credit')->sum('amount'), 2),
            ])->values()->all()
        );

        $before = $this->balances($tenant->id, $accounts);
        $after = $before;
        foreach ($candidates as $line) {
            $signed = $line->type === 'debit' ? (float) $line->amount : -(float) $line->amount;
            $after[$this->codeOf($accounts, $line->account_id)] -= $signed;
            $after[$this->codeOf($accounts, $map[$line->account_id])] += $signed;
        }

        $this->table(
            ['account', 'balance before (Dr − Cr)', 'balance after'],
            collect(self::WATCHED_CODES)
                ->filter(fn ($code) => isset($accounts[$code]))
                ->map(fn ($code) => [
                    "{$code} {$accounts[$code]->name}",
                    number_format($before[$code], 2),
                    number_format($after[$code], 2),
                ])->values()->all()
        );

        $rows = $candidates->map(fn ($line) => [
            'tenant_id' => $tenant->id,
            'line_id' => $line->id,
            'old_account_id' => $line->account_id,
            'new_account_id' => $map[$line->account_id],
        ])->values()->all();

        if (! $this->option('apply')) {
            return $rows;
        }

        DB::transaction(function () use ($tenant, $rows, $before, $after) {
            foreach (collect($rows)->groupBy(fn ($r) => $r['old_account_id'].'>'.$r['new_account_id']) as $group) {
                DB::table('journal_lines')
                    ->whereIn('id', $group->pluck('line_id'))
                    ->where('account_id', $group->first()['old_account_id'])
                    ->update(['account_id' => $group->first()['new_account_id'], 'updated_at' => now()]);
            }

            AuditLog::create([
                'tenant_id' => $tenant->id,
                'user_id' => null,
                'action' => 'gl_mapping_repair',
                'model_type' => Tenant::class,
                'model_id' => $tenant->id,
                'old_values' => ['balances' => $before],
                'new_values' => [
                    'balances' => $after,
                    'lines_moved' => count($rows),
                    'command' => 'accounting:repair-gl-mapping',
                ],
            ]);
        });

        return $rows;
    }

    private function candidateLines(int $tenantId, Collection $accounts): Collection
    {
        $base = fn () => DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', $tenantId)
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.is_system_generated', true)
            ->select('journal_lines.id', 'journal_lines.account_id', 'journal_lines.type', 'journal_lines.amount',
                'journal_entries.reference_type', 'journal_entries.is_system_generated');

        $lines = $base()
            ->where('journal_entries.reference_type', Invoice::class)
            ->whereIn('journal_lines.account_id', array_filter([$accounts['1200']->id, $accounts['2102']->id ?? null]))
            ->get();

        return $lines->concat(
            $base()
                ->where('journal_entries.reference_type', Receipt::class)
                ->where('journal_lines.account_id', $accounts['1200']->id)
                ->get()
        )->sortBy('id')->values();
    }

    /** @return array<string, float> */
    private function balances(int $tenantId, Collection $accounts): array
    {
        $sums = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', $tenantId)
            ->where('journal_entries.status', 'posted')
            ->whereNull('journal_entries.deleted_at')
            ->whereIn('journal_lines.account_id', $accounts->pluck('id'))
            ->groupBy('journal_lines.account_id')
            ->selectRaw("journal_lines.account_id, SUM(CASE WHEN journal_lines.type = 'debit' THEN journal_lines.amount ELSE -journal_lines.amount END) as balance")
            ->pluck('balance', 'account_id');

        return collect(self::WATCHED_CODES)
            ->mapWithKeys(fn ($code) => [$code => isset($accounts[$code]) ? (float) ($sums[$accounts[$code]->id] ?? 0) : 0.0])
            ->all();
    }

    private function codeOf(Collection $accounts, int $accountId): string
    {
        return (string) $accounts->firstWhere('id', $accountId)->code;
    }

    private function writeUndoFile(array $rows): string
    {
        $dir = storage_path('app/repairs');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.'/repair-gl-mapping-'.now()->format('Ymd-His').'.json';
        file_put_contents($path, json_encode($rows, JSON_PRETTY_PRINT));

        return $path;
    }

    private function undo(string $path): int
    {
        $rows = is_file($path) ? json_decode(file_get_contents($path), true) : null;
        if (! is_array($rows)) {
            $this->error("Cannot read undo file {$path}.");

            return self::FAILURE;
        }

        $this->info(count($rows).' line(s) would be moved back.');
        if (! $this->option('apply')) {
            $this->warn('Dry run only. Re-run with --apply to undo.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                DB::table('journal_lines')
                    ->where('id', $row['line_id'])
                    ->where('account_id', $row['new_account_id'])
                    ->update(['account_id' => $row['old_account_id'], 'updated_at' => now()]);
            }

            foreach (collect($rows)->pluck('tenant_id')->unique() as $tenantId) {
                AuditLog::create([
                    'tenant_id' => $tenantId,
                    'action' => 'gl_mapping_repair_undo',
                    'model_type' => Tenant::class,
                    'model_id' => $tenantId,
                    'new_values' => ['lines_restored' => collect($rows)->where('tenant_id', $tenantId)->count()],
                ]);
            }
        });

        $this->info('Undo applied.');

        return self::SUCCESS;
    }
}
