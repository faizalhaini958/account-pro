<?php

namespace App\Notifications;

use App\Models\EInvoiceDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Submission to MyInvois kept failing (network / LHDN unavailable) after every retry (P3-12).
 * The document stays `prepared` so it can be submitted again.
 */
class EInvoiceSubmissionFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public EInvoiceDocument $document, public string $reason)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $number = $this->document->invoice?->number ?? '#'.$this->document->invoice_id;

        return (new MailMessage)
            ->subject(__('e-Invois :number belum dihantar ke LHDN', ['number' => $number]))
            ->line(__('Penghantaran e-Invois untuk invois :number ke MyInvois gagal selepas beberapa cubaan.', ['number' => $number]))
            ->line(__('Sebab: :reason', ['reason' => $this->reason]))
            ->line(__('Dokumen masih berstatus "sedia" dan boleh dihantar semula dari halaman e-Invois.'))
            ->action(__('Buka e-Invois'), route('einvoice.show', $this->document->id));
    }
}
