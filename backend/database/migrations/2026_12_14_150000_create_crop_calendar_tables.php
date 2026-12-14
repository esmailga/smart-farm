<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When each growth stage is expected. Platform default (organization null), an organization's
        // own (farm null) or one farm's. A variety's calendar wins over its crop's.
        Schema::create('crop_calendars', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('mode', 8)->default('days');          // days | months
            $table->string('reference', 16)->nullable();         // days counted from: planting | season
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
        });
        DB::statement("CREATE UNIQUE INDEX crop_calendars_scope_unique ON crop_calendars (COALESCE(organization_id::text, ''), COALESCE(farm_id::text, ''), crop_id, COALESCE(crop_variety_id::text, ''))");

        Schema::create('crop_calendar_stages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('crop_calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('growth_stage_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('starts_at');   // day number, or month 1-12
            $table->unsignedSmallInteger('ends_at');
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['crop_calendar_id', 'growth_stage_id']);
        });

        // A growth stage seen in the field, for some plants or a whole area.
        Schema::create('stage_observations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_id')->constrained();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('growth_stage_id')->constrained();
            $table->date('observed_on');
            $table->unsignedInteger('plant_count')->default(0);
            $table->foreignUuid('crop_calendar_id')->nullable()->constrained()->nullOnDelete();
            $table->date('expected_from')->nullable();
            $table->date('expected_to')->nullable();
            $table->integer('deviation_days')->nullable(); // < 0 ahead of the calendar, > 0 behind
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['farm_id', 'observed_on']);
        });

        Schema::create('stage_observation_plants', function (Blueprint $table) {
            $table->foreignUuid('stage_observation_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->primary(['stage_observation_id', 'plant_id']);
            $table->index('plant_id');
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('stage_observation_plants');
        Schema::dropIfExists('stage_observations');
        Schema::dropIfExists('crop_calendar_stages');
        Schema::dropIfExists('crop_calendars');
    }
};
