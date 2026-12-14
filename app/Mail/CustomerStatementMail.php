<?php

namespace App\Mail;

use App\Models\CustomerStatement;
use App\Models\DocumentDelivery;
use App\Services\Sales\CustomerStatementPdf;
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
 * G3-02: a Statement of Account emailed to a customer. Same sender rules as InvoiceMail (platform
 * address under the company's name, replies to the company). The PDF is the frozen snapshot, so it
 * matches the link. Delivery status: MarkDocumentDeliverySent (same header) and failed().
 */
class CustomerStatementMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public CustomerStatement $statement,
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
        $tenant = $this->statement->tenant;

        return new Envelope(
            from: new Address(config('mail.from.address'), $tenant->name.' (via '.config('app.name').')'),
            replyTo: $tenant->email ? [new Address($tenant->email, $tenant->name)] : [],
            subject: $this->subjectLine,
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [InvoiceMail::DELIVERY_HEADER => (string) $this->deliveryId]);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.statements.statement-sent',
            with: [
                's' => $this->statement->data,
                'company' => $this->statement->tenant,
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
            Attachment::fromData(
                fn () => app(CustomerStatementPdf::class)->forSnapshot($this->statement)->output(),
                CustomerStatementPdf::filename($this->statement->data),
            )->withMime('application/pdf'),
        ];
    }

    public function failed(\Throwable $e): void
    {
        DocumentDelivery::mark($this->deliveryId, DocumentDelivery::STATUS_FAILED, $e->getMessage());
    }
}
