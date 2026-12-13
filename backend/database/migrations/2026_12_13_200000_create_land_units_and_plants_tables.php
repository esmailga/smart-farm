<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Flexible, self-referencing map hierarchy: field > block > row, greenhouse > bed, ...
        Schema::create('land_units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('type', 32);
            $table->string('name');
            $table->string('code', 32)->nullable();
            $table->magellanGeometry('geometry', 4326)->nullable(); // Polygon or LineString
            $table->decimal('area_m2', 14, 2)->nullable();   // canonical: m², computed from geometry
            $table->decimal('length_m', 12, 2)->nullable();  // canonical: m, for rows drawn as lines
            $table->string('color', 9)->nullable();
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'parent_id']);
            $table->spatialIndex('geometry');
        });

        // Added after the table exists: the primary key must be in place first.
        Schema::table('land_units', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('land_units')->nullOnDelete();
        });

        DB::statement('CREATE UNIQUE INDEX land_units_farm_code_unique ON land_units (farm_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL');
        DB::statement('ALTER TABLE land_units ADD CONSTRAINT land_units_not_own_parent CHECK (parent_id IS NULL OR parent_id <> id)');

        Schema::create('plants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tag_code', 32);                 // printed on the QR / NFC tag
            $table->magellanPoint('location', 4326)->nullable();
            $table->unsignedInteger('row_no')->nullable();
            $table->unsignedInteger('position_no')->nullable();
            $table->date('planted_at')->nullable();
            $table->string('source')->nullable();            // nursery, seed lot, ...
            $table->string('status', 32)->default('healthy');
            $table->unsignedTinyInteger('health_score')->nullable(); // 0-100
            $table->decimal('height_cm', 8, 2)->nullable();
            $table->decimal('canopy_diameter_cm', 8, 2)->nullable();
            $table->decimal('trunk_circumference_cm', 8, 2)->nullable();
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->uuid('import_batch_id')->nullable()->index(); // grid / file import that created it
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'land_unit_id']);
            $table->index(['farm_id', 'status']);
            $table->spatialIndex('location');
        });

        // Tag codes are unique inside an organization, so a scanned tag always finds one plant.
        DB::statement('CREATE UNIQUE INDEX plants_org_tag_unique ON plants (organization_id, tag_code) WHERE deleted_at IS NULL');
        DB::statement('ALTER TABLE plants ADD CONSTRAINT plants_health_score_check CHECK (health_score IS NULL OR health_score <= 100)');
    }

    public function down(): void
    {
        Schema::dropIfExists('plants');
        Schema::dropIfExists('land_units');
    }
};
