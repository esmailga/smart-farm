<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Irrigation plans (per farm and crop, optionally one variety, one area and one season,
 * with a method, frequency, amount and water source for each growth stage) and the
 * waterings workers record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('irrigation_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_id')->constrained();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('season_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->boolean('auto_tasks')->default(true);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'crop_id']);
        });

        // What to do in one growth stage (or all year, with no stage).
        Schema::create('irrigation_plan_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('irrigation_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('growth_stage_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 16);                               // drip | sprinkler | flood | tanker | manual | rain_fed
            $table->unsignedSmallInteger('every_days')->nullable();     // null for rain-fed
            $table->decimal('litres_per_tree', 10, 2)->nullable();
            $table->decimal('hours', 6, 2)->nullable();
            $table->foreignUuid('irrigation_asset_id')->nullable()->constrained()->nullOnDelete(); // water source
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // One watering of an area (or the whole farm) or of some trees.
        Schema::create('waterings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('irrigation_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('irrigation_plan_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('irrigation_asset_id')->nullable()->constrained()->nullOnDelete();
            $table->date('watered_on');
            $table->string('method', 16);
            $table->decimal('hours', 6, 2)->nullable();
            $table->decimal('litres', 14, 2)->nullable();
            $table->unsignedInteger('plant_count')->default(0);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'watered_on']);
        });

        Schema::create('watering_plants', function (Blueprint $table) {
            $table->foreignUuid('watering_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->primary(['watering_id', 'plant_id']);
            $table->index('plant_id');
        });

        Schema::table('farms', function (Blueprint $table) {
            $table->boolean('irrigation_tasks')->default(true);
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::table('farms', fn (Blueprint $table) => $table->dropColumn('irrigation_tasks'));
        Schema::dropIfExists('watering_plants');
        Schema::dropIfExists('waterings');
        Schema::dropIfExists('irrigation_plan_lines');
        Schema::dropIfExists('irrigation_plans');
    }
};
