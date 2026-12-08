<?php

namespace App\Support;

use App\Enums\Role;
use App\Enums\SignupStatus;
use App\Models\Person;
use Illuminate\Support\Collection;

/**
 * Maps people to roster rows shared by the organizer's people page and the
 * area manager's scoped roster — so both read role, areas and status the
 * same way (D18: same app, scoped).
 */
class PersonRoster
{
    /**
     * Eager loads a roster query needs to map rows without N+1.
     */
    public static function eagerLoads(): array
    {
        return [
            'magicLinks',
            'roles.area',
            // Soft membership (D18): areas come from where a person has
            // signed up, not from anything declared.
            'signups' => fn ($query) => $query
                ->whereIn('status', [SignupStatus::Available, SignupStatus::Assigned])
                ->with('shift.area'),
        ];
    }

    /**
     * With $hideContacts, phone and email come masked (ADR-010 point 4): the
     * area manager's roster shows them one person at a time, on request.
     *
     * @param  Collection<int, Person>  $people
     * @return Collection<int, array>
     */
    public static function rows(Collection $people, bool $hideContacts = false): Collection
    {
        return $people->map(fn (Person $person) => self::row($person, $hideContacts))->values();
    }

    public static function row(Person $person, bool $hideContacts = false): array
    {
        $managerRoles = $person->roles->filter(fn ($role) => $role->role === Role::AreaManager);
        $areas = collect($managerRoles->map(fn ($role) => $role->area?->name))
            ->merge($person->signups->map(fn ($signup) => $signup->shift?->area?->name))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        return [
            'id' => $person->id,
            'name' => $person->name,
            'phone' => $hideContacts ? self::maskPhone($person->phone) : $person->phone,
            'email' => $hideContacts ? self::maskEmail($person->email) : $person->email,
            // Masked, with something behind the mask to show.
            'contactHidden' => $hideContacts && (filled($person->phone) || filled($person->email)),
            'role' => $person->isOrganizer()
                ? 'organizer'
                : ($managerRoles->isNotEmpty() ? 'manager' : 'volunteer'),
            'areas' => $areas,
            'shiftsCount' => $person->signups->where('status', SignupStatus::Assigned)->count(),
            // An account holder logs in with a password (D19: managers);
            // people without one rely on magic links.
            'hasAccount' => filled($person->password),
            // Accounts sign in with email and password, not a link (D26).
            'getsLinks' => $person->getsMagicLinks(),
            'hasLink' => $person->magicLinks->isNotEmpty(),
            'linkLastUsedAt' => $person->magicLinks->first()?->last_used_at?->toIso8601String(),
            'linkRequested' => $person->link_requested_at !== null,
        ];
    }

    /**
     * Every digit but the last three, as a bullet: '+39 333 1234567' reads
     * '+•• ••• ••••567'. A number of six digits or fewer keeps none.
     */
    private static function maskPhone(?string $phone): ?string
    {
        if (blank($phone)) {
            return $phone;
        }

        $digits = preg_match_all('/\d/', $phone);
        $kept = $digits > 6 ? 3 : 0;
        $seen = 0;

        return preg_replace_callback('/\d/', function (array $digit) use (&$seen, $digits, $kept) {
            return ++$seen > $digits - $kept ? $digit[0] : '•';
        }, $phone);
    }

    /**
     * The first letter and the domain: 'anna.ricci@example.com' reads
     * 'a•••@example.com'.
     */
    private static function maskEmail(?string $email): ?string
    {
        if (blank($email)) {
            return $email;
        }

        [$local, $domain] = array_pad(explode('@', $email, 2), 2, null);

        return $domain === null ? '•••' : mb_substr($local, 0, 1).'•••@'.$domain;
    }
}
