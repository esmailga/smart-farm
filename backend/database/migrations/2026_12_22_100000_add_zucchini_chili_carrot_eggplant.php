<?php

use Database\Seeders\CropCalendarSeeder;
use Database\Seeders\CropCatalogueSeeder;
use Database\Seeders\HealthKnowledgeSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Zucchini, chili, carrot and eggplant for existing installs: the crops with their
 * varieties, stages and calendars, new diseases, and links to the existing ones.
 * The seeders only add what is missing, so what an admin changed is kept.
 */
return new class extends Migration
{
    private const CROPS = ['zucchini', 'chili', 'carrot', 'eggplant'];

    public function up(): void
    {
        // A fresh install seeds everything after migrating.
        if (! DB::table('crops')->exists()) {
            return;
        }
        app(CropCatalogueSeeder::class)->run();
        app(CropCalendarSeeder::class)->run();
        app(HealthKnowledgeSeeder::class)->run();
        app(HealthKnowledgeSeeder::class)->linkCrops(self::CROPS);

        // The Basic package allows as many crops as the catalogue has. A number an admin chose is kept.
        DB::table('package_features')
            ->whereIn('package_id', DB::table('packages')->where('code', 'basic')->select('id'))
            ->whereIn('feature_id', DB::table('features')->where('code', 'limits.max_crops')->select('id'))
            ->where('limit_value', 14)
            ->update(['limit_value' => 18]);
    }

    public function down(): void {}
};
