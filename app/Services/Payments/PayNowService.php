<?php

namespace App\Services\Payments;

use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\TenantPaymentAccount;
use App\Services\Payments\Chip\ChipClient;
use App\Support\Modules;
use Illuminate\Support\Facades\DB;

/**
 * G4-03: "Pay now" on the public invoice page, through the company's own CHIP account (DG-1).
 *
 * - DG-2: always the invoice's full outstanding amount at the moment of the click.
 * - DG-5: a CHIP purchase lives 24 h; an unexpired one for the same amount is reused, otherwise a
 *   new one is created. The invoice row is locked while deciding, so two clicks never make two.
 * - The redirect back from CHIP proves nothing. Only the signed webhook (G4-04) marks a request paid.
 *
 * Call inside the invoice's tenant context.
 */
class PayNowService
{
    public const LIFETIME_HOURS = 24;

    /** Reuse a purchase only if the customer still has this long to finish paying. */
    public const REUSE_MARGIN_MINUTES = 15;

    public const PAYABLE_STATUSES = ['posted', 'partial'];

    /** The company's active CHIP account when Pay now may be offered for this invoice, else null. */
    public function accountFor(Invoice $invoice): ?TenantPaymentAccount
    {
        if (! config('features.online_payments') || ! Modules::enabled('online_payments')) {
            return null;
        }
        if (! in_array($invoice->status, self::PAYABLE_STATUSES, true) || self::cents($invoice->outstanding_amount) <= 0) {
            return null;
        }
        if (! $this->payerEmail($invoice)) {
            return null;
        }

        $account = TenantPaymentAccount::activeChipFor((int) $invoice->tenant_id);

        return $account && $account->public_key ? $account : null;
    }

    /**
     * The purchase to send the customer to: an open one for the same amount, or a new one.
     *
     * @throws \App\Services\Payments\Chip\ChipException when CHIP refuses (nothing is saved)
     * @throws \DomainException when the invoice can no longer be paid online
     */
    public function start(Invoice $invoice, DocumentShare $share, string $token, string $locale): PaymentRequest
    {
        return DB::transaction(function () use ($invoice, $share, $token, $locale) {
            $invoice = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $account = $this->accountFor($invoice) ?? throw new \DomainException('Online payment is not available for this invoice.');
            $cents = self::cents($invoice->outstanding_amount);

            $open = PaymentRequest::where('invoice_id', $invoice->id)
                ->where('payment_account_id', $account->id)
                ->where('status', PaymentRequest::STATUS_CREATED)
                ->where('amount_cents', $cents)
                ->where('expires_at', '>', now()->addMinutes(self::REUSE_MARGIN_MINUTES))
                ->latest('id')
                ->first();
            if ($open) {
                return $open;
            }

            // A request for an old amount (a part payment came in since) is no longer offered.
            PaymentRequest::where('invoice_id', $invoice->id)
                ->where('status', PaymentRequest::STATUS_CREATED)
                ->update(['status' => PaymentRequest::STATUS_CANCELLED]);

            $expiresAt = now()->addHours(self::LIFETIME_HOURS);
            $purchase = ChipClient::fromAccount($account)->createPurchase($this->payload($invoice, $account, $cents, $expiresAt, $token, $locale));

            return PaymentRequest::create([
                'tenant_id' => $invoice->tenant_id,
                'invoice_id' => $invoice->id,
                'payment_account_id' => $account->id,
                'share_id' => $share->id,
                'provider_purchase_id' => $purchase['id'],
                'amount_cents' => $cents,
                'currency' => 'MYR',
                'status' => PaymentRequest::STATUS_CREATED,
                'checkout_url' => $purchase['checkout_url'],
                'expires_at' => $expiresAt,
                'last_payload' => $purchase,
            ]);
        });
    }

    /**
     * What the public page says about online payment: `paid` once the webhook recorded it,
     * `confirming` while a just-returned customer waits for it, otherwise null.
     */
    public function stateFor(Invoice $invoice, ?string $returnFlag): ?string
    {
        $latest = PaymentRequest::where('invoice_id', $invoice->id)->latest('id')->first();

        if ($latest?->status === PaymentRequest::STATUS_PAID) {
            return 'paid';
        }
        if ($returnFlag === 'failed') {
            return 'failed';
        }
        if ($returnFlag === 'return' && $latest && in_array($latest->status, [PaymentRequest::STATUS_CREATED, PaymentRequest::STATUS_NEEDS_REVIEW], true)) {
            return 'confirming';
        }

        return null;
    }

    /** Disconnecting CHIP stops every unpaid purchase being offered again (G4-01). */
    public function cancelOpenFor(TenantPaymentAccount $account): int
    {
        return PaymentRequest::withoutGlobalScope('tenant')
            ->where('payment_account_id', $account->id)
            ->where('status', PaymentRequest::STATUS_CREATED)
            ->update(['status' => PaymentRequest::STATUS_CANCELLED]);
    }

    /** CHIP needs a payer email: the customer's, else the company's own (CHIP's receipt goes there). */
    public function payerEmail(Invoice $invoice): ?string
    {
        $invoice->loadMissing(['customer', 'tenant']);

        return collect([$invoice->customer?->email, $invoice->tenant?->email])
            ->first(fn ($email) => filled($email) && filter_var($email, FILTER_VALIDATE_EMAIL));
    }

    public static function cents(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        return (int) bcmul(is_float($amount) ? number_format($amount, 2, '.', '') : (string) $amount, '100', 0);
    }

    /** ⚠ `due` (unix time) as the purchase expiry and `cancel_redirect`: confirm in the CHIP sandbox (G4-07). */
    private function payload(Invoice $invoice, TenantPaymentAccount $account, int $cents, \DateTimeInterface $expiresAt, string $token, string $locale): array
    {
        $back = fn (string $result) => route('public.documents.show', ['token' => $token, 'payment' => $result, 'lang' => $locale]);

        return [
            'client' => [
                'email' => $this->payerEmail($invoice),
                'full_name' => mb_substr($invoice->customer?->company_name ?: ($invoice->customer?->name ?? ''), 0, 128),
            ],
            'purchase' => [
                'currency' => 'MYR',
                'products' => [[
                    'name' => mb_substr(($locale === 'en' ? 'Invoice ' : 'Invois ').$invoice->number, 0, 256),
                    'price' => $cents,
                    'quantity' => 1,
                ]],
            ],
            'reference' => $invoice->number,
            'due' => $expiresAt->getTimestamp(),
            'success_callback' => route('webhooks.chip.tenant', $account->uuid),
            'success_redirect' => $back('return'),
            'failure_redirect' => $back('failed'),
            'cancel_redirect' => $back('failed'),
        ];
    }
}
