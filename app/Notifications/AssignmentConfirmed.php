<?php

namespace App\Notifications;

use App\Enums\ManualNoticeKind;
use App\Models\ManualNotice;
use App\Models\Person;
use App\Models\Shift;
use App\Notifications\Base\FiesteNotification;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Tells a person they've been confirmed on a shift — the answer to
 * their "ci sono" (or the promotion from the waiting list of a full
 * shift, e.g. when covering a substitution). Whoever no channel reaches is
 * told by hand (ADR-009 B).
 */
class AssignmentConfirmed extends FiesteNotification
{
    public function __construct(public Shift $shift) {}

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push('Sei confermato! ✅', "{$this->shift->area->name}, ".self::when($this->shift));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->shift->area->event->name)
            ->subject("Confermato: {$this->shift->area->name}, ".self::when($this->shift))
            ->line($this->sentence())
            ->action('I tuoi turni', $this->destination());
    }

    public function manualNotice(Person $person): ManualNotice
    {
        return ManualNotice::about(ManualNoticeKind::Confirmed, $person, $this->shift, $this->sentence());
    }

    protected function destination(): string
    {
        return route('volunteer.home');
    }

    private function sentence(): string
    {
        return "Sei confermato per il turno di {$this->shift->area->name} di ".self::when($this->shift).'.';
    }
}
