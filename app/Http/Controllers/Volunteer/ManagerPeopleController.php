<?php

namespace App\Http\Controllers\Volunteer;

use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Area managers add the volunteers they recruit in person (D18),
 * getting the magic link right away to forward on WhatsApp. A role whose
 * edition closed recruits no one (D27).
 */
class ManagerPeopleController extends Controller
{
    public function store(Request $request, Access $access): RedirectResponse
    {
        $manager = $request->user();

        abort_unless($access->managesAnyArea(), 404);
        abort_unless($access->runsAnyArea(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => [
                'nullable', 'string', 'max:30',
                Rule::unique('people')->where('tenant_id', $manager->tenant_id)->withoutTrashed(),
            ],
        ], [
            'name.required' => 'Il nome è obbligatorio.',
            'phone.unique' => 'C\'è già una persona con questo numero.',
        ]);

        $person = Person::create([
            'tenant_id' => $manager->tenant_id,
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
        ]);

        $url = route('magic-link.consume', $person->createMagicLink());

        return back()->with('magicLink', [
            'personId' => $person->id,
            'personName' => $person->name,
            'personPhone' => $person->phone,
            'url' => $url,
        ]);
    }
}
