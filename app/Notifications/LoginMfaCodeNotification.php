<?php

namespace App\Notifications;

use App\Notifications\Concerns\SignsAsInstallation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class LoginMfaCodeNotification extends Notification
{
    use Queueable;
    use SignsAsInstallation;

    public function __construct(public readonly string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->signed((new MailMessage)
            ->subject('Kod logowania '.$this->brand()->name())
            ->greeting('Dodatkowe potwierdzenie logowania')
            ->line('Kod jednorazowy: '.$this->code)
            ->line('Kod wygasa po 10 minutach. Jeśli to nie Ty, skontaktuj się z administratorem bezpieczeństwa.'));
    }
}
