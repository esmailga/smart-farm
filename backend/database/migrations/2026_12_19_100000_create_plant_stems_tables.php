<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Crops that grow in mats (banana): one mapped plant is the mat (the corm under the
 * ground) and carries up to N pseudostems ("stems") at different ages. Each stem
 * bears one bunch and is then cut; a sucker of the same mat takes over.
 *
 * Adds: the crop setting (max_stems), the stems, desuckering rounds, the stem a
 * fruit count or a harvest came from, stems affected by a health case, and tasks
 * that repeat (the next desuckering round).
 */
return new class extends Migration
{
    public function up(): void
    {
        // null: the crop grows one stem per plant. A number: it grows in mats with up to that many stems kept.
        Schema::table('crops', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_stems')->nullable()->after('harvest_part');
        });

        Schema::create('plant_stems', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');                // 1, 2, 3... inside the mat, never reused
            $table->string('role', 16)->nullable();                // mother | daughter | granddaughter | follower; null: an extra sucker
            $table->string('sucker_type', 8)->nullable();          // sword | water
            $table->date('appeared_on')->nullable();
            $table->string('stage', 16)->default('growing');       // growing | bunch_emerged | ready | harvested
            $table->date('bunch_emerged_on')->nullable();
            $table->unsignedSmallInteger('hands')->nullable();
            $table->unsignedSmallInteger('fingers')->nullable();
            $table->date('harvested_on')->nullable();
            $table->decimal('bunch_weight_kg', 8, 2)->nullable();
            $table->foreignUuid('harvest_id')->nullable()->constrained()->nullOnDelete();
            $table->date('removed_on')->nullable();                 // set: the stem is no longer on the mat
            $table->string('removal_reason', 16)->nullable();      // harvested | desuckered | died | toppled | other
            $table->string('previous_role', 16)->nullable();       // role before the last automatic move up (for undo)
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['plant_id', 'removed_on']);
            $table->index(['farm_id', 'stage']);
        });
        DB::statement('CREATE UNIQUE INDEX plant_stems_plant_number_unique ON plant_stems (plant_id, number)');
        // One mother, one daughter... per mat among the stems still on it.
        DB::statement('CREATE UNIQUE INDEX plant_stems_plant_role_unique ON plant_stems (plant_id, role) WHERE role IS NOT NULL AND removed_on IS NULL AND deleted_at IS NULL');
        DB::statement('ALTER TABLE plant_stems ADD CONSTRAINT plant_stems_removed_reason CHECK ((removed_on IS NULL) = (removal_reason IS NULL))');

        // A desuckering round on one mat: how many unwanted suckers were cut out.
        Schema::create('desuckerings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->date('done_on');
            $table->unsignedSmallInteger('removed_count')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['plant_id', 'done_on']);
            $table->index(['farm_id', 'done_on']);
        });

        Schema::table('fruit_counts', function (Blueprint $table) {
            $table->foreignUuid('plant_stem_id')->nullable()->after('plant_id')->constrained()->nullOnDelete();
        });

        Schema::create('health_case_stems', function (Blueprint $table) {
            $table->foreignUuid('health_case_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_stem_id')->constrained()->cascadeOnDelete();
            $table->primary(['health_case_id', 'plant_stem_id']);
            $table->index('plant_stem_id');
        });

        // A task that comes back: finishing it opens the next one this many days later.
        Schema::table('tasks', function (Blueprint $table) {
            $table->unsignedSmallInteger('repeat_every_days')->nullable()->after('due_on');
        });

        // Banana grows in mats; growers keep up to 4 stems (mother, daughter, granddaughter, follower).
        DB::table('crops')->where('code', 'banana')->update(['max_stems' => 4]);

        // Every banana already on a map gets one mother stem, dated from its planting.
        DB::statement(<<<'SQL'
            INSERT INTO plant_stems (id, organization_id, farm_id, plant_id, number, role, appeared_on, stage, created_at, updated_at, sync_version)
            SELECT gen_random_uuid(), p.organization_id, p.farm_id, p.id, 1, 'mother', p.planted_at, 'growing', now(), now(), nextval('sync_version_seq')
            FROM plants p
            JOIN crops c ON c.id = p.crop_id
            WHERE p.deleted_at IS NULL AND c.max_stems IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('repeat_every_days');
        });
        Schema::dropIfExists('health_case_stems');
        Schema::table('fruit_counts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plant_stem_id');
        });
        Schema::dropIfExists('desuckerings');
        Schema::dropIfExists('plant_stems');
        Schema::table('crops', function (Blueprint $table) {
            $table->dropColumn('max_stems');
        });
    }
};
