<?php

use Database\Seeders\BillingSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 5 reference data for existing installs: the Satellite Imagery add-on.
 * The seeder only adds what is missing, so prices an admin set are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A fresh install seeds everything after migrating.
        if (! DB::table('features')->exists()) {
            return;
        }
        app(BillingSeeder::class)->run();
    }

    public function down(): void {}
};
