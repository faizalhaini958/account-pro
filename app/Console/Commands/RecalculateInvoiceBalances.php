<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P2-06 / P2-08: recompute paid, credited and outstanding amounts and status of every
 * issued invoice from receipts (not void) and posted credit notes.
 * Dry run by default: prints every invoice whose stored values differ.
 * --apply writes, keeps an undo file and logs per tenant.
 */
class RecalculateInvoiceBalances extends Command
{
    protected $signature = 'invoices:recalculate-balances {--tenant= : Only this tenant id} {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Recompute invoice paid/credited/outstanding/status from receipts and credit notes (dry run by default)';

    private const FIELDS = ['paid_amount', 'credited_amount', 'outstanding_amount', 'status'];

    public function handle(): int
    {
        $undo = [];
        $rows = [];

        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))->orderBy('id')->get();

        foreach ($tenants as $tenant) {
            TenantContext::setTenant($tenant);

            $changes = [];
            Invoice::where('tenant_id', $tenant->id)
                ->whereIn('status', Invoice::ISSUED_STATUSES)
                ->orderBy('id')
                ->each(function (Invoice $invoice) use (&$changes) {
                    $new = $invoice->computeBalance();
                    $old = collect(self::FIELDS)->mapWithKeys(fn ($f) => [$f => $invoice->{$f}])->all();

                    $differs = collect(self::FIELDS)->contains(fn ($f) => $f === 'status'
                        ? $old[$f] !== $new[$f]
                        : (int) round((float) $old[$f] * 100) !== (int) round((float) $new[$f] * 100));

                    if ($differs) {
                        $changes[] = [$invoice, $old, $new];
                    }
                });

            foreach ($changes as [$invoice, $old, $new]) {
                $rows[] = [
                    $tenant->id, $invoice->number, $invoice->total,
                    "{$old['outstanding_amount']} → {$new['outstanding_amount']}",
                    "{$old['paid_amount']} → {$new['paid_amount']}",
                    "{$old['credited_amount']} → {$new['credited_amount']}",
                    "{$old['status']} → {$new['status']}",
                ];
            }

            if ($this->option('apply') && $changes) {
                DB::transaction(function () use ($tenant, $changes, &$undo) {
                    foreach ($changes as [$invoice, $old, $new]) {
                        Invoice::whereKey($invoice->id)->lockForUpdate()->first()->recalculateBalance();
                        $undo[] = ['tenant_id' => $tenant->id, 'invoice_id' => $invoice->id, 'old' => $old, 'new' => $new];
                    }

                    AuditLog::create([
                        'tenant_id' => $tenant->id,
                        'action' => 'invoice_balance_recalculation',
                        'model_type' => Tenant::class,
                        'model_id' => $tenant->id,
                        'new_values' => ['invoices_changed' => count($changes), 'command' => 'invoices:recalculate-balances'],
                    ]);
                });
            }
        }

        TenantContext::clear();

        if ($rows === []) {
            $this->info('All invoice balances already match.');

            return self::SUCCESS;
        }

        $this->table(['tenant', 'invoice', 'total', 'outstanding', 'paid', 'credited', 'status'], $rows);
        $this->info(count($rows).' invoice(s) '.($this->option('apply') ? 'updated.' : 'would change.'));

        if (! $this->option('apply')) {
            $this->warn('Dry run only. Back up the database, then re-run with --apply.');

            return self::SUCCESS;
        }

        $dir = storage_path('app/repairs');
        is_dir($dir) || mkdir($dir, 0755, true);
        $path = $dir.'/recalculate-invoice-balances-'.now()->format('Ymd-His').'.json';
        file_put_contents($path, json_encode($undo, JSON_PRETTY_PRINT));
        $this->info("Old values saved to {$path}");

        return self::SUCCESS;
    }
}
