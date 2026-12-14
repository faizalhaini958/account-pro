<?php

namespace App\Notifications;

use App\Models\PaymentRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * G4-04 (DG-4): an online payment arrived that could not be matched safely, so no receipt was made.
 * The owner checks it in CHIP and records or refunds it by hand.
 */
class OnlinePaymentNeedsReviewNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const REASONS = [
        'amount_mismatch' => 'Jumlah yang dibayar berbeza daripada jumlah yang diminta. (The amount paid differs from the amount requested.)',
        'currency_mismatch' => 'Mata wang bayaran berbeza. (The payment currency differs.)',
        'invoice_not_open' => 'Invois telah dibatalkan atau tidak lagi terbuka. (The invoice was voided or is no longer open.)',
        'invoice_paid_meanwhile' => 'Invois telah dibayar dengan cara lain sementara itu. (The invoice was paid another way meanwhile.)',
        'no_clearing_account' => 'Akaun CHIP Clearing tidak aktif. (The CHIP Clearing account is not active.)',
        'receipt_failed' => 'Resit tidak dapat direkodkan (semak tetapan akaun GL). (The receipt could not be recorded; check the GL account settings.)',
        'request_cancelled' => 'Bayaran dibuat selepas CHIP diputuskan atau jumlah berubah. (Paid after CHIP was disconnected or the amount changed.)',
        'request_expired' => 'Bayaran dibuat pada pautan bayaran yang telah tamat tempoh. (Paid on an expired payment link.)',
        'request_failed' => 'Bayaran dibuat pada permintaan yang ditanda gagal. (Paid on a request marked failed.)',
    ];

    public function __construct(public PaymentRequest $paymentRequest, public string $reason)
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
        $amount = 'RM '.number_format(((int) ($r->last_payload['payment']['amount'] ?? $r->amount_cents)) / 100, 2);

        return (new MailMessage)
            ->subject(__('Tindakan diperlukan: bayaran dalam talian :amount perlu disemak (needs review)', ['amount' => $amount]))
            ->greeting(__('Salam :name,', ['name' => $notifiable->name]))
            ->line(__('Pelanggan telah membayar :amount melalui CHIP untuk invois :invoice, tetapi resit TIDAK direkodkan secara automatik.', [
                'amount' => $amount,
                'invoice' => $r->invoice?->number ?? '-',
            ]))
            ->line(__('Sebab: :reason', ['reason' => self::REASONS[$this->reason] ?? $this->reason]))
            ->line(__('ID pembelian CHIP: :id. Semak di papan pemuka CHIP, kemudian rekod resit atau pulangkan wang secara manual.', ['id' => $r->provider_purchase_id]))
            ->action(__('Lihat invois'), route('sales.invoices.show', $r->invoice_id));
    }
}
