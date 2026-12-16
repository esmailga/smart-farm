<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4, fruit and harvest: fruit counts (one plant, or a sample of plants that is
 * scaled up to an area), tagged sample fruits and their measurements, harvest plans
 * (with a repeat interval for leaf crops such as qat), and cancelling or correcting
 * a logged harvest.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A count of fruit (or flowers) at one stage: on one plant, or on sample plants of an area.
        Schema::create('fruit_counts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('season_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 16);           // flower | fruit_set | young | mature | ripe
            $table->string('method', 16);          // full | sampled | estimated
            $table->date('counted_on');
            $table->unsignedInteger('count');      // one plant: its count; sampled: total on the sample plants
            $table->unsignedInteger('sample_size')->nullable();   // plants counted (sampled)
            $table->unsignedInteger('plants_total')->nullable();  // plants of the crop in the area (sampled)
            $table->unsignedBigInteger('estimated_total');        // fruit on the plant, or in the whole area
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'counted_on']);
            $table->index(['plant_id', 'counted_on']);
            $table->index(['land_unit_id', 'counted_on']);
        });

        Schema::create('fruit_count_samples', function (Blueprint $table) {
            $table->foreignUuid('fruit_count_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('count');
            $table->primary(['fruit_count_id', 'plant_id']);
            $table->index('plant_id');
        });

        // Single fruits tagged on sample plants and followed until they are picked or lost.
        Schema::create('fruits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->string('tag_code', 32);
            $table->string('position')->nullable();  // branch, side, height
            $table->date('set_on')->nullable();
            $table->string('status', 16)->default('growing');
            $table->date('status_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['plant_id', 'status']);
        });
        DB::statement('CREATE UNIQUE INDEX fruits_org_tag_unique ON fruits (organization_id, tag_code) WHERE deleted_at IS NULL');

        Schema::create('fruit_measurements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fruit_id')->constrained()->cascadeOnDelete();
            $table->date('measured_on');
            $table->decimal('diameter_mm', 8, 2)->nullable();
            $table->decimal('length_mm', 8, 2)->nullable();
            $table->decimal('weight_g', 10, 2)->nullable();
            $table->string('colour', 16)->nullable();
            $table->decimal('brix', 5, 2)->nullable();
            $table->text('defects')->nullable();
            $table->string('photo_path')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['fruit_id', 'measured_on']);
        });

        // A planned harvest (or qat cut) of an area, with the yield expected from it.
        Schema::create('harvest_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('season_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_id')->constrained();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->date('planned_on');
            $table->decimal('expected_kg', 18, 3)->nullable();
            $table->string('expected_source', 16)->default('manual'); // manual | fruit_count
            $table->decimal('avg_fruit_g', 10, 2)->nullable();
            $table->unsignedSmallInteger('repeat_every_days')->nullable(); // e.g. qat cut every 40 days
            $table->string('status', 16)->default('planned');            // planned | done | cancelled
            $table->foreignUuid('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('next_plan_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'status', 'planned_on']);
        });

        Schema::table('harvests', function (Blueprint $table) {
            $table->foreignUuid('harvest_plan_id')->nullable()->after('season_id')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('cut_number')->nullable();  // leaf crops: nth cut of the area this year
            $table->string('flush_trigger', 16)->nullable();          // leaf crops: rain | irrigation | tanker | other
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::table('harvests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('harvest_plan_id');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cut_number', 'flush_trigger', 'cancelled_at', 'cancel_reason']);
        });
        Schema::dropIfExists('harvest_plans');
        Schema::dropIfExists('fruit_measurements');
        Schema::dropIfExists('fruits');
        Schema::dropIfExists('fruit_count_samples');
        Schema::dropIfExists('fruit_counts');
    }
};
