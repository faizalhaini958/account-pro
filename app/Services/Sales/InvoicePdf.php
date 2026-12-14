<?php

namespace App\Services\Sales;

use App\Models\Invoice;
use App\Support\DocumentLocale;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Facades\App;

/**
 * G0-04: the invoice PDF, built the same way for the signed-in download and the public link.
 * G0-03: rendered in the customer's document language (DocumentLocale: the customer's choice, else
 * the company's, else BM) unless a language is passed; the app locale is restored afterwards.
 * Call inside the invoice's tenant context.
 */
class InvoicePdf
{
    /**
     * @param  string|null  $payUrl  G4-06: the customer link with Pay now, printed as "Pay online: …"
     *                               when the company takes online payments and the invoice is payable.
     * @param  string|null  $locale  G0-03: ms|en; null = the customer's document language.
     */
    public function make(Invoice $invoice, ?string $payUrl = null, ?string $locale = null): DomPdf
    {
        return Pdf::loadHTML($this->html($invoice, $payUrl, $locale));
    }

    /** The rendered invoice HTML (also for tests and previews). */
    public function html(Invoice $invoice, ?string $payUrl = null, ?string $locale = null): string
    {
        $invoice->loadMissing(['customer', 'items', 'tenant']);

        $previous = App::getLocale();
        App::setLocale(self::localeFor($invoice, $locale));

        try {
            return view('pdf.invoice', $this->viewData($invoice, $payUrl))->render();
        } finally {
            App::setLocale($previous);
        }
    }

    /** The language to print in: an explicit valid choice, else the customer's document language. */
    public static function localeFor(Invoice $invoice, ?string $locale = null): string
    {
        return in_array($locale, DocumentLocale::LOCALES, true)
            ? $locale
            : DocumentLocale::for($invoice->customer, $invoice->tenant);
    }

    private function viewData(Invoice $invoice, ?string $payUrl): array
    {
        $eInvoiceDocument = \App\Models\EInvoiceDocument::where('invoice_id', $invoice->id)
            ->latest()
            ->first();

        // G4-06 / G1-02 interim rule: the invoice QR is printed only when it carries the LHDN
        // validation link (a valid e-invoice). Before that it held a JSON blob no customer can use,
        // and it would sit next to the bank's payment QR: never two unlabelled QRs on one page.
        $validEInvoice = \App\Models\EInvoiceDocument::where('invoice_id', $invoice->id)
            ->where('status', 'valid')
            ->latest()
            ->first();
        $qrCode = $validEInvoice ? app(\App\Services\QRCodeService::class)->generateEInvoiceQRCode($validEInvoice) : null;

        return [
            'invoice' => $invoice,
            'tenant' => $invoice->tenant,
            'qrCode' => $qrCode,
            'eInvoiceDocument' => $eInvoiceDocument,
            'payUrl' => $payUrl,
        ];
    }

    /**
     * G4-06: a fresh customer link for the "Pay online" line, only when Pay now is on offer for this
     * invoice (a link token can't be recovered later, so each PDF that needs one makes one).
     */
    public static function payUrlFor(Invoice $invoice): ?string
    {
        if (! app(\App\Services\Payments\PayNowService::class)->accountFor($invoice)) {
            return null;
        }

        return app(\App\Services\Sharing\DocumentShareService::class)->create($invoice)['url'];
    }

    public static function filename(Invoice $invoice): string
    {
        return 'invoice-'.$invoice->number.'.pdf';
    }
}
