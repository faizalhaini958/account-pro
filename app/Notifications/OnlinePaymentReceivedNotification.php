<?php

namespace App\Notifications;

use App\Models\PaymentRequest;
use App\Support\PaymentMethods;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** G4-04: tells the company's owners an invoice was paid online and a receipt was recorded. */
class OnlinePaymentReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public PaymentRequest $paymentRequest)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->paymentRequest;
        $amount = 'RM '.number_format($r->amount_cents / 100, 2);

        return (new MailMessage)
            ->subject(__('Bayaran dalam talian diterima: :invoice (:amount)', ['invoice' => $r->invoice->number, 'amount' => $amount]))
            ->greeting(__('Salam :name,', ['name' => $notifiable->name]))
            ->line(__(':customer membayar invois :invoice sebanyak :amount melalui CHIP (:method).', [
                'customer' => $r->invoice->customer?->name ?? '-',
                'invoice' => $r->invoice->number,
                'amount' => $amount,
                'method' => PaymentMethods::label($r->payment_method),
            ]))
            ->line(__('Resit :receipt telah direkodkan secara automatik ke akaun CHIP Clearing. Rekodkan pindahan dan yuran apabila CHIP membuat pembayaran kepada anda.', ['receipt' => $r->receipt?->number]))
            ->action(__('Lihat invois'), route('sales.invoices.show', $r->invoice_id));
    }
}
