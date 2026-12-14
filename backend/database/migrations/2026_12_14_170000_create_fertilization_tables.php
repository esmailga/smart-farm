<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fertilization plans (per farm and crop, with a fixed amount for each section or the whole
 * farm, tied to crop calendar stages) and the applications workers record against them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fertilization_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_id')->constrained();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('season_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('approval_note')->nullable();
            $table->timestamp('changed_after_approval_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'crop_id']);
        });

        Schema::create('fertilization_plan_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('fertilization_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('growth_stage_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('item_id')->constrained('inventory_items');
            $table->string('method', 24);
            $table->string('timing')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // A fixed amount for one section, or for the whole farm (land_unit_id null).
        Schema::create('fertilization_plan_amounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('fertilization_plan_line_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->string('unit', 16);
            $table->timestamps();
        });

        Schema::create('fertilizer_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fertilization_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('fertilization_plan_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('item_id')->constrained('inventory_items');
            $table->foreignUuid('warehouse_id')->constrained();
            $table->string('method', 24);
            $table->date('applied_on');
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'applied_on']);
        });

        // The actual amount used in each section (or the whole farm); each is one stock movement.
        Schema::create('fertilizer_application_areas', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('fertilizer_application_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->string('unit', 16);
            $table->decimal('planned_quantity', 18, 6)->nullable();
            $table->string('planned_unit', 16)->nullable();
            $table->foreignUuid('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('fertilizer_application_areas');
        Schema::dropIfExists('fertilizer_applications');
        Schema::dropIfExists('fertilization_plan_amounts');
        Schema::dropIfExists('fertilization_plan_lines');
        Schema::dropIfExists('fertilization_plans');
    }
};
