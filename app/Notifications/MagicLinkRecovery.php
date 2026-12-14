<?php

namespace App\Notifications;

use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The answer to a recovery request from someone without an account: a new
 * magic link. Always by mail, the address the request came with.
 */
class MagicLinkRecovery extends FiesteNotification
{
    public function __construct(public string $url, public string $tenantName) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->tenantName)
            ->subject("Il tuo nuovo link d'accesso ai turni")
            ->line('Ecco il tuo nuovo link personale: toccalo per tornare ai tuoi turni.')
            ->action('Entra nei miei turni', $this->destination())
            ->line('Se non l\'hai chiesto tu, puoi ignorare questa email.');
    }

    protected function destination(): string
    {
        return $this->url;
    }
}
