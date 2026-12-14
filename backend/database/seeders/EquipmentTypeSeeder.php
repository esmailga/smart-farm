<?php

namespace Database\Seeders;

use App\Domains\Equipment\Models\EquipmentType;
use Illuminate\Database\Seeder;

/** The platform's equipment types. Organizations add their own next to these. Re-seeding keeps edits. */
class EquipmentTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            ['tractor', 'Tractor', 'جرار', true],
            ['sprayer', 'Sprayer', 'رشاشة', false],
            ['pump', 'Water pump', 'مضخة مياه', true],
            ['generator', 'Generator', 'مولد كهربائي', true],
            ['vehicle', 'Vehicle', 'مركبة', false],
            ['other', 'Other', 'أخرى', false],
        ];

        foreach ($types as $sort => [$code, $en, $ar, $hours]) {
            EquipmentType::query()->withoutGlobalScopes()->whereNull('organization_id')->firstOrCreate(
                ['code' => $code, 'organization_id' => null],
                ['name' => ['en' => $en, 'ar' => $ar], 'tracks_hours' => $hours, 'sort' => $sort],
            );
        }
    }
}
