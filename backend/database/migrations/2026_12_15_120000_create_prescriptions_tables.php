<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prescriptions written by the doctor for a case (versioned; a signed version is never
 * changed, a new version replaces it), one task per application, what was actually used
 * from stock, and the safety intervals that follow a spray: no harvest before the PHI
 * ends, no entry before the REI ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prescriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('diagnosis_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('version')->default(1);
            $table->uuid('supersedes_id')->nullable();
            $table->string('status', 16);                       // draft | signed | superseded | cancelled | completed
            $table->date('starts_on');
            $table->unsignedSmallInteger('applications')->default(1);
            $table->unsignedSmallInteger('interval_days')->default(0);
            $table->unsignedSmallInteger('follow_up_days')->default(7);
            $table->text('instructions')->nullable();
            $table->text('safety_notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('signed_name')->nullable();          // as signed, kept if the user is renamed
            $table->timestamp('signed_at')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['health_case_id', 'version']);
        });
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->foreign('supersedes_id')->references('id')->on('prescriptions')->nullOnDelete();
        });

        Schema::create('prescription_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('prescription_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            $table->string('name');                             // product name, or a practice such as pruning
            $table->string('active_ingredient')->nullable();
            $table->decimal('dose', 14, 4)->nullable();
            $table->string('dose_unit', 24)->nullable();
            $table->string('method', 24)->nullable();
            $table->unsignedSmallInteger('phi_days')->nullable();
            $table->unsignedSmallInteger('rei_hours')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('prescription_applications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('prescription_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->date('due_on');
            $table->string('status', 16);                       // pending | done | cancelled
            $table->foreignUuid('task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->foreignUuid('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['prescription_id', 'sequence']);
        });

        Schema::create('prescription_application_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('prescription_application_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('prescription_line_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 18, 6);
            $table->string('unit', 16);
            $table->foreignUuid('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        // A spray (prescription or fertilizer with a PHI / REI) on plants, an area or the whole farm.
        Schema::create('spray_restrictions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('prescription_application_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('fertilizer_application_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('products');
            $table->timestamp('applied_at');
            $table->date('harvest_allowed_on')->nullable();     // first day a harvest is allowed
            $table->timestamp('entry_allowed_at')->nullable();  // end of the re-entry interval
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['farm_id', 'harvest_allowed_on']);
            $table->index(['farm_id', 'entry_allowed_at']);
        });

        Schema::create('spray_restriction_plants', function (Blueprint $table) {
            $table->foreignUuid('spray_restriction_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->primary(['spray_restriction_id', 'plant_id']);
            $table->index('plant_id');
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignUuid('health_case_id')->nullable()->after('equipment_id')->constrained()->nullOnDelete();
        });

        Schema::table('harvests', function (Blueprint $table) {
            $table->text('phi_override_reason')->nullable();
            $table->foreignUuid('phi_override_by')->nullable()->constrained('users')->nullOnDelete();
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::table('harvests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('phi_override_by');
            $table->dropColumn('phi_override_reason');
        });
        Schema::table('tasks', fn (Blueprint $table) => $table->dropConstrainedForeignId('health_case_id'));
        Schema::dropIfExists('spray_restriction_plants');
        Schema::dropIfExists('spray_restrictions');
        Schema::dropIfExists('prescription_application_items');
        Schema::dropIfExists('prescription_applications');
        Schema::dropIfExists('prescription_lines');
        Schema::dropIfExists('prescriptions');
    }
};
