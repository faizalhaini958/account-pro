<?php

namespace App\Services\Sales;

use App\Exceptions\DocumentStateException;
use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Services\NumberingService;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\ReceiptPostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * G0-02: the one way to record a customer receipt. Creates the receipt, checks and writes the
 * invoice allocations (P2-07), recomputes invoice balances (P2-06) and posts to the GL, all in one
 * transaction. Moved unchanged from ReceiptController::store so the CHIP webhook (G4-04) records
 * receipts exactly as the form does.
 *
 * Runs in the current tenant context and works without a signed-in user (created_by stays null).
 *
 * @throws DocumentStateException when the receipt can't be recorded; nothing is written.
 */
class ReceiptRecorder
{
    public function __construct(
        private readonly PostingService $postingService,
        private readonly GLAccountResolver $glResolver,
        private readonly NumberingService $numbering,
    ) {}

    public function record(ReceiptData $data): Receipt
    {
        if (! TenantContext::getTenantId()) {
            throw new \LogicException('ReceiptRecorder needs a tenant context.');
        }

        return DB::transaction(function () use ($data) {
            // Tenant-scoped lookups: a customer or bank account of another company is "not found".
            Customer::findOr($data->customerId, fn () => throw new DocumentStateException('Pelanggan tidak dijumpai. (Customer not found.)'));

            $bankAccount = BankAccount::find($data->bankAccountId);
            if (! $bankAccount || ! $bankAccount->is_active || ! $bankAccount->account_id) {
                throw new DocumentStateException('Pilih akaun bank aktif yang dipautkan ke carta akaun. (Select an active bank account linked to the chart of accounts.)');
            }

            $receipt = Receipt::create([
                'customer_id' => $data->customerId,
                'bank_account_id' => $data->bankAccountId,
                'date' => $data->date,
                'number' => $this->numbering->next('receipt'),
                'reference_number' => $data->referenceNumber,
                'payment_method' => strtolower(str_replace(' ', '_', $data->paymentMethod)),
                'amount' => $data->amount,
                'notes' => $data->notes,
                'source' => $data->source,
            ]);

            // P2-07: lock the invoices, check every allocation, then recompute balances (P2-06).
            $allocations = collect($data->allocations);
            $invoices = Invoice::whereIn('id', $allocations->pluck('invoice_id')->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $cents = fn ($v) => (int) round(((float) $v) * 100);
            if ($allocations->sum(fn ($a) => $cents($a['amount'])) > $cents($receipt->amount)) {
                throw new DocumentStateException('Jumlah agihan melebihi jumlah resit. (Allocations exceed the receipt amount.)');
            }

            $perInvoice = $allocations->groupBy('invoice_id')->map(fn ($rows) => $rows->sum(fn ($a) => $cents($a['amount'])));
            foreach ($perInvoice as $invoiceId => $amountCents) {
                $invoice = $invoices->get($invoiceId) ?? throw new DocumentStateException('Invois tidak dijumpai. (Invoice not found.)');

                if (! in_array($invoice->status, ['posted', 'partial'], true)) {
                    throw new DocumentStateException("Invois {$invoice->number} belum dipos, telah dibayar atau telah dibatalkan. (Invoice is not open for payment.)");
                }
                if ((int) $invoice->customer_id !== (int) $receipt->customer_id) {
                    throw new DocumentStateException("Invois {$invoice->number} bukan milik pelanggan ini. (Invoice belongs to another customer.)");
                }
                if ($amountCents > $cents($invoice->outstanding_amount)) {
                    throw new DocumentStateException("Agihan untuk {$invoice->number} melebihi baki tertunggak. (Allocation exceeds the outstanding balance.)");
                }
            }

            foreach ($allocations as $allocation) {
                ReceiptAllocation::create([
                    'receipt_id' => $receipt->id,
                    'invoice_id' => $allocation['invoice_id'],
                    'amount' => $allocation['amount'],
                ]);
            }

            $invoices->each->recalculateBalance();

            // Store the evidence only once every check has passed.
            if ($data->evidence) {
                $receipt->update(['evidence_path' => $data->evidence->store('receipts/'.$receipt->id, 'local')]);
            }

            $this->postingService->post($receipt, new ReceiptPostingRule($this->glResolver));

            return $receipt;
        });
    }
}
