<?php

namespace App\Services\Payments\Chip;

use App\Exceptions\DocumentStateException;
use App\Exceptions\MissingGlAccountException;
use App\Mail\OnlinePaymentReceiptMail;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\Receipt;
use App\Models\Role;
use App\Models\TenantPaymentAccount;
use App\Notifications\OnlinePaymentNeedsReviewNotification;
use App\Notifications\OnlinePaymentReceivedNotification;
use App\Services\Payments\PayNowService;
use App\Services\Sales\ReceiptData;
use App\Services\Sales\ReceiptRecorder;
use App\Services\TenantContext;
use App\Support\PaymentMethods;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * G4-04: a CHIP purchase that CHIP itself (re-fetched, never the callback body) says is paid.
 * Shared by the webhook and the missed-webhook sweeper (G4-05).
 *
 * - Idempotent: the payment request row is locked; a request already `paid` or `needs_review` is
 *   left alone, so a replayed callback never makes a second receipt.
 * - Records a receipt (gross, to the clearing account, DG-3) only when everything matches: the
 *   request is still open, the amount and currency are what was asked, the invoice is still open and
 *   owes at least that much, and the clearing account is usable.
 * - DG-4: anything else is held as `needs_review` with a reason and the owners are told. Money is
 *   never turned into a receipt silently.
 */
class PurchasePaidHandler
{
    public const RECORDED = 'recorded';

    public const NEEDS_REVIEW = 'needs_review';

    public const ALREADY_HANDLED = 'already_handled';

    public const NOT_PAID = 'not_paid';

    public const UNKNOWN = 'unknown';

    public function __construct(private readonly ReceiptRecorder $receipts) {}

    /** @param  array<string, mixed>  $purchase  CHIP's purchase as fetched with the account's key */
    public function handle(TenantPaymentAccount $account, array $purchase): string
    {
        if (($purchase['status'] ?? null) !== 'paid') {
            return self::NOT_PAID;
        }

        $outcome = TenantContext::run($account->tenant, fn () => DB::transaction(fn () => $this->settle($account, $purchase)));

        // After commit: mail is queued, and nothing above is undone if it fails.
        TenantContext::run($account->tenant, fn () => $this->notify($account, $outcome));

        return $outcome['result'];
    }

