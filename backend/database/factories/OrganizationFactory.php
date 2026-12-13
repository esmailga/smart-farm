<?php

namespace Database\Factories;

use App\Domains\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Organization> */
class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'default_locale' => 'ar',
            'timezone' => 'Asia/Aden',
            'country_code' => 'YE',
            'currency' => 'YER',
            'is_active' => true,
        ];
    }
}
