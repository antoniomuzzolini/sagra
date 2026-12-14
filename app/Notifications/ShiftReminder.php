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
 * Reminds a person of their shift, the day before (shifts:send-reminders).
 * Whoever no channel reaches is told by hand (ADR-009 B).
 */
class ShiftReminder extends FiesteNotification
{
    public function __construct(public Shift $shift) {}

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push(
            "Domani tocca a te: {$this->shift->area->name}",
            self::when($this->shift).($this->shift->notes ? " — {$this->shift->notes}" : ''),
        );
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->shift->area->event->name)
            ->subject("Promemoria turno: {$this->shift->area->name}, ".self::day($this->shift))
            ->line($this->sentence())
            ->lineIf((bool) $this->shift->notes, "Note: {$this->shift->notes}");
    }

    public function manualNotice(Person $person): ManualNotice
    {
        $notes = $this->shift->notes ? "\nNote: {$this->shift->notes}" : '';

        return ManualNotice::about(ManualNoticeKind::Reminder, $person, $this->shift, $this->sentence().$notes);
    }

    protected function destination(): string
    {
        return route('volunteer.home');
    }

    private function sentence(): string
    {
        return "Ti ricordiamo il tuo turno di domani in {$this->shift->area->name}: ".self::when($this->shift).'.';
    }
}
