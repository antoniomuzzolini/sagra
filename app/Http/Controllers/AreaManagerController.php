<?php

namespace App\Http\Controllers;

use App\Actions\InviteToAccount;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Person;
use App\Models\PersonRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AreaManagerController extends Controller
{
    /**
     * Put a person in charge of an area: one already known, or a new one
     * created on the spot. A manager signs in with email and password (D26),
     * so an email is required and, until the person has a password, the
     * organizer gets the account invite to hand over.
     */
    public function store(Request $request, Area $area, InviteToAccount $invite): RedirectResponse
    {
        Gate::authorize('update', $area);

        $data = $request->validate([
            'person_id' => ['required_without:name', 'integer'],
            'name' => ['required_without:person_id', 'string', 'max:255'],
            'phone' => [
                'nullable', 'string', 'max:30',
                Rule::unique('people')->where('tenant_id', $area->tenant_id)->withoutTrashed(),
            ],
        ], [
            'name.required_without' => 'Scegli una persona o scrivi un nome.',
            'phone.unique' => 'C\'è già una persona con questo numero.',
        ]);

        // Pick an existing person, or create one on the spot to put in charge.
        $person = filled($data['name'] ?? null)
            ? null
            : Person::query()
                ->where('tenant_id', $request->user()->tenant_id)
                ->findOrFail($data['person_id']);

        $this->normalizeEmail($request);

        $email = $request->validate([
            'email' => [
                Rule::excludeIf($person?->email !== null),
                'required', 'email', 'max:255',
                Rule::unique('people')->where('tenant_id', $area->tenant_id)->ignore($person)->withoutTrashed(),
            ],
        ], [
            'email.required' => $person === null
                ? 'Un responsabile entra con email e password: scrivi la sua email.'
                : "{$person->name} non ha un'email: scrivila, un responsabile entra con email e password.",
            'email.email' => 'L\'indirizzo email non è valido.',
            'email.unique' => 'C\'è già una persona con questa email.',
        ])['email'] ?? null;

        // One transaction: an email that already holds another account
        // leaves neither the new person nor the role behind.
        [$person, $url] = DB::transaction(function () use ($request, $area, $data, $person, $email, $invite) {
            $person ??= Person::create([
                'tenant_id' => $area->tenant_id,
                'name' => $data['name'],
                'phone' => $data['phone'] ?? null,
            ]);

            PersonRole::firstOrCreate([
                'person_id' => $person->id,
                'event_id' => $area->event_id,
                'role' => Role::AreaManager,
                'area_id' => $area->id,
            ], [
                'tenant_id' => $area->tenant_id,
            ]);

            // Someone with a password already has an account.
            $url = filled($person->password) ? null : $invite($request->user(), $person, $email);

            return [$person, $url];
        });

        if ($url === null) {
            return back();
        }

        return back()->with('accountInvite', [
            'personId' => $person->id,
            'personName' => $person->name,
            'personPhone' => $person->phone,
            'email' => $person->email,
            'url' => $url,
        ]);
    }

    public function destroy(PersonRole $personRole): RedirectResponse
    {
        // An area manager always has an area (PersonRole::booted()).
        Gate::authorize('update', $personRole->area);

        $personRole->delete();

        return back();
    }
}
