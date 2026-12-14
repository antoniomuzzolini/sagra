<?php

namespace App\Notifications;

use App\Models\Person;
use App\Models\Shift;
use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Tells the area managers an assigned volunteer can no longer make
 * it: a hole is about to open, better to know right away.
 */
class SubstitutionRequested extends FiesteNotification
{
    public function __construct(public Person $volunteer, public Shift $shift) {}

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push("{$this->volunteer->name} cerca un sostituto", "{$this->shift->area->name}, ".self::when($this->shift));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->shift->area->event->name)
            ->subject("Richiesta di sostituzione in {$this->shift->area->name}")
            ->line("{$this->volunteer->name} non può più coprire il turno di {$this->shift->area->name} di ".self::when($this->shift).' e cerca un sostituto.')
            ->action('Vai al turno', $this->destination());
    }

    protected function destination(): string
    {
        return route('manage.shifts');
    }
}
