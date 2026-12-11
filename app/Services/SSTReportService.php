<?php

namespace App\Services;

use App\Exceptions\MissingGlAccountException;
use App\Models\Invoice;
use App\Services\Posting\GLAccountResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P2-05: SST summary for a period.
 *
 * Output tax = SST on issued invoices (by line rate) + SST on posted cash sales
 *              − SST on posted credit notes.
 * Purchases are shown for information only: Malaysian SST is single-stage with no
 * input-tax credit (decision D2), so purchase SST is never deducted.
 * The total is cross-checked against the movement of the SST payable GL account.
 */
class SSTReportService
{
    public function getSSTSummary(Carbon $startDate, Carbon $endDate): array
    {
        $tenantId = TenantContext::getTenantId();
        $from = $startDate->toDateString();
        $to = $endDate->toDateString();

        $invoiceRates = DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->where('invoices.tenant_id', $tenantId)
            ->whereIn('invoices.status', Invoice::ISSUED_STATUSES)
            ->whereNull('invoices.deleted_at')
            ->whereBetween('invoices.date', [$from, $to])
            ->groupBy('invoice_items.tax_percent')
            ->selectRaw('COALESCE(invoice_items.tax_percent, 0) as rate,
                SUM(invoice_items.total - invoice_items.tax_amount) as taxable_amount,
                SUM(invoice_items.tax_amount) as tax,
                COUNT(DISTINCT invoices.id) as count')
            ->get();

        $cashSales = DB::table('cash_transactions')
            ->where('tenant_id', $tenantId)
            ->where('type', 'cash_sale')
            ->where('status', 'posted')
            ->whereNull('deleted_at')
            ->whereBetween('date', [$from, $to])
            ->get(['amount', 'tax_amount'])
            ->groupBy(fn ($t) => (float) $t->amount > 0 ? round((float) $t->tax_amount / (float) $t->amount * 100, 2) : 0)
            ->map(fn ($rows, $rate) => (object) [
                'rate' => (float) $rate,
                'taxable_amount' => $rows->sum('amount'),
                'tax' => $rows->sum('tax_amount'),
                'count' => $rows->count(),
            ])->values();

        $creditNoteRates = DB::table('credit_note_items')
            ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_items.credit_note_id')
            ->where('credit_notes.tenant_id', $tenantId)
            ->where('credit_notes.status', 'posted')
            ->whereNull('credit_notes.deleted_at')
            ->whereBetween('credit_notes.date', [$from, $to])
            ->groupBy('credit_note_items.tax_percent')
            ->selectRaw('COALESCE(credit_note_items.tax_percent, 0) as rate,
                SUM(credit_note_items.total - credit_note_items.tax_amount) as taxable_amount,
                SUM(credit_note_items.tax_amount) as tax,
                COUNT(DISTINCT credit_notes.id) as count')
            ->get();

        $purchaseRates = DB::table('purchase_invoice_items')
            ->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_invoice_items.purchase_invoice_id')
            ->where('purchase_invoices.tenant_id', $tenantId)
            ->whereIn('purchase_invoices.status', ['posted', 'partial', 'paid'])
            ->whereNull('purchase_invoices.deleted_at')
            ->whereBetween('purchase_invoices.date', [$from, $to])
            ->groupBy('purchase_invoice_items.tax_percent')
            ->selectRaw('COALESCE(purchase_invoice_items.tax_percent, 0) as rate,
                SUM(purchase_invoice_items.total - purchase_invoice_items.tax_amount) as taxable_amount,
                SUM(purchase_invoice_items.tax_amount) as tax,
                COUNT(DISTINCT purchase_invoices.id) as count')
            ->get();

        $byRate = $this->byRate($invoiceRates, $cashSales, $creditNoteRates);
        $outputTax = round($byRate->sum('net_tax'), 2);
        $glOutputTax = $this->glTaxMovement($from, $to);

        $salesCount = Invoice::issued()->whereBetween('date', [$from, $to])->count();
        $purchaseTax = round((float) $purchaseRates->sum('tax'), 2);

        return [
            'period' => ['start' => $from, 'end' => $to],
            'sales' => [
                'total_sales' => round((float) $invoiceRates->sum('taxable_amount') + (float) $cashSales->sum('taxable_amount'), 2),
                'total_sst' => round((float) $invoiceRates->sum('tax') + (float) $cashSales->sum('tax'), 2),
                'transaction_count' => $salesCount + (int) $cashSales->sum('count'),
                'by_rate' => $byRate->values()->all(),
            ],
            'credit_notes' => [
                'total_sst' => round((float) $creditNoteRates->sum('tax'), 2),
                'transaction_count' => (int) $creditNoteRates->sum('count'),
            ],
            'purchases' => [
                'total_purchases' => round((float) $purchaseRates->sum('taxable_amount'), 2),
                'total_sst' => $purchaseTax,
                'transaction_count' => (int) $purchaseRates->sum('count'),
                'by_rate' => $purchaseRates->map(fn ($r) => [
                    'rate' => (float) $r->rate,
                    'taxable_amount' => round((float) $r->taxable_amount, 2),
                    'tax' => round((float) $r->tax, 2),
                    'count' => (int) $r->count,
                ])->values()->all(),
            ],
            'summary' => [
                'output_tax' => $outputTax,
                // Informational only: no input-tax credit under Malaysian SST (D2).
                'input_tax' => $purchaseTax,
                'net_sst_payable' => $outputTax,
            ],
            'gl_check' => [
                'gl_output_tax' => $glOutputTax,
                'difference' => $glOutputTax === null ? null : round($outputTax - $glOutputTax, 2),
            ],
        ];
    }

    /** Merge invoice, cash-sale and credit-note figures into one row per rate. */
    private function byRate(Collection $invoices, Collection $cashSales, Collection $creditNotes): Collection
    {
        $rows = [];
        $add = function (Collection $source, string $sign) use (&$rows) {
            foreach ($source as $r) {
                $key = number_format((float) $r->rate, 2, '.', '');
                $rows[$key] ??= ['rate' => (float) $r->rate, 'taxable_amount' => 0.0, 'tax' => 0.0, 'credit_note_tax' => 0.0, 'count' => 0];
                if ($sign === '-') {
                    $rows[$key]['credit_note_tax'] += (float) $r->tax;
                    $rows[$key]['taxable_amount'] -= (float) $r->taxable_amount;
                } else {
                    $rows[$key]['tax'] += (float) $r->tax;
                    $rows[$key]['taxable_amount'] += (float) $r->taxable_amount;
                    $rows[$key]['count'] += (int) $r->count;
                }
            }
        };

        $add($invoices, '+');
        $add($cashSales, '+');
        $add($creditNotes, '-');

        return collect($rows)
            ->map(fn ($r) => [
                ...$r,
                'taxable_amount' => round($r['taxable_amount'], 2),
                'tax' => round($r['tax'], 2),
                'credit_note_tax' => round($r['credit_note_tax'], 2),
                'net_tax' => round($r['tax'] - $r['credit_note_tax'], 2),
            ])
            ->sortBy('rate')
            ->values();
    }

    /** Net credit movement of the SST payable account in the period (null if no account is mapped). */
    private function glTaxMovement(string $from, string $to): ?float
    {
        try {
            $accountId = app(GLAccountResolver::class)->getAccountId('tax_payable');
        } catch (MissingGlAccountException) {
            return null;
        }

        return round((float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', TenantContext::getTenantId())
            ->where('journal_entries.status', 'posted')
            ->whereNull('journal_entries.deleted_at')
            ->whereBetween('journal_entries.date', [$from, $to])
            ->where('journal_lines.account_id', $accountId)
            ->selectRaw("SUM(CASE WHEN journal_lines.type = 'credit' THEN journal_lines.amount ELSE -journal_lines.amount END) as m")
            ->value('m'), 2);
    }
}
