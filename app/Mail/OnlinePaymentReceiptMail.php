<?php

namespace App\Mail;

use App\Models\PaymentRequest;
use App\Models\Receipt;
use App\Support\PaymentMethods;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * G4-04: the customer's confirmation after paying online, with the receipt PDF. Sent from the
 * platform address under the company's name; replies go to the company. BM (G0-03 will pick the
 * customer's language).
 */
class OnlinePaymentReceiptMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Receipt $receipt, public PaymentRequest $paymentRequest)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $tenant = $this->receipt->tenant;

        return new Envelope(
            from: new Address(config('mail.from.address'), $tenant->name.' (via '.config('app.name').')'),
            replyTo: $tenant->email ? [new Address($tenant->email, $tenant->name)] : [],
            subject: "Resit {$this->receipt->number}: bayaran diterima, terima kasih (Payment received)",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.payments.online-receipt',
            with: [
                'receipt' => $this->receipt,
                'invoice' => $this->paymentRequest->invoice,
                'company' => $this->receipt->tenant,
                'method' => PaymentMethods::label($this->receipt->payment_method),
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(function () {
                $this->receipt->loadMissing(['customer', 'tenant', 'allocations.invoice']);

                return Pdf::loadView('pdf.receipt', ['receipt' => $this->receipt, 'tenant' => $this->receipt->tenant])->output();
            }, 'receipt-'.$this->receipt->number.'.pdf')->withMime('application/pdf'),
        ];
    }
}
