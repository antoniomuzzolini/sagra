<?php

namespace Tests\Feature\Manage;

use App\Models\Area;
use App\Models\Person;
use App\Models\PersonRole;

/**
 * The two people who run an area on the /me routes (roadmap step 0.5): the
 * organizer of its association and an area manager of that area. The
 * tests that took over from those on the organizer's routes (removed in
 * step 9.3) run once for each.
 */
trait RunsTheArea
{
    /**
     * @return array<string, array{string}>
     */
    public static function runners(): array
    {
        return [
            'organizer' => ['organizer'],
            'area manager' => ['manager'],
        ];
    }

    /**
     * The organizer of $area's association (the existing one, if any), or a
     * new area manager of $area.
     */
    protected function runner(string $who, Area $area): Person
    {
        if ($who === 'organizer') {
            return Person::query()->where('tenant_id', $area->tenant_id)->where('is_organizer', true)->first()
                ?? Person::factory()->organizer()->create(['tenant_id' => $area->tenant_id]);
        }

        $manager = Person::factory()->withPassword()->create(['tenant_id' => $area->tenant_id, 'name' => 'Responsabile']);
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $area->id]);

        return $manager;
    }
}
