<?php

namespace Database\Factories;

use App\Enums\AreaFamily;
use App\Models\Department;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    private static int $serial = 0;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => 'Reparto '.++self::$serial,
            'family' => AreaFamily::FoodService,
        ];
    }
}
