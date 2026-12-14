<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Mail\InvoiceMail;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Services\Messaging\MessageTemplates;
use App\Services\Messaging\WhatsAppLink;
use App\Services\Sharing\DocumentShareService;
use App\Support\DocumentLocale;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * G0-05: the invoice page's Send menu. Email queues InvoiceMail with a fresh customer link and
 * (optionally) the PDF, and logs a delivery. "Copy link" goes through InvoiceShareController.
 *
 * G2-01: WhatsApp. The server creates the link and the delivery and returns a wa.me URL; the browser
 * opens it from the user's click (WhatsApp Web or the app). We can't see whether the message was then
 * sent, so the delivery status is `opened_wa`.
 */
class InvoiceSendController extends Controller
{
    public const LOCALES = MessageTemplates::LOCALES;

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
                'purpose' => DocumentDelivery::PURPOSE_INVOICE,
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
            $mail->locale($validated['locale'] ?? self::defaultLocale($invoice))->queue(new InvoiceMail(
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

    /** Default subject and message per language, for the email dialog (G2-02: the company's templates). */
    public static function emailDefaults(Invoice $invoice): array
    {
        $key = MessageTemplates::invoiceKey($invoice);

        return collect(self::LOCALES)
            ->mapWithKeys(fn (string $locale) => [$locale => MessageTemplates::renderFor(
                $key, 'email', $locale, MessageTemplates::valuesFor($invoice, $locale)
            )])
            ->all();
    }

    /** G2-01: what the WhatsApp dialog needs: the customer's number and the default message per language. */
    public function whatsappDraft(Invoice $invoice): JsonResponse
    {
        $this->authorize('sales.create');
        $invoice->loadMissing('customer');
        $customer = $invoice->customer;

        return response()->json([
            'customer_name' => $customer?->name,
            // As saved on the customer, so the user recognises it; the server normalises on send.
            'phone' => filled($customer?->mobile) ? $customer->mobile : ($customer?->phone ?: null),
            'number' => $customer ? WhatsAppLink::numberFor($customer) : null,
            'has_mobile' => filled($customer?->mobile),
            'can_save_phone' => $customer !== null && Gate::allows('sales.edit'),
            'messages' => self::whatsappDefaults($invoice),
            'locale' => DocumentLocale::for($customer, $invoice->tenant),
            'max_length' => MessageTemplates::MAX_BODY['whatsapp'],
            'can_send' => $this->shares->isShareable($invoice),
        ]);
    }

    /**
     * G2-01: creates a customer link and a delivery and returns the wa.me URL to open.
     * `phone` sent but empty means "choose the contact in WhatsApp"; left out, the customer's number is used.
     */
    public function whatsapp(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('sales.create');

        if (! $this->shares->isShareable($invoice)) {
            return response()->json([
                'message' => 'Hanya invois yang telah dipos boleh dihantar. (Only posted invoices can be sent.)',
            ], 422);
        }

        $validated = $request->validate([
            'locale' => 'nullable|in:'.implode(',', self::LOCALES),
            'message' => 'nullable|string|max:'.MessageTemplates::MAX_BODY['whatsapp'],
            'phone' => 'nullable|string|max:30',
            'save_phone' => 'boolean',
        ]);

        $invoice->loadMissing('customer');
        $customer = $invoice->customer;
        $locale = $validated['locale'] ?? DocumentLocale::for($customer, $invoice->tenant);

        if ($request->has('phone')) {
            $phoneInput = trim((string) ($validated['phone'] ?? ''));
            $number = Phone::toE164($phoneInput);
            if ($phoneInput !== '' && $number === null) {
                throw ValidationException::withMessages([
                    'phone' => 'Nombor telefon tidak sah. Contoh: 012-345 6789. (Invalid phone number.)',
                ]);
            }
        } else {
            $phoneInput = '';
            $number = $customer ? WhatsAppLink::numberFor($customer) : null;
        }

        $savePhone = (bool) ($validated['save_phone'] ?? false) && $number !== null && $customer !== null;
        if ($savePhone) {
            $this->authorize('sales.edit');
        }

        $message = filled($validated['message'] ?? null)
            ? $validated['message']
            : self::whatsappDefaults($invoice)[$locale];

        $url = DB::transaction(function () use ($invoice, $customer, $locale, $message, $number, $phoneInput, $savePhone) {
            ['share' => $share, 'url' => $shareUrl] = $this->shares->create($invoice);

            // The link always goes in: where the user put {link}, otherwise at the end.
            $text = str_contains($message, '{link}')
                ? str_replace('{link}', $shareUrl, $message)
                : rtrim($message)."\n\n".$shareUrl;

            if ($savePhone) {
                $customer->update(['mobile' => $phoneInput]);
            }

            DocumentDelivery::create([
                'tenant_id' => $invoice->tenant_id,
                'deliverable_type' => $invoice->getMorphClass(),
                'deliverable_id' => $invoice->id,
                'channel' => DocumentDelivery::CHANNEL_WHATSAPP,
                'purpose' => DocumentDelivery::PURPOSE_INVOICE,
                'recipient' => $number,
                'share_id' => $share->id,
                'sent_by' => auth()->id(),
                'status' => DocumentDelivery::STATUS_OPENED_WA,
                'sent_at' => now(),
                'meta' => array_filter([
                    'locale' => $locale,
                    'phone_saved' => $savePhone ?: null,
                ], fn ($v) => $v !== null),
            ]);

            return WhatsAppLink::to($number, $text);
        });

        return response()->json(['url' => $url, 'number' => $number], 201);
    }

    /** G2-01: default WhatsApp text per language (G2-02: the company's templates), {link} left in place. */
    public static function whatsappDefaults(Invoice $invoice): array
    {
        $key = MessageTemplates::invoiceKey($invoice);

        return collect(self::LOCALES)
            ->mapWithKeys(fn (string $locale) => [$locale => MessageTemplates::renderFor(
                $key, 'whatsapp', $locale, MessageTemplates::valuesFor($invoice, $locale)
            )['body']])
            ->all();
    }

    /** The language the dialogs start in: the customer's, else the company's. */
    public static function defaultLocale(Invoice $invoice): string
    {
        $invoice->loadMissing(['customer', 'tenant']);

        return DocumentLocale::for($invoice->customer, $invoice->tenant);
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
                'purpose' => $d->purpose,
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
