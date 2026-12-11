<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PurchaseInvoice;
use App\Models\Receipt;
use App\Models\SupplierPayment;
use Carbon\Carbon;

/**
 * Document activity report (Reports → Audit Trail): what was created in a period, by whom.
 * Field-level change history is the separate Audit Log module (audit-log.view).
 *
 * P4-01: rebuilt on the real columns (`number`, `status`, `created_by`); the old version read
 * fields that do not exist and always showed "System" as the user.
 */
class AuditTrailService
{
    public const TYPES = ['journal', 'sales', 'purchase', 'receipt', 'payment'];

    public function getAuditTrail(Carbon $startDate, Carbon $endDate, ?string $type = null): array
    {
        $range = [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()];
        $wants = fn (string $key) => ! $type || $type === $key;
        $activities = collect();

        if ($wants('journal')) {
            $activities = $activities->merge(
                JournalEntry::whereBetween('created_at', $range)
                    ->with('creator:id,name')
                    // Lines are type + amount; the entry's size is its debit side.
                    ->withSum(['lines as lines_sum_debit' => fn ($q) => $q->where('type', 'debit')], 'amount')
                    ->get()
                    ->map(fn (JournalEntry $entry) => $this->row(
                        'Journal Entry', $entry->number ?? 'JE-'.$entry->id, (string) $entry->description,
                        $entry, (float) $entry->lines_sum_debit, ucfirst((string) $entry->status)
                    ))
            );
        }

        if ($wants('sales')) {
            $activities = $activities->merge(
                Invoice::whereBetween('created_at', $range)
                    ->with(['customer:id,name', 'creator:id,name'])
                    ->get()
                    ->map(fn (Invoice $invoice) => $this->row(
                        'Sales Invoice', $invoice->number, 'Invoice to '.($invoice->customer?->name ?? '-'),
                        $invoice, (float) $invoice->total, ucfirst((string) $invoice->status)
                    ))
            );
        }

        if ($wants('purchase')) {
            $activities = $activities->merge(
                PurchaseInvoice::whereBetween('created_at', $range)
                    ->with(['supplier:id,name', 'creator:id,name'])
                    ->get()
                    ->map(fn (PurchaseInvoice $invoice) => $this->row(
                        'Purchase Invoice', $invoice->number, 'Invoice from '.($invoice->supplier?->name ?? '-'),
                        $invoice, (float) $invoice->total, ucfirst((string) $invoice->status)
                    ))
            );
        }

        if ($wants('receipt')) {
            $activities = $activities->merge(
                Receipt::whereBetween('created_at', $range)
                    ->with(['customer:id,name', 'creator:id,name'])
                    ->get()
                    ->map(fn (Receipt $receipt) => $this->row(
                        'Customer Receipt', $receipt->number, 'Payment from '.($receipt->customer?->name ?? '-'),
                        $receipt, (float) $receipt->amount, $receipt->isVoid() ? 'Void' : 'Completed'
                    ))
            );
        }

        if ($wants('payment')) {
            $activities = $activities->merge(
                SupplierPayment::whereBetween('created_at', $range)
                    ->with(['supplier:id,name', 'creator:id,name'])
                    ->get()
                    ->map(fn (SupplierPayment $payment) => $this->row(
                        'Supplier Payment', $payment->number, 'Payment to '.($payment->supplier?->name ?? '-'),
                        $payment, (float) $payment->amount, 'Completed'
                    ))
            );
        }

        $activities = $activities->sortByDesc('date')->values();

        return [
            'period' => [
                'start' => $startDate->format('Y-m-d'),
                'end' => $endDate->format('Y-m-d'),
            ],
            'filter' => $type ?? 'all',
            'activities' => $activities->toArray(),
            'total_count' => $activities->count(),
            'total_amount' => round((float) $activities->sum('amount'), 2),
        ];
    }

    /**
     * Column order matches the CSV export header.
     */
    private function row(string $type, ?string $reference, string $description, $model, float $amount, string $status): array
    {
        return [
            'type' => $type,
            'reference' => $reference ?? '-',
            'description' => $description,
            'user' => $model->creator?->name ?? 'System',
            'date' => $model->created_at?->format('Y-m-d H:i:s'),
            'amount' => round($amount, 2),
            'status' => $status,
        ];
    }
}
