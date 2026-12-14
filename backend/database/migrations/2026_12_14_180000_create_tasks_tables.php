<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasks assigned to workers (by hand, from fertilization plans or from equipment service
 * reminders), with each worker marking their own part done, and the switches that let
 * workers create their own tasks (per farm, with a per-worker override).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 24)->default('general');
            $table->string('title');
            $table->text('description')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status', 16)->default('open');
            $table->string('source', 24)->default('manual');
            $table->foreignUuid('fertilization_plan_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('equipment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source_key')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'status', 'due_on']);
            // An automatic task is created once per source (e.g. a plan line in one season).
            $table->unique(['organization_id', 'source_key']);
        });

        Schema::create('task_assignees', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('task_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('fertilizer_application_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['task_id', 'user_id']);
            $table->index(['user_id', 'completed_at']);
        });

        Schema::table('farms', function (Blueprint $table) {
            $table->boolean('workers_create_tasks')->default(false);
        });
        Schema::table('farm_user', function (Blueprint $table) {
            // null: follow the farm's switch.
            $table->boolean('can_create_tasks')->nullable();
        });
        Schema::table('fertilization_plans', function (Blueprint $table) {
            $table->boolean('auto_tasks')->default(true);
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::table('fertilization_plans', fn (Blueprint $table) => $table->dropColumn('auto_tasks'));
        Schema::table('farm_user', fn (Blueprint $table) => $table->dropColumn('can_create_tasks'));
        Schema::table('farms', fn (Blueprint $table) => $table->dropColumn('workers_create_tasks'));
        Schema::dropIfExists('task_assignees');
        Schema::dropIfExists('tasks');
    }
};
