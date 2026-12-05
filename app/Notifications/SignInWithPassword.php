<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The answer to a recovery request from someone with an account (D26): no
 * magic link, but the way in with email and password, and the way to a new
 * password if they forgot it.
 */
class SignInWithPassword extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $tenantName) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Come rientrare: accedi con email e password')
            ->greeting("Ciao {$notifiable->name}!")
            ->line('Hai chiesto un nuovo link per entrare. Tu hai un account, quindi non ti serve un link: entri con la tua email e la password.')
            ->action('Accedi', route('login'))
            ->line('Non ricordi la password? Nella pagina di accesso c\'è il link per sceglierne una nuova.')
            ->line('Se non l\'hai chiesto tu, puoi ignorare questa email.')
            ->salutation("A presto,\n{$this->tenantName}");
    }
}
