<?php

namespace App\Notifications;

use App\Notifications\Concerns\SignsAsInstallation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UserInvitationNotification extends Notification
{
    use Queueable;
    use SignsAsInstallation;

    public function __construct(
        public readonly string $url,
        public readonly string $tenantName,
        public readonly string $expiresAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->signed((new MailMessage)
            ->subject('Zaproszenie do '.$this->brand()->name())
            ->greeting('Zaproszenie do '.$this->tenantName)
            ->line('Administrator utworzył dla Ciebie bezpieczne zaproszenie do '.$this->brand()->name().'.')
            ->action('Ustaw hasło i aktywuj konto', $this->url)
            ->line('Link jest jednorazowy i wygasa '.$this->expiresAt.'.')
            ->line('Jeśli nie oczekujesz zaproszenia, zignoruj tę wiadomość i poinformuj administratora.'));
    }
}
