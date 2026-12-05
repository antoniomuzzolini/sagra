<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Person;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller
{
    /**
     * Show the password reset link request page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Email a reset link to the account holding this email, if any.
     *
     * Only people with a password have an account (D19); passwordless
     * volunteers, who may share the email across tenants, recover access
     * through a magic link instead. The response never says which case it was.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required|email',
        ], [
            'email.required' => 'Scrivi la tua email.',
            'email.email' => 'L\'indirizzo email non è valido.',
        ]);

        $person = Person::query()
            ->where('email', mb_strtolower(trim($request->email)))
            ->whereNotNull('password')
            ->first();

        // At most one link a minute per account, as Laravel's broker did.
        $recentlySent = $person?->passwordTokens()
            ->where('created_at', '>', now()->subMinute())
            ->exists();

        if ($person && ! $recentlySent) {
            $person->notify(new ResetPassword($person->createPasswordToken()));
        }

        return back()->with('status', 'Se l\'email appartiene a un account, riceverai a breve un link per scegliere una nuova password.');
    }
}
