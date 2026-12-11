<?php

namespace App\Console\Commands;

use App\Exceptions\DocumentStateException;
use App\Exceptions\MissingGlAccountException;
use App\Models\AuditLog;
use App\Models\PurchaseInvoice;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\PaymentPostingRule;
use App\Services\Posting\Rules\PurchaseInvoicePostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P2-09 / P2-10: purchase invoices and supplier payments were never posted to the GL.
 * Post one entry per posted/partial/paid bill and per supplier payment that has none,
 * dated on the document date. Stock is not touched (stock-in already happened).
 * Dry run by default; documents that cannot be posted (missing account) are listed
 * and skipped.
 */
class BackfillPurchasePostings extends Command
{
    protected $signature = 'accounting:backfill-purchase-postings {--tenant= : Only this tenant id} {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Post missing GL entries for purchase invoices and supplier payments (dry run by default)';

    public function handle(PostingService $posting, GLAccountResolver $resolver): int
    {
        $summary = [];
        $problems = [];

        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))->orderBy('id')->get();

        foreach ($tenants as $tenant) {
            TenantContext::setTenant($tenant);

            $bills = PurchaseInvoice::whereIn('status', ['posted', 'partial', 'paid'])
                ->whereNotExists(fn ($q) => $this->hasEntry($q, PurchaseInvoice::class, 'purchase_invoices'))
                ->orderBy('date')->orderBy('id')->get();
            $payments = SupplierPayment::query()
                ->whereNotExists(fn ($q) => $this->hasEntry($q, SupplierPayment::class, 'supplier_payments'))
                ->orderBy('date')->orderBy('id')->get();

            if ($bills->isEmpty() && $payments->isEmpty()) {
                continue;
            }

            $posted = ['bills' => 0, 'bill_total' => 0.0, 'payments' => 0, 'payment_total' => 0.0];

            $work = function () use ($bills, $payments, $posting, $resolver, $tenant, &$posted, &$problems) {
                foreach ($bills as $bill) {
                    if ($this->tryPost(fn () => $posting->post($bill, new PurchaseInvoicePostingRule($resolver)), $tenant, $bill->number, $problems)) {
                        $posted['bills']++;
                        $posted['bill_total'] += (float) $bill->total;
                    }
                }
                foreach ($payments as $payment) {
                    if ($this->tryPost(fn () => $posting->post($payment, new PaymentPostingRule($resolver)), $tenant, $payment->number, $problems)) {
                        $posted['payments']++;
                        $posted['payment_total'] += (float) $payment->amount;
                    }
                }
            };

            if ($this->option('apply')) {
                DB::transaction(function () use ($work, $tenant, &$posted) {
                    $work();
                    AuditLog::create([
                        'tenant_id' => $tenant->id,
                        'action' => 'purchase_posting_backfill',
                        'model_type' => Tenant::class,
                        'model_id' => $tenant->id,
                        'new_values' => [...$posted, 'command' => 'accounting:backfill-purchase-postings'],
                    ]);
                });
            } else {
                // Dry run: build the entries inside a transaction that is always rolled back,
                // so the counts reflect exactly what --apply would do.
                DB::beginTransaction();
                try {
                    $work();
                } finally {
                    DB::rollBack();
                }
            }

            $summary[] = [$tenant->id, $tenant->name, $posted['bills'], number_format($posted['bill_total'], 2), $posted['payments'], number_format($posted['payment_total'], 2)];
        }

        TenantContext::clear();

        if ($summary === [] && $problems === []) {
            $this->info('Nothing to backfill.');

            return self::SUCCESS;
        }

        $this->table(['tenant', 'company', 'bills', 'bills total', 'payments', 'payments total'], $summary);
        if ($problems) {
            $this->warn('Skipped (fix the account mapping, then re-run):');
            $this->table(['tenant', 'document', 'reason'], $problems);
        }

        $this->option('apply')
            ? $this->info('Backfill applied.')
            : $this->warn('Dry run only. Back up the database, then re-run with --apply.');

        return self::SUCCESS;
    }

    private function hasEntry($query, string $type, string $table): void
    {
        $query->select(DB::raw(1))
            ->from('journal_entries')
            ->where('journal_entries.reference_type', $type)
            ->whereColumn('journal_entries.reference_id', "{$table}.id")
            ->whereNull('journal_entries.deleted_at');
    }

    private function tryPost(callable $post, Tenant $tenant, string $number, array &$problems): bool
    {
        try {
            DB::transaction(fn () => $post());

            return true;
        } catch (MissingGlAccountException|DocumentStateException $e) {
            $problems[] = [$tenant->id, $number, $e->getMessage()];

            return false;
        }
    }
}
