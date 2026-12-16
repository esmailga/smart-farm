<?php

use Database\Seeders\BillingSeeder;
use Database\Seeders\CropCatalogueSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 reference data for existing installs: the qat bundle unit, more qat
 * varieties and the Fruit Tracking add-on. The seeders only add what is missing,
 * so sizes and names an admin changed are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A fresh install seeds everything after migrating.
        if (! DB::table('crops')->exists()) {
            return;
        }
        app(ReferenceDataSeeder::class)->run();
        app(CropCatalogueSeeder::class)->run();
        app(BillingSeeder::class)->run();
    }

    public function down(): void {}
};
