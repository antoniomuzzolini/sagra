<?php

namespace App\Notifications;

use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The answer to a recovery request from someone with an account (D26): no
 * magic link, but the way in with email and password, and the way to a new
 * password if they forgot it. Always by mail, the address the request came
 * with.
 */
class SignInWithPassword extends FiesteNotification
{
    public function __construct(public string $tenantName) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->tenantName)
            ->subject('Come rientrare: accedi con email e password')
            ->line('Hai chiesto un nuovo link per entrare. Tu hai un account, quindi non ti serve un link: entri con la tua email e la password.')
            ->action('Accedi', $this->destination())
            ->line('Non ricordi la password? Nella pagina di accesso c\'è il link per sceglierne una nuova.')
            ->line('Se non l\'hai chiesto tu, puoi ignorare questa email.');
    }

    protected function destination(): string
    {
        return route('login');
    }
}
