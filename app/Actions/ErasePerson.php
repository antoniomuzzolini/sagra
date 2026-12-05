<?php

namespace App\Actions;

use App\Enums\SignupStatus;
use App\Exceptions\DomainRuleException;
use App\Models\Person;
use App\Models\Shift;
use App\Support\SeatFreedNotifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The one way to delete a person (D34, ADR-010): the organizer from
 * /people, the person from /me/erase or from the settings. It anonymizes,
 * keeps the association with an organizer, and tells the area when a future
 * shift is left short.
 *
 * The caller logs the person out when they erased themselves: pass the
 * authenticated instance, so the logout sees the cleared remember token.
 */
final class ErasePerson
{
    /**
     * @throws AuthorizationException when $actor may not erase $person
     * @throws DomainRuleException for the association's last organizer
     */
    public function __invoke(Person $actor, Person $person): void
    {
        // Entry check (D23): oneself, or an organizer of the same association.
        $allowed = $actor->is($person) || ($actor->isOrganizer() && $actor->tenant_id === $person->tenant_id);

        if (! $allowed) {
            throw new AuthorizationException;
        }

        if ($person->isLastOrganizer()) {
            throw new DomainRuleException('Sei l\'unico organizzatore: nomina prima un altro organizzatore.');
        }

        $left = DB::transaction(function () use ($person) {
            $left = Shift::query()
                ->where('starts_at', '>=', now())
                ->whereHas('signups', fn ($query) => $query
                    ->where('person_id', $person->id)
                    ->where('status', SignupStatus::Assigned))
                ->get();

            $person->anonymize();

            return $left;
        });

        foreach ($left as $shift) {
            SeatFreedNotifier::maybeNotify($shift, $actor);
        }
    }
}
