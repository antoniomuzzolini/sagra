<?php

namespace App\Notifications;

use App\Models\Shift;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Tells a person assigned to a future shift that it was cancelled, so they
 * don't come for nothing (ADR-002). It carries text, not the shift: by the
 * time the queue sends it, the shift is gone.
 */
class ShiftCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $area, public string $event, public string $when) {}

    public static function of(Shift $shift): self
    {
        $when = $shift->starts_at->locale('it')->isoFormat('dddd D MMMM')
            .', ore '.$shift->starts_at->format('H:i').'–'.$shift->ends_at->format('H:i');

        return new self($shift->area->name, $shift->area->event->name, $when);
    }

    public function via(object $notifiable): array
    {
        return array_values(array_filter([
            $notifiable->pushSubscriptions()->exists() ? WebPushChannel::class : null,
            $notifiable->email ? 'mail' : null,
        ]));
    }

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('Turno annullato')
            ->body("{$this->area}, {$this->when} — non ti aspettiamo più")
            ->data(['url' => route('volunteer.home')]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Turno annullato: {$this->area}, {$this->when}")
            ->greeting("Ciao {$notifiable->name}!")
            ->line("Il turno di {$this->area} di {$this->when} è stato annullato, quindi non ti aspettiamo più.")
            ->action('I tuoi turni', route('volunteer.home'))
            ->salutation("A presto,\n{$this->event}");
    }
}
