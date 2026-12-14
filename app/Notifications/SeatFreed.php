<?php

namespace App\Notifications;

use App\Models\Shift;
use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Tells the area's volunteers a seat just freed up on a shift that was
 * covered — first come, first serve ("turno scoperto", MVP notification).
 */
class SeatFreed extends FiesteNotification
{
    public const ?string PREFERENCE = 'seat_freed';

    public function __construct(public Shift $shift) {}

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push('Si è liberato un posto!', "{$this->shift->area->name}, ".self::when($this->shift).' — Ci sei?');
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->shift->area->event->name)
            ->subject("Si è liberato un posto: {$this->shift->area->name}, ".self::when($this->shift))
            ->line("Si è liberato un posto nel turno di {$this->shift->area->name} di ".self::when($this->shift).'.')
            ->action('Ci sono!', $this->destination());
    }

    protected function destination(): string
    {
        return route('volunteer.home');
    }
}
