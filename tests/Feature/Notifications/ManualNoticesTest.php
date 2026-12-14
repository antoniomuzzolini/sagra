<?php

namespace Tests\Feature\Notifications;

use App\Enums\ManualNoticeKind;
use App\Models\ManualNotice;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Notifications\AssignmentConfirmed;
use App\Notifications\AvailabilityReceived;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\NewShiftsAvailable;
use App\Notifications\SeatFreed;
use App\Notifications\ShiftCancelled;
use App\Notifications\ShiftReminder;
use App\Notifications\SignInWithPassword;
use App\Notifications\SubstitutionRequested;
use App\Notifications\TestNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Authorization\AccessFixture;
use Tests\TestCase;

/**
 * The list "da avvisare" (ADR-009 B): a reminder, a confirmation or a
 * cancelled shift that finds no channel to reach a person goes to
 * Gestione turni, where whoever runs the area tells them by hand, with
 * what the mail would have said. Who may mark an entry done is in
 * AccessMatrixTest.
 *
 * The fixture's volunteers have a phone and nothing else: no channel
 * reaches them.
 *
 * @see docs/review/03-roadmap.md step 12
 */
class ManualNoticesTest extends TestCase
{
    use AccessFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp(); // builds the fixture (setUpAccessFixture)

        Notification::fake();

