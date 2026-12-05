<?php

namespace App\Actions;

use App\Models\Person;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * The one way to invite a person to an account (D19, D26): from Volontari,
 * or when the organizer names an area manager. The person gets a
 * set-password link, handed over by any channel like a magic link, and
 * from then on signs in with email and password.
 */
final class InviteToAccount
{
    /**
     * Returns the set-password URL. $email is stored first, when given.
     *
     * @throws AuthorizationException when $actor is not an organizer of $person's association
     * @throws ValidationException when the email is missing or already holds another account
     */
    public function __invoke(Person $actor, Person $person, ?string $email = null): string
    {
        // Entry check (D23): an organizer of the same association.
        if (! $actor->isOrganizer() || $actor->tenant_id !== $person->tenant_id) {
            throw new AuthorizationException;
        }

        if ($email !== null) {
            $person->email = $email;
        }

        // An account is keyed by email.
        if ($person->email === null) {
            throw ValidationException::withMessages(['email' => 'Per un account serve un\'email.']);
        }

        // Login is by email across tenants: the email must not already hold
        // an account, here or in another association.
        if ($person->emailHeldByAnotherAccount()) {
            throw ValidationException::withMessages(['email' => 'Questa email è già usata da un altro account.']);
        }

        $person->save();

        // The link travels by WhatsApp or copy-paste like a magic link, so it
        // gets the same lifetime (D17); the token is bound to this person.
        return route('password.reset', ['token' => $person->createPasswordToken(now()->addDays(7))]);
    }
}
