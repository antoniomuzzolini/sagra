<?php

namespace Database\Factories;

use App\Enums\AreaFamily;
use App\Models\Area;
use App\Models\Event;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Area>
 */
class AreaFactory extends Factory
{
    /**
     * Each area gets its own name. Areas will be grouped into departments by
     * name (step 5.2), so a test that means the same Cucina in two editions,
     * or two areas with one name, says so with an explicit name.
     */
    private static int $serial = 0;

    public function definition(): array
    {
        return [
            'event_id' => Event::factory(),
            'name' => 'Area '.++self::$serial,
            'family' => AreaFamily::FoodService,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Area $area) {
            $area->tenant_id ??= $area->event->tenant_id;
        });
    }
}
