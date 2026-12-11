<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\EInvoiceDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P1-04 / decision D3: documents "submitted"/"validated"/"cancelled" so far went
 * through the mock gateway; nothing reached LHDN. Put them back to `prepared` and
 * clear the fake UUIDs. Dry run by default; --apply keeps a JSON copy of the old values.
 *
 * Writes with the query builder on purpose: the model observer would email every
 * tenant user about each status change.
 */
class ResetMockEInvoiceSubmissions extends Command
{
    protected $signature = 'einvoice:reset-mock-submissions {--tenant= : Only this tenant id} {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Reset e-invoice documents "filed" through the mock MyInvois gateway back to prepared (dry run by default)';

    public function handle(): int
    {
        $documents = DB::table('einvoice_documents')
            ->whereNotNull('uuid')
            ->whereIn('status', ['submitted', 'validated', 'cancelled'])
            ->when($this->option('tenant'), fn ($q, $id) => $q->where('tenant_id', $id))
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'invoice_id', 'uuid', 'status', 'validation_errors', 'submitted_at', 'validated_at']);

        if ($documents->isEmpty()) {
            $this->info('Nothing to reset.');

            return self::SUCCESS;
        }

        // Decision D3: affected companies must be told their e-invoices were never filed with LHDN.
        $tenants = DB::table('tenants')->whereIn('id', $documents->pluck('tenant_id')->unique())->get(['id', 'name', 'email'])->keyBy('id');

        $this->table(
            ['tenant', 'company', 'email', 'documents', 'submitted', 'validated', 'cancelled'],
            $documents->groupBy('tenant_id')->map(fn ($docs, $tenantId) => [
                $tenantId,
                $tenants[$tenantId]->name ?? '?',
                $tenants[$tenantId]->email ?? '',
                $docs->count(),
                $docs->where('status', 'submitted')->count(),
                $docs->where('status', 'validated')->count(),
                $docs->where('status', 'cancelled')->count(),
            ])->values()->all()
        );

        if (! $this->option('apply')) {
            $this->warn('Dry run only. Re-run with --apply to reset these documents to "prepared".');

            return self::SUCCESS;
        }

        $dir = storage_path('app/repairs');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir.'/reset-mock-einvoice-'.now()->format('Ymd-His').'.json';
        file_put_contents($path, json_encode($documents->all(), JSON_PRETTY_PRINT));

        DB::transaction(function () use ($documents) {
            DB::table('einvoice_documents')->whereIn('id', $documents->pluck('id'))->update([
                'status' => 'prepared',
                'uuid' => null,
                'submitted_at' => null,
                'validated_at' => null,
                'validation_errors' => null,
                'updated_at' => now(),
            ]);

            foreach ($documents->groupBy('tenant_id') as $tenantId => $docs) {
                AuditLog::create([
                    'tenant_id' => $tenantId,
                    'action' => 'einvoice_mock_reset',
                    'model_type' => EInvoiceDocument::class,
                    'model_id' => $docs->first()->id,
                    'old_values' => ['documents' => $docs->map(fn ($d) => ['id' => $d->id, 'status' => $d->status, 'uuid' => $d->uuid])->values()],
                    'new_values' => ['status' => 'prepared', 'count' => $docs->count()],
                ]);
            }
        });

        $this->info("Reset {$documents->count()} document(s). Old values saved to {$path}");

        return self::SUCCESS;
    }
}
