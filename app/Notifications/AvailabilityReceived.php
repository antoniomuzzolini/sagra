<?php

namespace App\Notifications;

use App\Models\Person;
use App\Models\Shift;
use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Tells the area managers someone volunteered for one of their
 * shifts, so they can confirm it while the intention is fresh. The link
 * opens Gestione turni, where confirming happens (ADR-009).
 */
class AvailabilityReceived extends FiesteNotification
{
    public function __construct(public Person $volunteer, public Shift $shift) {}

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push("{$this->volunteer->name} si è offerto", "{$this->shift->area->name}, ".self::when($this->shift).' — tocca per confermare');
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->shift->area->event->name)
            ->subject("Nuova disponibilità per {$this->shift->area->name}")
            ->line("{$this->volunteer->name} si è offerto per il turno di {$this->shift->area->name} di ".self::when($this->shift).'.')
            ->action('Vai a confermare', $this->destination());
    }

    protected function destination(): string
    {
        return route('manage.shifts');
    }
}
