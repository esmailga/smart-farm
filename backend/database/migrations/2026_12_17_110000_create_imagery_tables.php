<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5, satellite imagery: the Sentinel-2 scenes processed for each farm, the
 * coloured index overlays shown on the map, index statistics per area and scene,
 * and the alerts raised when an area's NDVI falls.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per farm and scene, also for scenes that were too cloudy, so they are not processed again.
        Schema::create('imagery_scenes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->string('scene_key', 96);                   // e.g. S2A_38PLB_20261107_0_L2A
            $table->string('platform', 32)->nullable();
            $table->timestamp('acquired_at');
            $table->date('acquired_on');                       // farm's local day
            $table->decimal('scene_cloud_pct', 5, 2)->nullable();
            $table->boolean('usable')->default(false);         // at least one area was clear enough
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['farm_id', 'scene_key']);
            $table->index(['farm_id', 'acquired_on']);
        });

        Schema::create('imagery_overlays', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('imagery_scene_id')->constrained()->cascadeOnDelete();
            $table->string('index', 8);                        // ndvi | ndre | ndwi | evi
            $table->string('path');                            // PNG on the imagery disk
            $table->jsonb('coordinates');                      // [[lon, lat] x 4] top-left, top-right, bottom-right, bottom-left
            $table->timestamps();
            $table->unique(['imagery_scene_id', 'index']);
        });

        Schema::create('imagery_stats', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('imagery_scene_id')->constrained()->cascadeOnDelete();
            $table->date('acquired_on');
            $table->string('index', 8);
            $table->decimal('mean', 6, 4);
            $table->decimal('min', 6, 4)->nullable();
            $table->decimal('max', 6, 4)->nullable();
            $table->decimal('p10', 6, 4)->nullable();
            $table->decimal('p90', 6, 4)->nullable();
            $table->decimal('std', 6, 4)->nullable();
            $table->unsignedInteger('pixels');                 // clear 10 m pixels used
            $table->decimal('cloud_pct', 5, 2)->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['land_unit_id', 'imagery_scene_id', 'index']);
            $table->index(['farm_id', 'index', 'acquired_on']);
        });

        Schema::create('imagery_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('imagery_scene_id')->constrained()->cascadeOnDelete();
            $table->date('acquired_on');
            $table->string('index', 8);
            $table->decimal('value', 6, 4);
            $table->decimal('baseline', 6, 4);                 // average of the earlier clear scenes
            $table->decimal('drop_pct', 5, 2);
            $table->timestamp('notified_at')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['land_unit_id', 'imagery_scene_id', 'index']);
            $table->index(['farm_id', 'acquired_on']);
        });

        Schema::table('farms', function (Blueprint $table) {
            $table->timestamp('imagery_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('farms', fn (Blueprint $table) => $table->dropColumn('imagery_checked_at'));
        Schema::dropIfExists('imagery_alerts');
        Schema::dropIfExists('imagery_stats');
        Schema::dropIfExists('imagery_overlays');
        Schema::dropIfExists('imagery_scenes');
    }
};
