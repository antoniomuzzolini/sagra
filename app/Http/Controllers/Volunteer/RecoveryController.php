<?php

namespace App\Http\Controllers\Volunteer;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\SignInWithPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Self-service access recovery (D17): a volunteer who lost their
 * session enters the contact they registered and gets a fresh link —
 * by email automatically, or by flagging the request to the organizer
 * when only a phone is on file (no SMS/WhatsApp sending in the MVP).
 * Someone with an account gets no link (D26).
 */
class RecoveryController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Volunteer/Recover');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['contact' => ['required', 'string', 'max:255']],
            ['contact.required' => 'Scrivi il telefono o l\'email con cui sei registrato.'],
        );

        // The response never reveals whether the contact exists.
        foreach ($this->matches($data['contact']) as $person) {
            if (! $person->getsMagicLinks()) {
                $this->answerAnAccount($person);
            } elseif ($person->email) {
                // Whoever asks may not be the person: the link goes to their
                // inbox, and their devices stay signed in (ADR-004).
                $url = route('magic-link.consume', $person->createMagicLink(endSessions: false));
                $person->notify(new MagicLinkRecovery($url, $person->tenant->name));
            } else {
                $person->forceFill(['link_requested_at' => now()])->save();
            }
        }

        return back()->with('recoveryRequested', true);
    }

    /**
     * An account signs in with email and password, never with a magic link
     * (D26). With a password, the person is told how to get in; invited and
     * not yet active, the request reaches the organizer, who sends the
     * invite again.
     */
    private function answerAnAccount(Person $person): void
    {
        if (filled($person->password) && $person->email) {
            $person->notify(new SignInWithPassword($person->tenant->name));
        } else {
            $person->forceFill(['link_requested_at' => now()])->save();
        }
    }

    /**
     * A contact may legitimately appear in more than one tenant
     * (uniqueness is per tenant): recover them all.
     *
     * @return Collection<int, Person>
     */
    private function matches(string $contact): Collection
    {
        if (str_contains($contact, '@')) {
            // Emails are stored lower-case (see Person), and a phone keyboard
            // capitalizes the first letter. TrimStrings has trimmed it.
            return Person::query()->where('email', mb_strtolower($contact))->get();
        }

        // Phones are stored as typed: compare digits, ignoring formatting
        // and a possible country prefix. Fine at MVP scale.
        $digits = preg_replace('/\D/', '', $contact);

        if (strlen($digits) < 9) {
            return new Collection;
        }

        $tail = substr($digits, -9);

        return Person::query()
            ->whereNotNull('phone')
            ->get()
            ->filter(fn (Person $person) => str_ends_with(preg_replace('/\D/', '', $person->phone), $tail))
            ->values();
    }
}
