<?php

namespace App\Notifications;

use App\Models\Tenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a person they were added to a company (P3-10). New accounts get a link to set
 * their password; existing accounts are told who added them so they can object.
 */
class AddedToCompanyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Tenant $tenant,
        public string $roleName,
        public string $addedByName,
        public ?string $setPasswordUrl = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('Anda telah ditambah ke :company', ['company' => $this->tenant->name]))
            ->greeting(__('Salam :name,', ['name' => $notifiable->name]))
            ->line(__(':by telah menambah anda ke syarikat :company di :app sebagai :role.', [
                'by' => $this->addedByName,
                'company' => $this->tenant->name,
                'app' => config('app.name'),
                'role' => $this->roleName,
            ]));

        if ($this->setPasswordUrl) {
            return $mail
                ->line(__('Akaun telah dibuat untuk anda. Tetapkan kata laluan anda untuk log masuk.'))
                ->action(__('Tetapkan kata laluan'), $this->setPasswordUrl)
                ->line(__('Jika anda tidak menjangkakan e-mel ini, abaikan sahaja.'));
        }

        return $mail
            ->action(__('Log masuk'), route('login'))
            ->line(__('Jika anda tidak mengenali syarikat ini, hubungi kami dan kami akan mengeluarkan akses tersebut.'));
    }
}
