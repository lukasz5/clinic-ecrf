<?php

namespace App\Notifications\Concerns;

use App\Support\Branding;
use Illuminate\Notifications\Messages\MailMessage;

trait SignsAsInstallation
{
    protected function brand(): Branding
    {
        return app(Branding::class);
    }

    protected function signed(MailMessage $message): MailMessage
    {
        if ($this->brand()->supportEmail() !== null) {
            $message->line('Pomoc: '.$this->brand()->supportEmail());
        }

        // Two spaces before the line break keep it in the rendered Markdown.
        return $message->salutation("Pozdrawiamy,  \n".$this->brand()->mailName());
    }
}
