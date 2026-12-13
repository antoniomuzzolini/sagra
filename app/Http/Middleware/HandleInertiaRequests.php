<?php

namespace App\Http\Middleware;

use App\Enums\Module;
use App\Models\Person;
use App\Support\Access;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $this->user($request->user()),
                // Drives the role-aware sidebar (D19): one shell, the nav
                // items depend on what the person is.
                'role' => $this->role(Access::of($request)),
            ],
            'flash' => [
                'magicLink' => fn () => $request->session()->get('magicLink'),
                'accountInvite' => fn () => $request->session()->get('accountInvite'),
                'recoveryRequested' => fn () => $request->session()->get('recoveryRequested'),
                // The outcome of an action, in Italian, for the layout's
                // FlashMessages. Not `status`: the auth and settings pages
                // use that one for their own codes.
                'success' => fn () => $request->session()->get('success'),
            ],
            // Current-event context + selector options (D20), for account
            // holders only — volunteers use cross-event pages.
            'eventContext' => fn () => $this->eventContext($request),
            // Modules enabled on the current event (D21): the sidebar only
            // shows what this edition actually uses.
            'modules' => fn () => $this->modules($request),
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function modules(Request $request): array
    {
        $access = Access::of($request);

        if ($access->person()?->tenant_id === null) {
            return [];
        }

        $current = $access->currentEvent();

        // Without an event there's nothing configured yet: show everything, so
        // the shell doesn't look broken while setting up.
        return $current?->enabledModules() ?? array_column(Module::cases(), 'value');
    }

    /**
     * The selected edition and the others. `readOnly`: the person only reads
     * the selected one, as a role of an edition that closed (D27); the menu
     * and the pages leave out what they may not do.
     *
     * @return array{current: array{id: int, name: string, readOnly: bool}|null, options: array<int, array{id: int, name: string}>}|null
     */
    private function eventContext(Request $request): ?array
    {
        $access = Access::of($request);

        if ($access->person()?->tenant_id === null) {
            return null;
        }

        if (! $access->isOrganizer() && ! $access->managesAnyArea()) {
            return null;
        }

        $options = $access->eventOptions();

        if ($options->isEmpty()) {
            return null;
        }

        $current = $access->currentEvent();

        return [
            'current' => $current ? ['id' => $current->id, 'name' => $current->name, 'readOnly' => ! $access->worksIn($current->id)] : null,
            'options' => $options->map(fn ($event) => ['id' => $event->id, 'name' => $event->name])->values()->all(),
        ];
    }

    /**
     * The signed-in person as every page gets it: only what the frontend
     * reads (ADR-010 point 4), so nothing loaded on the model, such as its
     * tenant and invite token, rides along. The TypeScript `User` in
     * resources/js/types describes these keys.
     *
     * @return array{id: int, name: string, email: string|null, email_verified_at: string|null}|null
     */
    private function user(?Person $person): ?array
    {
        if ($person === null) {
            return null;
        }

        return [
            'id' => $person->id,
            'name' => $person->name,
            'email' => $person->email,
            'email_verified_at' => $person->email_verified_at?->toIso8601String(),
        ];
    }

    /**
     * The person's role, orthogonal to identity (D19): organizer (tenant-wide
     * flag), area manager (runs at least one area), or plain volunteer.
     */
    private function role(Access $access): ?string
    {
        return match (true) {
            $access->person() === null => null,
            $access->isOrganizer() => 'organizer',
            $access->managesAnyArea() => 'manager',
            default => 'volunteer',
        };
    }
}
