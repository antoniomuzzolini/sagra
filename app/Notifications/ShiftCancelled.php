<?php

namespace App\Notifications;

use App\Enums\ManualNoticeKind;
use App\Models\ManualNotice;
use App\Models\Person;
use App\Models\Shift;
use App\Notifications\Base\FiesteNotification;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Tells a person assigned to a future shift that it was cancelled, so they
 * don't come for nothing (ADR-002). It carries text, not the shift: by the
 * time the queue sends it, the shift is gone. Whoever no channel reaches is
 * told by hand (ADR-009 B), until the shift would have started.
 */
class ShiftCancelled extends FiesteNotification
{
    public function __construct(
        public string $area,
        public string $event,
        public string $when,
        public int $areaId,
        public CarbonInterface $startsAt,
    ) {}

    public static function of(Shift $shift): self
    {
        return new self($shift->area->name, $shift->area->event->name, self::when($shift), $shift->area_id, $shift->starts_at);
    }

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return $this->push('Turno annullato', "{$this->area}, {$this->when} — non ti aspettiamo più");
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mail($notifiable, $this->event)
            ->subject("Turno annullato: {$this->area}, {$this->when}")
            ->line($this->sentence())
            ->action('I tuoi turni', $this->destination());
    }

    public function manualNotice(Person $person): ManualNotice
    {
        return new ManualNotice([
            'tenant_id' => $person->tenant_id,
            'area_id' => $this->areaId,
            'person_id' => $person->id,
            'kind' => ManualNoticeKind::Cancelled,
            'message' => $this->sentence(),
            'until' => $this->startsAt,
        ]);
    }

    protected function destination(): string
    {
        return route('volunteer.home');
    }

    private function sentence(): string
    {
        return "Il turno di {$this->area} di {$this->when} è stato annullato, quindi non ti aspettiamo più.";
    }
}
