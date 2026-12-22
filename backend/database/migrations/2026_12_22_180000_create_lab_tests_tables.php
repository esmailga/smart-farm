<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Soil, irrigation water and leaf tests: where and when the sample was taken, the numbers,
 * what was seen in the field and the reviewer's advice. What counts as low or high is set by
 * the platform (measurement_ranges); until it is, numbers have no label.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_tests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);                                                              // soil | water | leaf
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();         // null: the whole farm
            $table->foreignUuid('irrigation_asset_id')->nullable()->constrained()->nullOnDelete();  // water: the well, pump or tank
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->date('sampled_on');
            $table->foreignUuid('sampled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('depth_from_cm')->nullable();
            $table->unsignedSmallInteger('depth_to_cm')->nullable();
            $table->unsignedSmallInteger('spots')->nullable();                                      // places mixed into one sample
            $table->string('lab_name')->nullable();
            $table->string('texture', 16)->nullable();
            $table->jsonb('field_check')->nullable();                                               // {drainage: slow, ...}
            $table->text('notes')->nullable();
            $table->text('advice')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('changed_after_review_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'kind', 'sampled_on']);
        });

        Schema::create('lab_test_results', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('lab_test_id')->constrained()->cascadeOnDelete();
            $table->string('measurement', 24);
            $table->string('method', 24)->nullable();
            $table->decimal('value', 14, 4);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['lab_test_id', 'measurement']);
        });

        Schema::create('lab_test_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('lab_test_id')->constrained()->cascadeOnDelete();
            $table->string('type', 8);                                                              // report | photo
            $table->string('disk', 32);
            $table->string('path');
            $table->string('name');
            $table->string('mime', 64);
            $table->unsignedInteger('size');
            $table->foreignUuid('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('measurement_ranges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 8);
            $table->string('measurement', 24);
            $table->foreignUuid('crop_id')->nullable()->constrained()->cascadeOnDelete();           // null: every crop
            $table->string('method', 24)->nullable();                                               // null: any method
            $table->decimal('low_below', 14, 4)->nullable();
            $table->decimal('high_above', 14, 4)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX measurement_ranges_unique ON measurement_ranges (kind, measurement, crop_id, method) NULLS NOT DISTINCT');
        DB::statement('ALTER TABLE measurement_ranges ADD CONSTRAINT measurement_ranges_limits CHECK ((low_below IS NOT NULL OR high_above IS NOT NULL) AND (low_below IS NULL OR high_above IS NULL OR low_below <= high_above))');

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('measurement_ranges');
        Schema::dropIfExists('lab_test_files');
        Schema::dropIfExists('lab_test_results');
        Schema::dropIfExists('lab_tests');
    }
};
