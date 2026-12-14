<?php

namespace App\Mail;

use App\Models\DemandLetter;
use App\Models\DocumentDelivery;
use App\Services\Sales\DemandLetterService;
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
 * G3-03: a Letter of Demand emailed to a customer, with the stored PDF (never re-rendered) and a
 * link. Same sender rules and delivery tracking as InvoiceMail.
 */
class DemandLetterMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public DemandLetter $letter,
        public string $subjectLine,
        public string $body,
        public ?string $shareUrl,
        public int $deliveryId,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        $tenant = $this->letter->tenant;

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
            view: 'emails.demand-letters.demand-sent',
            with: ['letter' => $this->letter, 'company' => $this->letter->tenant, 'body' => $this->body, 'shareUrl' => $this->shareUrl],
        );
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => app(DemandLetterService::class)->pdfContents($this->letter), $this->letter->filename())
                ->withMime('application/pdf'),
        ];
    }

    public function failed(\Throwable $e): void
    {
        DocumentDelivery::mark($this->deliveryId, DocumentDelivery::STATUS_FAILED, $e->getMessage());
    }
}
