<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Support\Legal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The legal pages (ADR-010, step 8): the privacy notice for volunteers,
 * and on Fieste SaaS the terms, the data processing agreement and their
 * acceptance by the association.
 */
class LegalController extends Controller
{
    /**
     * The notice of the signed-in person's association; the generic one
     * for anyone else, like a volunteer asking for a new link.
     */
    public function privacy(Request $request): Response
    {
        return $this->document('Informativa sulla privacy', Legal::privacyNotice($request->user()?->tenant));
    }

    /**
     * The notice of the association whose invite link this is, for who is
     * about to sign up through it (D16).
     */
    public function joinPrivacy(string $token): Response
    {
        $tenant = Tenant::where('invite_token', $token)->firstOrFail();

        return $this->document('Informativa sulla privacy', Legal::privacyNotice($tenant));
    }

    public function terms(): Response
    {
        abort_unless(Legal::saas(), 404);

        return $this->document('Termini del servizio', Legal::render('termini'), Legal::TERMS_VERSION);
    }

    public function dataProcessing(): Response
    {
        abort_unless(Legal::saas(), 404);

        return $this->document('Accordo sul trattamento dei dati', Legal::render('accordo-trattamento'), Legal::TERMS_VERSION);
    }

    /**
     * Nothing to accept (accepted already, or a self-hosted instance): on
     * to the dashboard.
     */
    public function acceptance(Request $request): Response|RedirectResponse
    {
        if (! Legal::mustAccept($request->user())) {
            return to_route('dashboard');
        }

        return Inertia::render('Legal/Accept', [
            'association' => $request->user()->tenant->name,
            'version' => Legal::TERMS_VERSION,
            'renewal' => $request->user()->tenant->terms_version !== null,
        ]);
    }

    /**
     * The organizer accepts for the association: the version, the date and
     * who accepted stay on the tenant.
     */
    public function accept(Request $request): RedirectResponse
    {
        if (! Legal::mustAccept($request->user())) {
            return to_route('dashboard');
        }

        $request->validate(['terms' => ['accepted']], [
            'terms.accepted' => 'Per continuare accetta i termini e l\'accordo sul trattamento dei dati.',
        ]);

        $request->user()->tenant->forceFill([
            'terms_version' => Legal::TERMS_VERSION,
            'terms_accepted_at' => now(),
            'terms_accepted_by' => $request->user()->id,
        ])->save();

        return to_route('dashboard');
    }

    private function document(string $title, string $html, ?string $version = null): Response
    {
        return Inertia::render('Legal/Document', [
            'title' => $title,
            'html' => $html,
            'version' => $version,
        ]);
    }
}
