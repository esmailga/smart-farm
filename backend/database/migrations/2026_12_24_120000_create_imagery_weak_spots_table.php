<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Patches inside an area whose vegetation index is well below the rest of that area. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imagery_weak_spots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('imagery_scene_id')->constrained()->cascadeOnDelete();
            $table->string('index', 8);                        // ndvi | ndre | ndwi | evi
            $table->magellanPolygon('geometry', 4326);         // follows the edges of the 10 m pixels
            $table->unsignedInteger('area_m2');
            $table->decimal('value', 6, 4);                    // average inside the spot
            $table->decimal('usual', 6, 4);                    // middle value of the whole area in the same image
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['imagery_scene_id', 'index']);
            $table->index(['land_unit_id', 'index']);
        });

        // Scenes stored before weak spots existed are not checked yet; recent ones are read again.
        Schema::table('imagery_scenes', function (Blueprint $table) {
            $table->boolean('weak_spots_checked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('imagery_scenes', fn (Blueprint $table) => $table->dropColumn('weak_spots_checked'));
        Schema::dropIfExists('imagery_weak_spots');
    }
};
