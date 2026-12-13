<?php

namespace Database\Factories;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Farm> */
class FarmFactory extends Factory
{
    protected $model = Farm::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => fake()->unique()->words(2, true),
            'code' => strtoupper(fake()->unique()->bothify('F-###')),
            'timezone' => 'Asia/Aden',
            'area_m2' => fake()->numberBetween(5_000, 500_000),
            'is_active' => true,
        ];
    }
}
