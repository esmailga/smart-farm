<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Health cases: a problem reported on plants or an area, the doctor's examinations,
 * diagnoses (provisional until confirmed) and lab samples. Symptom and condition ids
 * are knowledge base root ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_cases', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');                 // per organization, shown as #12
            $table->string('target', 16);                     // plants | area
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 24);
            $table->string('status', 24);
            $table->string('severity', 16);
            $table->string('priority', 16);
            $table->text('description')->nullable();
            $table->foreignUuid('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->foreignUuid('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('outcome', 24)->nullable();
            $table->text('closing_note')->nullable();
            $table->foreignUuid('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['organization_id', 'number']);
            $table->index(['farm_id', 'status']);
        });

        Schema::create('health_case_plants', function (Blueprint $table) {
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->primary(['health_case_id', 'plant_id']);
            $table->index('plant_id');
        });

        Schema::create('health_case_examinations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->date('examined_on');
            $table->string('severity', 16);
            $table->unsignedTinyInteger('percent_affected')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('examined_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
        });

        // Symptoms seen: when the case was reported (examination null) or at an examination.
        Schema::create('health_case_symptoms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('health_case_examination_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('symptom_id')->constrained();
            $table->timestamps();
            $table->index(['health_case_id', 'symptom_id']);
        });

        Schema::create('health_case_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('health_case_examination_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('mime', 64);
            $table->unsignedInteger('size');
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('diagnoses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('health_condition_id')->constrained();
            $table->string('confidence', 16);
            $table->string('status', 16);
            $table->text('notes')->nullable();
            $table->foreignUuid('diagnosed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();   // when confirmed or ruled out
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['health_condition_id', 'status']);
        });

        Schema::create('lab_samples', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('diagnosis_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sample_type', 16);
            $table->date('collected_on');
            $table->string('lab_name')->nullable();
            $table->string('reference', 64)->nullable();
            $table->date('sent_on')->nullable();
            $table->date('result_on')->nullable();
            $table->text('result')->nullable();
            $table->string('result_disk', 32)->nullable();
            $table->string('result_path')->nullable();
            $table->string('result_name')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_samples');
        Schema::dropIfExists('diagnoses');
        Schema::dropIfExists('health_case_photos');
        Schema::dropIfExists('health_case_symptoms');
        Schema::dropIfExists('health_case_examinations');
        Schema::dropIfExists('health_case_plants');
        Schema::dropIfExists('health_cases');
    }
};
