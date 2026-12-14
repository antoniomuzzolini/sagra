<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Person;
use App\Models\PersonRole;
use App\Support\TenantContext;
use Illuminate\Console\Command;

/**
 * Area managers sign in with email and password (D26), so each needs an
 * email. Those named before step 1.9 may have none: this lists them, in
 * every association (TenantContext::bypass()), to sort out by hand with the
 * organizer.
 */
class ListManagersWithoutEmail extends Command
{
    protected $signature = 'people:managers-without-email';

    protected $description = 'List the area managers with no email, who cannot get an account yet';

    public function handle(TenantContext $context): int
    {
        $managers = $context->bypass(fn () => Person::query()
            ->whereNull('email')
            ->whereHas('roles', fn ($query) => $query->where('role', Role::AreaManager))
            ->with(['tenant', 'roles.area.event'])
            ->orderBy('tenant_id')
            ->orderBy('name')
            ->get());

        if ($managers->isEmpty()) {
            $this->info('Every area manager has an email.');

            return self::SUCCESS;
        }

        $this->table(['Association', 'Person', 'Phone', 'Areas'], $managers->map(fn (Person $person) => [
            $person->tenant->name,
            $person->name,
            $person->phone ?? '-',
            $person->roles
                ->filter(fn (PersonRole $role) => $role->role === Role::AreaManager)
                ->map(fn (PersonRole $role) => "{$role->area?->name} ({$role->area?->event?->name})")
                ->implode(', '),
        ]));

        $this->line("{$managers->count()} area managers have no email: add one with the organizer, then invite them to an account.");

        return self::SUCCESS;
    }
}
