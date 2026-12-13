<?php

namespace App\Services\Sales;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;

/**
 * G0-04: the invoice PDF, built the same way for the signed-in download and the public link.
 * Call inside the invoice's tenant context.
 */
class InvoicePdf
{
    public function make(Invoice $invoice): DomPdf
    {
        $invoice->loadMissing(['customer', 'items', 'tenant']);

        $qrCode = app(\App\Services\QRCodeService::class)->generateInvoiceQRCode($invoice);

        $eInvoiceDocument = \App\Models\EInvoiceDocument::where('invoice_id', $invoice->id)
            ->latest()
            ->first();

        return Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'tenant' => $invoice->tenant,
            'qrCode' => $qrCode,
            'eInvoiceDocument' => $eInvoiceDocument,
        ]);
    }

    public static function filename(Invoice $invoice): string
    {
        return 'invoice-'.$invoice->number.'.pdf';
    }
}
