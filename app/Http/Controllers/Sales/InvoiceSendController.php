<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Mail\InvoiceMail;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Services\Sharing\DocumentShareService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * G0-05: the invoice page's Send menu. Email queues InvoiceMail with a fresh customer link and
 * (optionally) the PDF, and logs a delivery. "Copy link" goes through InvoiceShareController.
 */
class InvoiceSendController extends Controller
{
    public const LOCALES = ['ms', 'en'];

    public function __construct(private readonly DocumentShareService $shares) {}

    public function email(Request $request, Invoice $invoice): RedirectResponse
    {
        $this->authorize('sales.create');

        if (! $this->shares->isShareable($invoice)) {
            return back()->with('error', 'Hanya invois yang telah dipos boleh dihantar. (Only posted invoices can be sent.)');
        }

        $validated = $request->validate([
            'to' => 'required|email:rfc|max:255',
            'cc' => 'nullable|email:rfc|max:255',
            'subject' => 'required|string|max:200',
            'body' => 'required|string|max:5000',
            'attach_pdf' => 'boolean',
            'locale' => 'nullable|in:'.implode(',', self::LOCALES),
        ]);

        DB::transaction(function () use ($invoice, $validated) {
            ['share' => $share, 'url' => $url] = $this->shares->create($invoice);
            $attachPdf = (bool) ($validated['attach_pdf'] ?? true);

            $delivery = DocumentDelivery::create([
                'tenant_id' => $invoice->tenant_id,
                'deliverable_type' => $invoice->getMorphClass(),
                'deliverable_id' => $invoice->id,
                'channel' => DocumentDelivery::CHANNEL_EMAIL,
                'purpose' => 'invoice',
                'recipient' => $validated['to'],
                'share_id' => $share->id,
                'sent_by' => auth()->id(),
                'status' => DocumentDelivery::STATUS_QUEUED,
                'meta' => array_filter([
                    'cc' => $validated['cc'] ?? null,
                    'subject' => $validated['subject'],
                    'attach_pdf' => $attachPdf,
                ], fn ($v) => $v !== null),
            ]);

            $mail = Mail::to($validated['to']);
            if (! empty($validated['cc'])) {
                $mail->cc($validated['cc']);
            }
            $mail->locale($validated['locale'] ?? 'ms')->queue(new InvoiceMail(
                $invoice,
                $validated['subject'],
                $validated['body'],
                $url,
                $attachPdf,
                $delivery->id,
            ));
        });

        return back()->with('success', "Invois dihantar ke {$validated['to']}. (Invoice queued for sending.)");
    }

    /** Default subject and message per language, for the email dialog. */
    public static function emailDefaults(Invoice $invoice): array
    {
        $invoice->loadMissing(['customer', 'tenant']);

        return collect(self::LOCALES)->mapWithKeys(function (string $locale) use ($invoice) {
            $replace = [
                'number' => $invoice->number,
                'company' => $invoice->tenant->name,
                'customer' => $invoice->customer?->name ?? '',
                'amount' => 'RM '.number_format((float) $invoice->outstanding_amount, 2),
                'due_date' => $invoice->due_date?->format('d/m/Y') ?? __('mail.no_due_date', [], $locale),
            ];

            return [$locale => [
                'subject' => __('mail.invoice_subject', $replace, $locale),
                'body' => __('mail.invoice_body', $replace, $locale),
            ]];
        })->all();
    }

    /** Delivery history for the invoice page, newest first. */
    public static function deliveriesFor(Invoice $invoice): array
    {
        return DocumentDelivery::where('deliverable_type', $invoice->getMorphClass())
            ->where('deliverable_id', $invoice->id)
            ->with(['sender:id,name', 'share:id,view_count,first_viewed_at'])
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (DocumentDelivery $d) => [
                'id' => $d->id,
                'channel' => $d->channel,
                'recipient' => $d->recipient,
                'status' => $d->status,
                'sent_by' => $d->sender?->name,
                'created_at' => $d->created_at?->toIso8601String(),
                'sent_at' => $d->sent_at?->toIso8601String(),
                'error' => $d->status === DocumentDelivery::STATUS_FAILED ? $d->error : null,
                'link_views' => $d->share?->view_count ?? 0,
                'link_first_viewed_at' => $d->share?->first_viewed_at?->toIso8601String(),
                // G4-04: online payments show method, amount and receipt.
                'payment' => $d->channel === 'chip' ? [
                    'method' => \App\Support\PaymentMethods::label($d->meta['method'] ?? null),
                    'amount' => (float) ($d->meta['amount'] ?? 0),
                    'receipt_number' => $d->meta['receipt_number'] ?? null,
                ] : null,
            ])
            ->all();
    }
}