        // The fixture's own entries: these tests make theirs.
        ManualNotice::query()->delete();
    }

    public function test_a_confirmation_that_reaches_no_one_goes_to_the_list()
    {
        $shift = $this->sets['cucina']['shift'];
        $candidate = $this->sets['cucina']['candidate'];
        $pending = $this->sets['cucina']['pending'];

        $this->actingAs($this->actors['cucina'])->put("/me/signups/{$pending->id}", ['status' => 'assigned'])->assertRedirect();

        Notification::assertNothingSentTo($candidate);
        $this->assertNotice($candidate, ManualNoticeKind::Confirmed, $shift, $pending, (new AssignmentConfirmed($shift))->toMail($candidate));
    }

    public function test_a_person_put_on_a_shift_on_the_spot_goes_to_the_list()
    {
        $shift = $this->sets['cucina']['shift'];

        $this->actingAs($this->actors['cucina'])
            ->post("/me/shifts/{$shift->id}/assign", ['name' => 'Ugo', 'phone' => '333 7654321'])
            ->assertRedirect();

        $ugo = Person::query()->where('name', 'Ugo')->sole();
        $signup = ShiftSignup::query()->where('person_id', $ugo->id)->sole();
        $this->assertNotice($ugo, ManualNoticeKind::Confirmed, $shift, $signup, (new AssignmentConfirmed($shift))->toMail($ugo));
    }

    /**
     * The confirmation still to tell goes with the signup: what is left is
     * that the shift was cancelled.
     */
    public function test_a_cancelled_shift_goes_to_the_list_in_place_of_what_was_still_to_tell()
    {
        $shift = $this->sets['cucina']['shift'];
        $volunteer = $this->sets['cucina']['volunteer'];
        $volunteer->notify(new AssignmentConfirmed($shift));
        $mail = ShiftCancelled::of($shift)->toMail($volunteer);

        $this->actingAs($this->actors['cucina'])->delete("/me/shifts/{$shift->id}")->assertRedirect();

        Notification::assertNothingSentTo($volunteer);
        $this->assertNotice($volunteer, ManualNoticeKind::Cancelled, $shift, null, $mail);
    }

    public function test_a_reminder_that_reaches_no_one_goes_to_the_list_once()
    {
        $shift = $this->sets['cucina']['shift'];
        $shift->update(['notes' => 'Portare il grembiule']);
        $signup = $this->sets['cucina']['signup'];
        $this->travelTo($shift->starts_at->subHours(20));

        $this->artisan('shifts:send-reminders')->assertSuccessful();
        $this->artisan('shifts:send-reminders')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNotNull($signup->fresh()->reminded_at);
        $this->assertNotice($signup->person, ManualNoticeKind::Reminder, $shift, $signup, (new ShiftReminder($shift))->toMail($signup->person));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function channels(): array
    {
        return ['email' => ['email'], 'push' => ['push']];
    }

    #[DataProvider('channels')]
    public function test_whoever_a_channel_reaches_gets_the_notification_and_is_not_on_the_list(string $channel)
    {
        $candidate = $this->sets['cucina']['candidate'];
        $channel === 'email'
            ? $candidate->update(['email' => 'candidato@example.com'])
            : $candidate->updatePushSubscription('https://push.test/candidato', 'key', 'auth');

        $this->actingAs($this->actors['cucina'])->put("/me/signups/{$this->sets['cucina']['pending']->id}", ['status' => 'assigned']);

        Notification::assertSentTo($candidate, AssignmentConfirmed::class);
        $this->assertSame(0, ManualNotice::query()->count());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function notifications(): array
    {
        return [
            'AssignmentConfirmed' => ['AssignmentConfirmed', true],
            'AvailabilityReceived' => ['AvailabilityReceived', false],
            'MagicLinkRecovery' => ['MagicLinkRecovery', false],
            'NewShiftsAvailable' => ['NewShiftsAvailable', false],
            'SeatFreed' => ['SeatFreed', false],
            'ShiftCancelled' => ['ShiftCancelled', true],
            'ShiftReminder' => ['ShiftReminder', true],
            'SignInWithPassword' => ['SignInWithPassword', false],
            'SubstitutionRequested' => ['SubstitutionRequested', false],
            'TestNotification' => ['TestNotification', false],
        ];
    }

    /**
     * Only what asks the person to act: not the news sent to many, nor
     * what tells a manager what Gestione turni already shows.
     */
    #[DataProvider('notifications')]
    public function test_only_what_asks_the_person_to_act_goes_to_the_list(string $class, bool $listed)
    {
        ['shift' => $shift, 'area' => $area, 'volunteer' => $volunteer] = $this->sets['cucina'];

        $volunteer->notify(match ($class) {
            'AssignmentConfirmed' => new AssignmentConfirmed($shift),
            'AvailabilityReceived' => new AvailabilityReceived($volunteer, $shift),
            'MagicLinkRecovery' => new MagicLinkRecovery('https://example.test/v/abc', 'Pro Loco'),
            'NewShiftsAvailable' => new NewShiftsAvailable($area),
            'SeatFreed' => new SeatFreed($shift),
            'ShiftCancelled' => ShiftCancelled::of($shift),
            'ShiftReminder' => new ShiftReminder($shift),
            'SignInWithPassword' => new SignInWithPassword('Pro Loco'),
            'SubstitutionRequested' => new SubstitutionRequested($volunteer, $shift),
            'TestNotification' => new TestNotification,
        });

        $this->assertSame($listed ? 1 : 0, ManualNotice::query()->count());
    }

    public function test_telling_it_again_reopens_the_same_entry()
    {
        $pending = $this->sets['cucina']['pending'];
        $this->actingAs($this->actors['cucina']);

        $this->put("/me/signups/{$pending->id}", ['status' => 'assigned']);
        $first = ManualNotice::query()->sole();
        $this->post("/me/notices/{$first->id}/done")->assertRedirect();
        $this->put("/me/signups/{$pending->id}", ['status' => 'available']);
        $this->put("/me/signups/{$pending->id}", ['status' => 'assigned']);

        $again = ManualNotice::query()->sole();
        $this->assertSame($first->id, $again->id);
        $this->assertNull($again->done_at);
    }

    /**
     * The open entries of the current edition, in the areas one runs:
     * not the done ones, nor those whose shift started, nor a confirmation
     * of someone no longer assigned.
     */
    public function test_gestione_turni_lists_whom_to_tell_in_the_areas_one_runs()
    {
        $cucina = $this->notice('cucina', ManualNoticeKind::Confirmed);
        $bar = $this->notice('bar', ManualNoticeKind::Cancelled, ['shift_signup_id' => null]);
        $this->notice('cucina', ManualNoticeKind::Reminder, ['done_at' => now()]);
        $this->notice('bar', ManualNoticeKind::Confirmed, ['until' => now()->subMinute()]);
        $this->notice('cucina', ManualNoticeKind::Confirmed, [
            'person_id' => $this->sets['cucina']['candidate']->id,
            'shift_signup_id' => $this->sets['cucina']['pending']->id,
        ]);
        $this->notice('past', ManualNoticeKind::Confirmed);

        $this->assertSame([$cucina->id, $bar->id], $this->listed('organizer'));
        $this->assertSame([$cucina->id], $this->listed('cucina'));
        $this->assertSame([$bar->id], $this->listed('bar'));
        // A role of an edition that closed has no one to tell (D27).
        $this->assertNull($this->listed('ex'));

        $this->assertSame([
            'id' => $cucina->id,
            'kind' => 'confirmed',
            'area' => 'Cucina',
            'personName' => 'Volontario',
            'personPhone' => $this->sets['cucina']['volunteer']->phone,
            'message' => 'Messaggio cucina confirmed',
        ], $this->actingAs($this->actors['cucina'])->get('/manage/shifts')->viewData('page')['props']['notices'][0]);
    }

    public function test_done_takes_an_entry_off_the_list()
    {
        $notice = $this->notice('cucina', ManualNoticeKind::Confirmed);

        $this->actingAs($this->actors['cucina'])->post("/me/notices/{$notice->id}/done")->assertRedirect();

        $this->assertNotNull($notice->fresh()->done_at);
        $this->assertSame([], $this->listed('cucina'));
    }

    public function test_erasing_a_person_drops_their_entries()
    {
        $this->notice('cucina', ManualNoticeKind::Cancelled, ['shift_signup_id' => null]);

        $this->sets['cucina']['volunteer']->anonymize();

        $this->assertSame(0, ManualNotice::query()->count());
    }

    /**
     * The person's one entry: of $kind, about $shift (and $signup), saying
     * what $mail says before its button.
     */
    private function assertNotice(Person $person, ManualNoticeKind $kind, Shift $shift, ?ShiftSignup $signup, MailMessage $mail): void
    {
        $notice = ManualNotice::query()->where('person_id', $person->id)->sole();

        $this->assertSame(
            [$shift->tenant_id, $shift->area_id, $signup?->id, $kind, implode("\n", $mail->introLines), null],
            [$notice->tenant_id, $notice->area_id, $notice->shift_signup_id, $notice->kind, $notice->message, $notice->done_at],
        );
        $this->assertTrue($notice->until->equalTo($shift->starts_at));
    }

    /**
     * An entry about the volunteer of a set, on its shift.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function notice(string $set, ManualNoticeKind $kind, array $attributes = []): ManualNotice
    {
        $records = $this->sets[$set];

        return ManualNotice::query()->create([
            'tenant_id' => $records['shift']->tenant_id,
            'area_id' => $records['area']->id,
            'person_id' => $records['volunteer']->id,
            'shift_signup_id' => $records['signup']->id,
            'kind' => $kind,
            'message' => "Messaggio {$set} {$kind->value}",
            'until' => $records['shift']->starts_at,
            ...$attributes,
        ]);
    }

    /**
     * The ids on the list of Gestione turni for $actor; null when the page
     * has no list.
     *
     * @return list<int>|null
     */
    private function listed(string $actor): ?array
    {
        $notices = $this->actingAs($this->actors[$actor])->get('/manage/shifts')->assertOk()->viewData('page')['props']['notices'] ?? null;

        return $notices === null ? null : array_column($notices, 'id');
    }
}
