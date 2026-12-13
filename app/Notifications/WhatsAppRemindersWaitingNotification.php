<?php

namespace App\Notifications;

use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * G2-03: "You have 8 WhatsApp reminders to send". Sent to the company owner after the daily
 * reminder run when tasks are waiting (Settings → Reminders, default on). Bilingual, like the app.
 */
class WhatsAppRemindersWaitingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Tenant $tenant, public int $count) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->count} peringatan WhatsApp untuk dihantar ({$this->count} WhatsApp reminders to send) — {$this->tenant->name}")
            ->view('emails.reminders.whatsapp-waiting', [
                'user' => $notifiable,
                'tenant' => $this->tenant,
                'count' => $this->count,
                'url' => route('sales.reminders.index'),
            ]);
    }
}
