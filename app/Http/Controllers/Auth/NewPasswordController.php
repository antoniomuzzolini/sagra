<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PasswordToken;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Set-password page, shared by account invites (D19) and password resets.
 * The token alone identifies the person: emails are unique only per tenant,
 * so they can't be trusted to pick the account.
 */
class NewPasswordController extends Controller
{
    public function create(Request $request): Response
    {
        $token = PasswordToken::findValid((string) $request->route('token'));

        return Inertia::render('auth/ResetPassword', [
            'email' => $token?->person->email,
            'token' => $request->route('token'),
        ]);
    }

    /**
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => 'required|string',
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ], [
            'password.required' => 'Scegli una password.',
            'password.confirmed' => 'Le due password non coincidono.',
            'password.min' => 'La password deve avere almeno :min caratteri.',
        ]);

        $token = PasswordToken::findValid($request->token);

        if (! $token) {
            throw ValidationException::withMessages([
                'email' => 'Questo link non è più valido. Chiedine uno nuovo.',
            ]);
        }

        $person = $token->person;

        // Two tenants may have invited the same email: the first to set a
        // password gets the account, since login is by email (see Person).
        if ($person->emailHeldByAnotherAccount()) {
            throw ValidationException::withMessages([
                'email' => 'Questa email è già usata da un altro account.',
            ]);
        }

        $person->forceFill([
            'password' => Hash::make($request->password),
            'remember_token' => Str::random(60),
        ])->save();

        $person->passwordTokens()->delete();

        event(new PasswordReset($person));

        return to_route('login')->with('status', 'Password salvata: ora entra con la tua email e la password che hai scelto.');
    }
}
