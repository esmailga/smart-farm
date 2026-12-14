<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Health knowledge base: symptoms, conditions (diseases, pests, deficiencies...), the
 * symptoms and crops of each condition, and treatments by active ingredient with dose
 * ranges. Global rows (organization_id NULL) are curated by the platform; organizations
 * add their own or customise a global one with a copy (base_id), like the crop catalogue.
 *
 * Other records store root ids (base_id ?? id) of symptoms, conditions and crops, so
 * renaming or customising never breaks history or reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        $catalogue = function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('base_id')->nullable();
            $table->string('code', 60);
            $table->jsonb('name');
            $table->jsonb('description')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
        };

        Schema::create('symptoms', function (Blueprint $table) use ($catalogue) {
            $catalogue($table);
            $table->string('affected_part', 32);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'base_id']);
        });

        Schema::create('health_conditions', function (Blueprint $table) use ($catalogue) {
            $catalogue($table);
            $table->string('type', 32);
            $table->string('scientific_name')->nullable();
            $table->jsonb('favourable_conditions')->nullable();
            $table->jsonb('management')->nullable();
            // Starter content written for the platform: shown as "needs expert review" until an admin clears it.
            $table->boolean('needs_review')->default(false);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'base_id']);
        });

        foreach (['symptoms', 'health_conditions'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->foreign('base_id')->references('id')->on($name)->cascadeOnDelete();
            });
            DB::statement("CREATE UNIQUE INDEX {$name}_global_code_unique ON {$name} (code) WHERE organization_id IS NULL AND deleted_at IS NULL");
            DB::statement("CREATE UNIQUE INDEX {$name}_org_code_unique ON {$name} (organization_id, code) WHERE organization_id IS NOT NULL AND base_id IS NULL AND deleted_at IS NULL");
            DB::statement("CREATE UNIQUE INDEX {$name}_org_override_unique ON {$name} (organization_id, base_id) WHERE base_id IS NOT NULL AND deleted_at IS NULL");
        }

        // The symptoms of a condition with a weight (1 = sometimes seen, 5 = the telltale sign).
        // Belongs to the condition row (a customised copy has its own links); symptom_id is a root id.
        Schema::create('health_condition_symptoms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_condition_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('symptom_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weight')->default(3);
            $table->timestamps();
            $table->unique(['health_condition_id', 'symptom_id']);
            $table->index('symptom_id');
        });

        // Crops a condition affects (root crop ids). No crops = any crop.
        Schema::create('health_condition_crops', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_condition_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['health_condition_id', 'crop_id']);
            $table->index('crop_id');
        });

        // Treatment options for a condition (chemical, biological or cultural).
        Schema::create('treatments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_condition_id')->constrained()->cascadeOnDelete();
            $table->jsonb('name');
            $table->string('kind', 24);
            $table->jsonb('notes')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
        });

        // An active ingredient with a dose range, optionally for one crop.
        Schema::create('treatment_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('treatment_id')->constrained()->cascadeOnDelete();
            $table->string('active_ingredient');
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('dose_min', 12, 4)->nullable();
            $table->decimal('dose_max', 12, 4)->nullable();
            $table->string('dose_unit', 24)->nullable();
            $table->string('method', 24);
            $table->unsignedSmallInteger('repeats')->nullable();
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->unsignedSmallInteger('phi_days')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // Safety details for products used in prescriptions. Re-entry is kept in hours
        // (labels give 4, 12, 24 or 48 hours), replacing the earlier days field.
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->string('registration_number', 64)->nullable()->after('active_ingredient');
            $table->string('formulation', 32)->nullable()->after('registration_number');
            $table->string('toxicity_class', 8)->nullable()->after('formulation');
            $table->unsignedSmallInteger('rei_hours')->nullable()->after('phi_days');
        });
        DB::statement('UPDATE inventory_items SET rei_hours = LEAST(rei_days * 24, 65535) WHERE rei_days IS NOT NULL');
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn('rei_days');
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('rei_days')->nullable()->after('phi_days');
        });
        DB::statement('UPDATE inventory_items SET rei_days = CEIL(rei_hours / 24.0) WHERE rei_hours IS NOT NULL');
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn(['registration_number', 'formulation', 'toxicity_class', 'rei_hours']);
        });
        Schema::dropIfExists('treatment_lines');
        Schema::dropIfExists('treatments');
        Schema::dropIfExists('health_condition_crops');
        Schema::dropIfExists('health_condition_symptoms');
        Schema::dropIfExists('health_conditions');
        Schema::dropIfExists('symptoms');
    }
};
