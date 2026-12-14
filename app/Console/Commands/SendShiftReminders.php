<?php

namespace App\Console\Commands;

use App\Enums\Module;
use App\Enums\SignupStatus;
use App\Models\ShiftSignup;
use App\Notifications\ShiftReminder;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Reminds who is assigned to a shift starting within a day, in every
 * association: it reads them all inside TenantContext::bypass(), and sends
 * each reminder within the association of its signup, so the queued job
 * runs there (ADR-003). Whoever no channel reaches lands on the list "da
 * avvisare" (ADR-009 B), once: the signup is marked reminded all the same.
 *
 * @see docs/review/03-roadmap.md steps 10.3 and 12
 */
class SendShiftReminders extends Command
{
    protected $signature = 'shifts:send-reminders';

    protected $description = 'Send a reminder to people assigned to shifts starting within the next 24 hours';

    public function handle(TenantContext $context): int
    {
        $signups = $context->bypass(fn () => ShiftSignup::query()
            ->where('status', SignupStatus::Assigned)
            ->whereNull('reminded_at')
            ->whereHas('shift', fn ($query) => $query->whereBetween('starts_at', [now(), now()->addDay()]))
            // Everyone assigned, with a channel or not: whoever no channel
            // reaches goes to the list "da avvisare" (Person::notify()), and
            // is reminded by hand.
            ->whereHas('person')
            ->with(['shift.area.event', 'person'])
            ->get()
            // An edition with the shifts module off says nothing (D24). The
            // signup keeps reminded_at empty: switched back on in time, it
            // gets its reminder.
            ->filter(fn (ShiftSignup $signup) => $signup->shift->area->event->hasModule(Module::Shifts)));

        foreach ($signups as $signup) {
            $context->within($signup->tenant_id, function () use ($signup) {
                $signup->person->notify(new ShiftReminder($signup->shift));
                $signup->update(['reminded_at' => now()]);
            });
        }

        $this->info("Sent {$signups->count()} reminders.");

        return self::SUCCESS;
    }
}
