<?php

namespace App\Mail;

use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Services\Sales\InvoicePdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * G0-05: an invoice emailed to a customer from the invoice page. Sent from the platform address
 * under the company's name, replies go to the company. The PDF is built when the mail is sent (the
 * queue runs it as the company, P3-14). Delivery status is updated by MarkDocumentDeliverySent and
 * failed().
 */
class InvoiceMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const DELIVERY_HEADER = 'X-BukuKira-Delivery';

    public function __construct(
        public Invoice $invoice,
        public string $subjectLine,
        public string $body,
        public ?string $shareUrl,
        public bool $attachPdf,
        public int $deliveryId,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $tenant = $this->invoice->tenant;

        return new Envelope(
            from: new Address(config('mail.from.address'), $tenant->name.' (via '.config('app.name').')'),
            replyTo: $tenant->email ? [new Address($tenant->email, $tenant->name)] : [],
            subject: $this->subjectLine,
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [self::DELIVERY_HEADER => (string) $this->deliveryId]);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.invoices.invoice-sent',
            with: [
                'invoice' => $this->invoice,
                'company' => $this->invoice->tenant,
                'body' => $this->body,
                'shareUrl' => $this->shareUrl,
            ],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        if (! $this->attachPdf) {
            return [];
        }

        return [
            Attachment::fromData(fn () => app(InvoicePdf::class)->make(
                $this->invoice,
                // G4-06: the link in this email doubles as the "Pay online" line when Pay now is offered.
                app(\App\Services\Payments\PayNowService::class)->accountFor($this->invoice) ? $this->shareUrl : null,
                // G0-03: the PDF in the email's language (the mailer sets the app locale while building).
                $this->locale ?? app()->getLocale(),
            )->output(), InvoicePdf::filename($this->invoice))
                ->withMime('application/pdf'),
        ];
    }

    public function failed(\Throwable $e): void
    {
        DocumentDelivery::mark($this->deliveryId, DocumentDelivery::STATUS_FAILED, $e->getMessage());
    }
}
