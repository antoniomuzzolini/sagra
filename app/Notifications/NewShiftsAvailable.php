<?php

namespace App\Notifications;

use App\Models\Area;
use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * "È uscito il tabellone": new shifts opened in an area. Deliberately
 * area-level (not per shift) — the sender throttles per person/area, so a
 * batch of created shifts reads as one nudge.
 */
class NewShiftsAvailable extends FiesteNotification
{
    public const ?string PREFERENCE = 'new_shifts';

    public function __construct(public Area $area) {}

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push("Nuovi turni in {$this->area->name}!", 'Dai un\'occhiata e prenotati.');
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->area->event->name)
            ->subject("Nuovi turni in {$this->area->name}")
            ->line("Sono usciti nuovi turni per {$this->area->name} ({$this->area->event->name}).")
            ->action('Prenotati', $this->destination());
    }

    protected function destination(): string
    {
        return route('volunteer.home');
    }
}
