<?php

namespace App\Notifications;

use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * A self-test from the Impostazioni page: proves push (and email, when
 * configured) actually reach the organizer's device.
 */
class TestNotification extends FiesteNotification
{
    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push('Le notifiche funzionano! 🎉', 'Questa è una notifica di prova.');
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, null)
            ->subject('Notifica di prova')
            ->line('Le notifiche email funzionano: questa è una prova.');
    }

    protected function destination(): string
    {
        return route('dashboard');
    }
}
