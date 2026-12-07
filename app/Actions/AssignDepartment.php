<?php

namespace App\Actions;

use App\Models\Area;
use App\Models\Department;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * The one rule that gives an area without a department its department
 * (ADR-007, D28), for a new area and for the backfill alike: the
 * association's department whose normalized name is the area's, unless the
 * area's edition already uses it; if none is left, a new department, named
 * and typed as the area. Two areas of one edition never share a department,
 * so two same-named areas in one edition make two departments.
 *
 * @see docs/review/03-roadmap.md step 5.2
 */
final class AssignDepartment
{
    public function __invoke(Area $area): Department
    {
        return DB::transaction(function () use ($area) {
            // One assignment at a time per association (PostgreSQL; SQLite
            // has a single writer anyway): two same-named areas created at
            // once neither make two departments nor take one twice in an
            // edition. Not FOR UPDATE: inserting the area already holds
            // FOR KEY SHARE on the association, for its foreign key, and two
            // requests would each wait for the other's.
            Tenant::query()->whereKey($area->tenant_id)->lock('for no key update')->first();

            $name = Department::normalize($area->name);
            $taken = Area::query()
                ->where('event_id', $area->event_id)
                ->whereNotNull('department_id')
                ->pluck('department_id');

            $department = Department::query()
                ->where('tenant_id', $area->tenant_id)
                ->whereNotIn('id', $taken)
                ->orderBy('id')
                ->get()
                ->first(fn (Department $department) => Department::normalize($department->name) === $name)
                ?? Department::create([
                    'tenant_id' => $area->tenant_id,
                    'name' => Department::tidy($area->name),
                    'family' => $area->family,
                ]);

            $area->forceFill(['department_id' => $department->id])->save();

            return $department;
        });
    }
}
