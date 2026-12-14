<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Wells, pumps, tanks and valves (points) and pipe lines (lines) on a farm map.
        Schema::create('irrigation_assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('name');
            $table->string('code', 32)->nullable();
            $table->magellanGeometry('geometry', 4326)->nullable(); // Point, or LineString for pipes
            $table->decimal('length_m', 12, 2)->nullable();          // pipes, computed from the line
            $table->string('condition', 16)->default('working');
            $table->decimal('depth_m', 8, 2)->nullable();            // wells
            $table->decimal('capacity_m3', 12, 2)->nullable();       // tanks
            $table->decimal('flow_rate_m3h', 10, 2)->nullable();     // wells and pumps
            $table->unsignedInteger('diameter_mm')->nullable();      // pipes
            $table->foreignUuid('equipment_id')->nullable()->constrained('equipment')->nullOnDelete(); // a pump's machine record
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->spatialIndex('geometry');
            $table->index(['farm_id', 'type']);
        });
        DB::statement('CREATE UNIQUE INDEX irrigation_assets_farm_code_unique ON irrigation_assets (farm_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL');

        // The areas a valve waters.
        Schema::create('irrigation_asset_land_unit', function (Blueprint $table) {
            $table->foreignUuid('irrigation_asset_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->constrained()->cascadeOnDelete();
            $table->primary(['irrigation_asset_id', 'land_unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('irrigation_asset_land_unit');
        Schema::dropIfExists('irrigation_assets');
    }
};
