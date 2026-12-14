<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Crop catalogue. organization_id NULL = global (curated by the platform).
        // An organization changes a global item by saving its own copy with base_id
        // pointing at the global row (copy-on-write); the global row never changes.
        // Plants always point at the global (root) row, so reports stay comparable.
        Schema::create('crops', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('base_id')->nullable();
            $table->string('code', 40);
            $table->jsonb('name');
            $table->string('scientific_name')->nullable();
            $table->string('category', 32);
            $table->string('lifecycle', 32);
            $table->string('harvest_part', 32);
            $table->string('image_path')->nullable();
            $table->jsonb('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'base_id']);
        });
        Schema::table('crops', function (Blueprint $table) {
            $table->foreign('base_id')->references('id')->on('crops')->cascadeOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX crops_global_code_unique ON crops (code) WHERE organization_id IS NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX crops_org_code_unique ON crops (organization_id, code) WHERE organization_id IS NOT NULL AND base_id IS NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX crops_org_override_unique ON crops (organization_id, base_id) WHERE base_id IS NOT NULL AND deleted_at IS NULL');

        foreach (['crop_varieties', 'rootstocks'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->uuid('id')->primary();
                $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignUuid('crop_id')->constrained()->cascadeOnDelete(); // always the root crop
                $table->uuid('base_id')->nullable();
                $table->string('code', 40)->nullable();
                $table->jsonb('name');
                $table->jsonb('notes')->nullable();
                if ($name === 'crop_varieties') {
                    $table->string('origin')->nullable();
                }
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->unsignedBigInteger('sync_version')->default(0)->index();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['crop_id', 'organization_id']);
            });
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->foreign('base_id')->references('id')->on($name)->cascadeOnDelete();
            });
            DB::statement("CREATE UNIQUE INDEX {$name}_global_code_unique ON {$name} (crop_id, code) WHERE organization_id IS NULL AND code IS NOT NULL AND deleted_at IS NULL");
            DB::statement("CREATE UNIQUE INDEX {$name}_org_override_unique ON {$name} (organization_id, base_id) WHERE base_id IS NOT NULL AND deleted_at IS NULL");
        }

        // BBCH principal growth stages per crop (global, curated by the platform).
        Schema::create('growth_stages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('crop_id')->constrained()->cascadeOnDelete();
            $table->string('bbch_code', 3);
            $table->jsonb('name');
            $table->jsonb('description')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['crop_id', 'bbch_code']);
        });

        Schema::table('plants', function (Blueprint $table) {
            $table->foreignUuid('crop_id')->nullable()->after('land_unit_id')->constrained()->nullOnDelete();
            $table->foreignUuid('crop_variety_id')->nullable()->after('crop_id')->constrained()->nullOnDelete();
            $table->foreignUuid('rootstock_id')->nullable()->after('crop_variety_id')->constrained()->nullOnDelete();
            $table->index(['farm_id', 'crop_id']);
        });
    }

    public function down(): void
    {
        Schema::table('plants', function (Blueprint $table) {
            $table->dropIndex(['farm_id', 'crop_id']);
            $table->dropConstrainedForeignId('rootstock_id');
            $table->dropConstrainedForeignId('crop_variety_id');
            $table->dropConstrainedForeignId('crop_id');
        });
        Schema::dropIfExists('growth_stages');
        Schema::dropIfExists('rootstocks');
        Schema::dropIfExists('crop_varieties');
        Schema::dropIfExists('crops');
    }
};
