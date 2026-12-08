<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\Tenant;
use App\Support\Legal;
use App\Support\Registration;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page. With an invite (D22) the page carries its
     * token and the invited email.
     */
    public function create(Request $request): Response
    {
        $invite = Registration::invite($request);

        return Inertia::render('auth/Register', [
            'invite' => $invite ? $request->input('invite') : null,
            'email' => $invite?->email,
            // Fieste SaaS: the association accepts the terms and the DPA.
            'termsVersion' => Legal::saas() ? Legal::TERMS_VERSION : null,
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $invite = Registration::invite($request);

        // An invite is bound to its email: a leaked link alone doesn't make
        // an association, as the email gets verified.
        $request->validate([
            'name' => 'required|string|max:255',
            'association' => 'required|string|max:255',
            'email' => [
                'required', 'string', 'lowercase', 'email', 'max:255', 'unique:people,email',
                // Another association's account, stored in other capitals.
                Person::uniqueAccountEmailRule(),
                ...($invite ? [Rule::in([$invite->email])] : []),
            ],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'terms' => Legal::saas() ? ['accepted'] : [],
        ], [
            'association.required' => 'Il nome dell\'associazione è obbligatorio.',
            'email.in' => 'Usa l\'email a cui è arrivato l\'invito.',
            'terms.accepted' => 'Per continuare accetta i termini e l\'accordo sul trattamento dei dati.',
        ]);

        // Registering creates the association (tenant) and its organizer —
        // one identity in `people`, with a password and the organizer flag (D19).
        $person = DB::transaction(function () use ($request, $invite) {
            // The invite goes first: of two sign-ups racing on it, the second
            // waits here for the first to commit, then finds it used.
            abort_if($invite && ! $invite->claim(), 404);

            $tenant = Tenant::create([
                'name' => $request->association,
                'slug' => $this->uniqueSlug($request->association),
            ]);

            $invite?->tenant()->associate($tenant)->save();

            $person = Person::create([
                'tenant_id' => $tenant->id,
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'is_organizer' => true,
            ]);

            if (Legal::saas()) {
                $tenant->forceFill([
                    'terms_version' => Legal::TERMS_VERSION,
                    'terms_accepted_at' => now(),
                    'terms_accepted_by' => $person->id,
                ])->save();
            }

            return $person;
        });

        event(new Registered($person));

        Auth::login($person);

        return to_route('dashboard');
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;

        for ($i = 2; Tenant::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
