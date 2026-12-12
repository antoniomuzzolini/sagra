<?php

namespace App\Http\Controllers\Volunteer;

use App\Enums\SignupStatus;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Notifications\AssignmentConfirmed;
use App\Notifications\AvailabilityReceived;
use App\Notifications\SubstitutionRequested;
use App\Support\Access;
use App\Support\SeatFreedNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

class SignupController extends Controller
{
    /**
     * Declare availability for a shift. Idempotent: tapping twice is
     * fine, and a previously declined signup becomes available again.
     *
     * If the person runs that area (an organizer, or the area's manager),
     * their "ci sono" is confirmed on the spot — they're the one who would
     * confirm it anyway, so it needs no further moderation.
     */
    public function store(Request $request, Shift $shift, Access $access): RedirectResponse
    {
        $person = $request->user();

        abort_unless($shift->tenant_id === $person->tenant_id, 404);

        $confirmed = $access->managesArea($shift->area_id);
        $status = $confirmed ? SignupStatus::Assigned : SignupStatus::Available;

        $signup = $person->signups()->firstOrCreate(
            ['shift_id' => $shift->id],
            [
                'tenant_id' => $person->tenant_id,
                'status' => $status,
                'assigned_at' => $confirmed ? now() : null,
                'assigned_by' => $confirmed ? $person->id : null,
            ],
        );

        $isNew = $signup->wasRecentlyCreated;

        if ($signup->status === SignupStatus::Declined) {
            $signup->update([
                'status' => $status,
                'assigned_at' => $confirmed ? now() : null,
                'assigned_by' => $confirmed ? $person->id : null,
            ]);
            $isNew = true;
        }

        // Only a plain availability needs a manager to confirm it, so only
        // then do we nudge them.
        if ($isNew && ! $confirmed) {
            Notification::send(
                $shift->area->managers()->reject(fn (Person $manager) => $manager->is($person)),
                new AvailabilityReceived($person, $shift),
            );
        }

        return back();
    }

    /**
     * Withdraw a not-yet-confirmed availability. Assigned shifts can't
     * be dropped here: that's a substitution, handled by the organizer.
     */
    public function destroy(Request $request, Shift $shift): RedirectResponse
    {
        $person = $request->user();

        abort_unless($shift->tenant_id === $person->tenant_id, 404);

        $person->signups()
            ->where('shift_id', $shift->id)
            ->where('status', SignupStatus::Available)
            ->delete();

        return back();
    }

    /**
     * Ask the organizer to find a substitute for an assigned shift.
     */
    public function requestSubstitution(Request $request, Shift $shift): RedirectResponse
    {
        $person = $request->user();

        abort_unless($shift->tenant_id === $person->tenant_id, 404);

        $updated = $person->signups()
            ->where('shift_id', $shift->id)
            ->where('status', SignupStatus::Assigned)
            ->whereNull('substitution_requested_at')
            ->update(['substitution_requested_at' => now()]);

        if ($updated > 0) {
            Notification::send(
                $shift->area->managers()->reject(fn (Person $manager) => $manager->is($person)),
                new SubstitutionRequested($person, $shift),
            );
        }

        return back();
    }

    public function cancelSubstitution(Request $request, Shift $shift): RedirectResponse
    {
        $person = $request->user();

        abort_unless($shift->tenant_id === $person->tenant_id, 404);

        $person->signups()
            ->where('shift_id', $shift->id)
            ->update(['substitution_requested_at' => null]);

        return back();
    }

    /**
     * Area managers moderate signups of their areas (D6: they work
     * through the same magic link access, no password account needed).
     */
    public function moderate(Request $request, ShiftSignup $signup): RedirectResponse
    {
        $person = $this->authorizeManager($request, $signup);

        $data = $request->validate([
            'status' => ['required', Rule::enum(SignupStatus::class)],
        ]);

        $status = SignupStatus::from($data['status']);
        $wasAssigned = $signup->status === SignupStatus::Assigned;

        $signup->update([
            'status' => $status,
            'assigned_at' => $status === SignupStatus::Assigned ? now() : null,
            'assigned_by' => $status === SignupStatus::Assigned ? $person->id : null,
            'substitution_requested_at' => null,
        ]);

        // "Sei confermato": answer the volunteer's availability (not when
        // confirming yourself, and not when re-saving an assignment).
        if ($status === SignupStatus::Assigned && ! $wasAssigned && ! $signup->person->is($person)) {
            $signup->person->notify(new AssignmentConfirmed($signup->shift));
        }

        // Demoting an assignment frees a seat.
        if ($wasAssigned && $status !== SignupStatus::Assigned) {
            SeatFreedNotifier::maybeNotify($signup->shift, $person);
        }

        return back();
    }

    public function remove(Request $request, ShiftSignup $signup): RedirectResponse
    {
        $person = $this->authorizeManager($request, $signup);

        $freedSeat = $signup->status === SignupStatus::Assigned;
        $shift = $signup->shift;

        $signup->delete();

        if ($freedSeat) {
            SeatFreedNotifier::maybeNotify($shift, $person);
        }

        return back();
    }

    /**
     * An area manager puts a person straight onto a shift of their
     * area ("ti metto io"): the everyday workflow at a sagra.
     */
    public function assign(Request $request, Shift $shift, Access $access): RedirectResponse
    {
        $manager = $request->user();

        abort_unless(
            $shift->tenant_id === $manager->tenant_id
                && $access->managesArea($shift->area_id),
            404,
        );

        $data = $request->validate([
            'person_id' => ['required_without:name', 'integer'],
            'name' => ['required_without:person_id', 'string', 'max:255'],
            'phone' => [
                'nullable', 'string', 'max:30',
                Rule::unique('people')->where('tenant_id', $shift->tenant_id)->withoutTrashed(),
            ],
        ], [
            'name.required_without' => 'Scegli una persona o scrivi un nome.',
            'phone.unique' => 'C\'è già una persona con questo numero.',
        ]);

        // Pick an existing person, or create the volunteer on the spot and put
        // them straight on the shift (D20 usability).
        $person = filled($data['name'] ?? null)
            ? Person::create(['tenant_id' => $shift->tenant_id, 'name' => $data['name'], 'phone' => $data['phone'] ?? null])
            : Person::query()->where('tenant_id', $shift->tenant_id)->findOrFail($data['person_id']);

        $signup = ShiftSignup::query()->firstWhere(['shift_id' => $shift->id, 'person_id' => $person->id]);
        $wasAssigned = $signup?->status === SignupStatus::Assigned;

        ShiftSignup::updateOrCreate(
            ['shift_id' => $shift->id, 'person_id' => $person->id],
            [
                'tenant_id' => $shift->tenant_id,
                'status' => SignupStatus::Assigned,
                'assigned_at' => now(),
                'assigned_by' => $manager->id,
                'substitution_requested_at' => null,
            ],
        );

        if (! $wasAssigned && ! $person->is($manager)) {
            $person->notify(new AssignmentConfirmed($shift));
        }

        return back();
    }

    private function authorizeManager(Request $request, ShiftSignup $signup): Person
    {
        $person = $request->user();

        abort_unless(
            $signup->tenant_id === $person->tenant_id
                && Access::of($request)->managesArea($signup->shift->area_id),
            404,
        );

        return $person;
    }
}
