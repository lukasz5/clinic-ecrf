<?php

namespace App\Notifications;

use App\Notifications\Concerns\SignsAsInstallation;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

class PasswordResetNotification extends ResetPassword
{
    use SignsAsInstallation;

    /** @param string $url */
    protected function buildMailMessage($url): MailMessage
    {
        return $this->signed(parent::buildMailMessage($url)->subject('Zmiana hasła w '.$this->brand()->name()));
    }
}