    /** @return array{result: string, request?: PaymentRequest, reason?: string} */
    private function settle(TenantPaymentAccount $account, array $purchase): array
    {
        $request = PaymentRequest::where('provider_purchase_id', (string) $purchase['id'])
            ->where('payment_account_id', $account->id)
            ->lockForUpdate()
            ->first();

        if (! $request) {
            Log::warning('CHIP: paid purchase with no payment request', ['purchase_id' => $purchase['id'], 'account' => $account->uuid]);

            return ['result' => self::UNKNOWN];
        }
        if (in_array($request->status, [PaymentRequest::STATUS_PAID, PaymentRequest::STATUS_NEEDS_REVIEW], true)) {
            return ['result' => self::ALREADY_HANDLED, 'request' => $request];
        }

        $cents = (int) ($purchase['payment']['amount'] ?? -1);
        $currency = (string) ($purchase['payment']['currency'] ?? $purchase['purchase']['currency'] ?? '');
        $paidAt = isset($purchase['payment']['paid_on']) && is_numeric($purchase['payment']['paid_on'])
            ? Carbon::createFromTimestamp((int) $purchase['payment']['paid_on'])
            : now();
        $method = PaymentMethods::fromChip($purchase['transaction_data']['payment_method'] ?? null);

        $request->forceFill([
            'paid_at' => $paidAt,
            'payment_method' => $method,
            'last_payload' => $purchase,
        ]);

        $invoice = Invoice::whereKey($request->invoice_id)->lockForUpdate()->first();

        $reason = match (true) {
            $request->status !== PaymentRequest::STATUS_CREATED => 'request_'.$request->status, // cancelled, expired, failed
            $cents !== $request->amount_cents => 'amount_mismatch',
            strtoupper($currency) !== $request->currency => 'currency_mismatch',
            ! $invoice || ! in_array($invoice->status, PayNowService::PAYABLE_STATUSES, true) => 'invoice_not_open',
            PayNowService::cents($invoice->outstanding_amount) < $cents => 'invoice_paid_meanwhile',
            ! $account->clearingBankAccount?->is_active => 'no_clearing_account',
            default => null,
        };

        if ($reason) {
            $request->forceFill(['status' => PaymentRequest::STATUS_NEEDS_REVIEW, 'review_reason' => $reason])->save();
            Log::warning('CHIP: payment held for review', ['purchase_id' => $purchase['id'], 'reason' => $reason, 'tenant' => $account->tenant_id]);

            return ['result' => self::NEEDS_REVIEW, 'request' => $request, 'reason' => $reason];
        }

        $amount = number_format($cents / 100, 2, '.', '');
        try {
            $receipt = $this->recordReceipt($account, $invoice, $paidAt, $method, $amount, (string) $purchase['id']);
        } catch (DocumentStateException|MissingGlAccountException $e) {
            // e.g. a GL account isn't set up: hold the money for review rather than let CHIP retry forever.
            $request->forceFill(['status' => PaymentRequest::STATUS_NEEDS_REVIEW, 'review_reason' => 'receipt_failed'])->save();
            Log::warning('CHIP: receipt could not be recorded', ['purchase_id' => $purchase['id'], 'error' => $e->getMessage()]);

            return ['result' => self::NEEDS_REVIEW, 'request' => $request, 'reason' => 'receipt_failed'];
        }

        $request->forceFill(['status' => PaymentRequest::STATUS_PAID, 'receipt_id' => $receipt->id])->save();

        // §10 audit: every online payment leaves a delivery-log row on the invoice.
        DocumentDelivery::create([
            'tenant_id' => $invoice->tenant_id,
            'deliverable_type' => $invoice->getMorphClass(),
            'deliverable_id' => $invoice->id,
            'channel' => 'chip',
            'purpose' => 'payment',
            'share_id' => $request->share_id,
            'sent_by' => null,
            'status' => DocumentDelivery::STATUS_SENT,
            'sent_at' => $paidAt,
            'meta' => ['method' => $method, 'amount' => (float) $amount, 'receipt_number' => $receipt->number, 'purchase_id' => (string) $purchase['id']],
        ]);

        return ['result' => self::RECORDED, 'request' => $request];
    }

    /** In a savepoint, so a failure leaves the outer transaction usable for the review hold. */
    private function recordReceipt(TenantPaymentAccount $account, Invoice $invoice, Carbon $paidAt, string $method, string $amount, string $purchaseId): Receipt
    {
        return DB::transaction(fn () => $this->receipts->record(new ReceiptData(
            customerId: (int) $invoice->customer_id,
            bankAccountId: (int) $account->clearing_bank_account_id,
            date: $paidAt->copy()->timezone('Asia/Kuala_Lumpur')->toDateString(),
            paymentMethod: $method,
            amount: $amount,
            allocations: [['invoice_id' => $invoice->id, 'amount' => $amount]],
            referenceNumber: $purchaseId,
            notes: 'Dibayar dalam talian melalui CHIP ('.PaymentMethods::label($method).'). (Paid online via CHIP.)',
            source: ReceiptData::SOURCE_CHIP,
        )));
    }

    private function notify(TenantPaymentAccount $account, array $outcome): void
    {
        if (! in_array($outcome['result'], [self::RECORDED, self::NEEDS_REVIEW], true)) {
            return;
        }

        /** @var PaymentRequest $request */
        $request = $outcome['request']->fresh(['invoice.customer', 'receipt']);
        $owners = $account->tenant->users()
            ->wherePivot('is_active', true)
            ->wherePivot('role_id', Role::where('slug', 'owner')->value('id'))
            ->get();

        if ($outcome['result'] === self::NEEDS_REVIEW) {
            Notification::send($owners, new OnlinePaymentNeedsReviewNotification($request, $outcome['reason']));

            return;
        }

        Notification::send($owners, new OnlinePaymentReceivedNotification($request));

        $payer = app(PayNowService::class)->payerEmail($request->invoice);
        if ($payer && $payer === $request->invoice->customer?->email) {
            Mail::to($payer)->queue(new OnlinePaymentReceiptMail($request->receipt, $request));
        }
    }
}
