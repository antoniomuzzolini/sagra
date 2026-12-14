<?php

namespace App\Notifications\Base;

use App\Models\ManualNotice;
use App\Models\Person;
use App\Models\Shift;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * What every notification of Fieste shares (ADR-009 B). They all go
 * through the queue.
 *
 * - The channels: push if the person has a subscription, then mail if they
 *   left an email (D10). Nothing for whoever switched the notification
 *   off, where it can be switched off (PREFERENCE).
 * - The page it leads to: one destination(), for the push and for the
 *   button of the mail.
 * - The date of a shift, the greeting and the signature of the mail.
 * - The entry of the list "da avvisare", for the notifications that ask a
 *   person to act: Person::notify() keeps it when no channel reaches them.
 *
 * It lives apart from the notifications, which ChannelsTest lists by file.
 *
 * @see docs/review/03-roadmap.md step 12
 */
abstract class FiesteNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** The key a person switches it off with; null: it can't be switched off. */
    public const ?string PREFERENCE = null;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        if (static::PREFERENCE !== null && ! $notifiable->wantsNotification(static::PREFERENCE)) {
            return [];
        }

        return array_values(array_filter([
            $notifiable->pushSubscriptions()->exists() ? WebPushChannel::class : null,
            $notifiable->email ? 'mail' : null,
        ]));
    }

    /**
     * The entry of the list "da avvisare" for a person no channel reaches,
     * not yet saved. Null for a notification that asks nothing of them.
     */
    public function manualNotice(Person $person): ?ManualNotice
    {
        return null;
    }

    /** The page the notification leads to, from the push and from the mail. */
    abstract protected function destination(): string;

    protected function push(string $title, string $body): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($title)
            ->body($body)
            ->data(['url' => $this->destination()]);
    }

    /**
     * A mail that greets the person by name and, given $from, signs with it.
     */
    protected function mail(object $notifiable, ?string $from): MailMessage
    {
        $mail = (new MailMessage)->greeting("Ciao {$notifiable->name}!");

        return $from === null ? $mail : $mail->salutation("A presto,\n{$from}");
    }

    /** "sabato 10 luglio" */
    protected static function day(Shift $shift): string
    {
        return $shift->starts_at->locale('it')->isoFormat('dddd D MMMM');
    }

    /** "sabato 10 luglio, ore 18:00–22:00" */
    protected static function when(Shift $shift): string
    {
        return self::day($shift).', ore '.$shift->starts_at->format('H:i').'–'.$shift->ends_at->format('H:i');
    }
}
