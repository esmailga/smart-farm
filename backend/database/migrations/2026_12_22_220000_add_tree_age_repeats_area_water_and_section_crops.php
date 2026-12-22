<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan lines for trees of one age range, fertilizer given again every few days, water per
 * square metre, and the crop sown on a section whose plants are not on the map one by one.
 */
return new class extends Migration
{
    private const PLAN_LINES = ['plan_blueprint_lines', 'fertilization_plan_lines', 'irrigation_plan_lines'];

    public function up(): void
    {
        foreach (self::PLAN_LINES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                $table->unsignedSmallInteger('age_from')->nullable();   // year of the tree's life, 1 = the first 12 months
                $table->unsignedSmallInteger('age_to')->nullable();     // that year included; null = no end
                if ($name === 'fertilization_plan_lines') {
                    $table->unsignedSmallInteger('every_days')->nullable();   // given again; null = once
                } else {
                    $table->decimal('litres_per_m2', 8, 2)->nullable();       // = mm
                }
            });
        }

        Schema::table('land_units', function (Blueprint $table): void {
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->date('planted_on')->nullable();
            $table->index(['farm_id', 'crop_id']);
        });
    }

    public function down(): void
    {
        Schema::table('land_units', function (Blueprint $table): void {
            $table->dropIndex(['farm_id', 'crop_id']);
            $table->dropConstrainedForeignId('crop_id');
            $table->dropConstrainedForeignId('crop_variety_id');
            $table->dropColumn('planted_on');
        });
        foreach (self::PLAN_LINES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['age_from', 'age_to', $name === 'fertilization_plan_lines' ? 'every_days' : 'litres_per_m2']));
        }
    }
};
