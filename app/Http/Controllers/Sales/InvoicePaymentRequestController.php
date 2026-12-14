<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Services\Payments\PayNowService;
use App\Services\Sales\ReceiptData;
use App\Services\Sales\ReceiptRecorder;
use App\Support\PaymentMethods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * G4-06: online payments on the invoice page, and the two ways to settle one held for review (DG-4):
 * - record a receipt anyway: the full amount CHIP received, allocated to this invoice up to what it
 *   still owes; the rest stays on the receipt unallocated (a customer credit);
 * - mark it refunded outside Buku Kira (no receipt; the reason is kept).
 * Both need sales.approve and leave who/when/why on the request.
 */
class InvoicePaymentRequestController extends Controller
{
    public function __construct(private readonly ReceiptRecorder $receipts) {}

    public function record(Request $request, Invoice $invoice, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorize('sales.approve');
        $this->ensureHeld($invoice, $paymentRequest);
        $validated = $request->validate([
            'bank_account_id' => 'nullable|tenant_exists:bank_accounts,id',
            'note' => 'nullable|string|max:500',
        ]);

        $receipt = DB::transaction(function () use ($invoice, $paymentRequest, $validated) {
            $held = PaymentRequest::whereKey($paymentRequest->id)->lockForUpdate()->firstOrFail();
            $this->ensureHeld($invoice, $held);
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            $cents = $held->paidCents();
            $allocate = in_array($locked->status, PayNowService::PAYABLE_STATUSES, true)
                ? min($cents, PayNowService::cents($locked->outstanding_amount))
                : 0;
            $money = fn (int $c) => number_format($c / 100, 2, '.', '');
            $bankAccountId = (int) ($validated['bank_account_id'] ?? $held->paymentAccount?->clearing_bank_account_id);

            $receipt = $this->receipts->record(new ReceiptData(
                customerId: (int) $locked->customer_id,
                bankAccountId: $bankAccountId,
                date: ($held->paid_at ?? now())->copy()->timezone('Asia/Kuala_Lumpur')->toDateString(),
                paymentMethod: $held->payment_method ?: 'online',
                amount: $money($cents),
                allocations: $allocate > 0 ? [['invoice_id' => $locked->id, 'amount' => $money($allocate)]] : [],
                referenceNumber: $held->provider_purchase_id,
                notes: trim('Bayaran CHIP disemak dan direkod. (CHIP payment reviewed and recorded.) '.($validated['note'] ?? '')),
                source: ReceiptData::SOURCE_CHIP,
            ));

            $held->forceFill([
                'status' => PaymentRequest::STATUS_PAID,
                'receipt_id' => $receipt->id,
                'resolution' => 'receipt_recorded',
                'resolution_note' => $validated['note'] ?? null,
                'resolved_by' => auth()->id(),
                'resolved_at' => now(),
            ])->save();

            DocumentDelivery::create([
                'tenant_id' => $locked->tenant_id,
                'deliverable_type' => $locked->getMorphClass(),
                'deliverable_id' => $locked->id,
                'channel' => 'chip',
                'purpose' => 'payment',
                'share_id' => $held->share_id,
                'sent_by' => auth()->id(),
                'status' => DocumentDelivery::STATUS_SENT,
                'sent_at' => now(),
                'meta' => ['method' => $held->payment_method, 'amount' => $cents / 100, 'receipt_number' => $receipt->number,
                    'purchase_id' => $held->provider_purchase_id, 'reviewed' => true],
            ]);

            return $receipt;
        });

        return back()->with('success', "Resit {$receipt->number} direkod. (Receipt recorded.)");
    }

    public function refunded(Request $request, Invoice $invoice, PaymentRequest $paymentRequest): RedirectResponse
    {
        $this->authorize('sales.approve');
        $validated = $request->validate(['note' => 'required|string|max:500']);

        DB::transaction(function () use ($invoice, $paymentRequest, $validated) {
            $held = PaymentRequest::whereKey($paymentRequest->id)->lockForUpdate()->firstOrFail();
            $this->ensureHeld($invoice, $held);
            $held->forceFill([
                'status' => PaymentRequest::STATUS_REFUNDED,
                'resolution' => 'refunded',
                'resolution_note' => $validated['note'],
                'resolved_by' => auth()->id(),
                'resolved_at' => now(),
            ])->save();
        });

        return back()->with('success', 'Ditanda sebagai dipulangkan. (Marked as refunded.)');
    }

    /** For the invoice page, newest first. */
    public static function listFor(Invoice $invoice): array
    {
        return PaymentRequest::where('invoice_id', $invoice->id)
            ->with(['receipt:id,number', 'resolver:id,name'])
            ->latest('id')
            ->get()
            ->map(fn (PaymentRequest $r) => [
                'id' => $r->id,
                'status' => $r->status,
                'review_reason' => $r->review_reason,
                'review_reason_text' => $r->review_reason ? (\App\Notifications\OnlinePaymentNeedsReviewNotification::REASONS[$r->review_reason] ?? $r->review_reason) : null,
                'amount' => $r->amount_cents / 100,
                'paid_amount' => $r->paid_at ? $r->paidCents() / 100 : null,
                'method' => $r->payment_method ? PaymentMethods::label($r->payment_method) : null,
                'purchase_id' => $r->provider_purchase_id,
                'created_at' => $r->created_at?->toIso8601String(),
                'paid_at' => $r->paid_at?->toIso8601String(),
                'expires_at' => $r->expires_at?->toIso8601String(),
                'receipt' => $r->receipt ? ['id' => $r->receipt->id, 'number' => $r->receipt->number] : null,
                'resolution' => $r->resolution,
                'resolution_note' => $r->resolution_note,
                'resolved_by' => $r->resolver?->name,
                'resolved_at' => $r->resolved_at?->toIso8601String(),
            ])
            ->all();
    }

    private function ensureHeld(Invoice $invoice, PaymentRequest $paymentRequest): void
    {
        if ((int) $paymentRequest->invoice_id !== (int) $invoice->id) {
            abort(404);
        }
        if ($paymentRequest->status !== PaymentRequest::STATUS_NEEDS_REVIEW) {
            throw ValidationException::withMessages(['payment_request' => 'Bayaran ini tidak lagi menunggu semakan. (This payment is no longer held for review.)']);
        }
    }
}
