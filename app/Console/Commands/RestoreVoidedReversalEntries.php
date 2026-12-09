<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * One-off repair for entries voided before the void/reverse fix.
 *
 * Old behaviour: voiding an invoice (or deleting a receipt) set the ORIGINAL journal entry to
 * "void" AND posted a reversal entry. Reports then counted the reversal alone, so the amount
 * still appeared (as a positive number). The correct state is original = posted, reversal = posted
 * (they cancel each other out).
 *
 * Only entries that have a matching posted reversal ("REV-<number>", same reference) are touched,
 * so restoring them always nets to zero. Dry-run by default.
 */
class RestoreVoidedReversalEntries extends Command
{
    protected $signature = 'accounting:restore-voided-reversals {--apply : Actually write the changes (default is a dry run)}';

    protected $description = 'Set original journal entries back to posted where a posted reversal entry already exists (dry run by default)';

    public function handle(): int
    {
        // Raw table access on purpose: covers every tenant and ignores the tenant scope.
        $candidates = DB::table('journal_entries as orig')
            ->join('journal_entries as rev', function ($join) {
                $join->on('rev.reference_number', '=', DB::raw("CONCAT('REV-', orig.number)"))
                    ->on('rev.tenant_id', '=', 'orig.tenant_id')
                    ->on('rev.reference_type', '=', 'orig.reference_type')
                    ->on('rev.reference_id', '=', 'orig.reference_id');
            })
            ->where('orig.status', 'void')
            ->where('rev.status', 'posted')
            ->whereNull('orig.deleted_at')
            ->whereNull('rev.deleted_at')
            ->whereNotNull('orig.reference_type')
            ->select('orig.id', 'orig.tenant_id', 'orig.number', 'orig.date', 'orig.reference_type', 'orig.reference_id', 'rev.number as reversal_number')
            ->orderBy('orig.id')
            ->get();

        if ($candidates->isEmpty()) {
            $this->info('Nothing to fix.');

            return self::SUCCESS;
        }

        $this->table(
            ['entry id', 'tenant', 'number', 'date', 'reference', 'reversal'],
            $candidates->map(fn ($c) => [$c->id, $c->tenant_id, $c->number, $c->date, class_basename($c->reference_type) . ' #' . $c->reference_id, $c->reversal_number])
        );
        $this->info($candidates->count() . ' entr' . ($candidates->count() === 1 ? 'y' : 'ies') . ' would be set from void to posted.');

        if (! $this->option('apply')) {
            $this->warn('Dry run only. Back up the database, then re-run with --apply.');

            return self::SUCCESS;
        }

        // Record the ids so the change can be undone: UPDATE journal_entries SET status='void' WHERE id IN (...)
        $ids = $candidates->pluck('id')->all();
        $file = 'backups/restore-voided-reversals-' . now()->format('Ymd-His') . '.json';
        Storage::disk('local')->put($file, json_encode(['restored_entry_ids' => $ids], JSON_PRETTY_PRINT));

        DB::transaction(function () use ($ids) {
            DB::table('journal_entries')->whereIn('id', $ids)->where('status', 'void')->update(['status' => 'posted']);
        });

        $this->info('Done. Undo list saved to storage/app/private/' . $file . ' (or storage/app/' . $file . ').');

        return self::SUCCESS;
    }
}
