<?php

use App\Domains\Blueprints\Services\BlueprintUpdates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blueprints: fertilization and irrigation plans written by the platform that clients start
 * their own plans from, and the link between a client's copy (crop, variety, rootstock, crop
 * calendar or plan) and the blueprint it came from, so later changes can be offered to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_blueprints', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 24);                     // fertilization_plan | irrigation_plan
            $table->foreignUuid('crop_id')->constrained();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('name');                          // {"ar": ..., "en": ...}
            $table->jsonb('notes')->nullable();
            $table->boolean('is_active')->default(true);    // offered to clients
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['kind', 'crop_id']);
        });

        Schema::create('plan_blueprint_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_blueprint_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('growth_stage_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 24);
            $table->jsonb('notes')->nullable();
            $table->unsignedInteger('sort')->default(0);
            // Fertilization: the product and its dose. Clients keep stock under their own names.
            $table->jsonb('product')->nullable();
            $table->decimal('quantity', 18, 6)->nullable();
            $table->string('unit', 16)->nullable();
            $table->string('basis', 16)->nullable();        // per_tree | per_hectare
            $table->jsonb('timing')->nullable();
            // Irrigation
            $table->unsignedSmallInteger('every_days')->nullable();
            $table->decimal('litres_per_tree', 10, 2)->nullable();
            $table->decimal('hours', 6, 2)->nullable();
            $table->timestamps();
        });

        // Which blueprint line a client's line came from (kept when the blueprint line is removed).
        foreach (['fertilization_plan_lines', 'irrigation_plan_lines'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->uuid('blueprint_line_id')->nullable()->index());
        }

        Schema::create('blueprint_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 24);                     // crop | crop_variety | rootstock | crop_calendar | fertilization_plan | irrigation_plan
            $table->uuid('subject_id');                     // the client's record
            $table->uuid('source_id');                      // the platform's record
            $table->jsonb('base');                          // the blueprint as last settled by the client, line by line
            $table->jsonb('applied')->nullable();           // amounts worked out from the blueprint's doses, per line
            $table->unsignedInteger('pending_count')->default(0);
            $table->string('notified_hash', 40)->nullable(); // the set of changes people were last told about
            $table->timestamps();
            $table->unique(['kind', 'subject_id']);
            $table->index(['kind', 'source_id']);
            $table->index(['organization_id', 'pending_count']);
        });

        app(BlueprintUpdates::class)->linkExisting();
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_links');
        foreach (['fertilization_plan_lines', 'irrigation_plan_lines'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('blueprint_line_id'));
        }
        Schema::dropIfExists('plan_blueprint_lines');
        Schema::dropIfExists('plan_blueprints');
    }
};
