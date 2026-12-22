<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            AccessSeeder::class,
            BillingSeeder::class,
            CropCatalogueSeeder::class,
            EquipmentTypeSeeder::class,
            CropCalendarSeeder::class,
            PlanBlueprintSeeder::class,
            HealthKnowledgeSeeder::class,
        ]);

        if (app()->environment('local')) {
            $this->call(DemoSeeder::class);
        }
    }
}
