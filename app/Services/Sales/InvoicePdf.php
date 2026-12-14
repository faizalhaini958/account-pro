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
    public function make(Invoice $invoice, ?string $locale = null): DomPdf
    {
        return Pdf::loadHTML($this->html($invoice, $locale));
    }

    public function html(Invoice $invoice, ?string $locale = null): string
    {
        $invoice->loadMissing(['customer', 'items', 'tenant']);

        $previous = App::getLocale();
        App::setLocale(self::localeFor($invoice, $locale));

        try {
            return view('pdf.invoice', [
                'invoice' => $invoice,
                'tenant' => $invoice->tenant,
                'qrCode' => app(\App\Services\QRCodeService::class)->generateInvoiceQRCode($invoice),
                'eInvoiceDocument' => \App\Models\EInvoiceDocument::where('invoice_id', $invoice->id)->latest()->first(),
            ])->render();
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

    public static function filename(Invoice $invoice): string
    {
        return 'invoice-'.$invoice->number.'.pdf';
    }
}
