<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A test can be asked for before its sample is taken (no sample date yet), alone or from a health case. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->date('sampled_on')->nullable()->change();                                       // null: asked for, not taken yet
            $table->foreignUuid('health_case_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at')->nullable();
            $table->date('due_on')->nullable();
            $table->text('request_note')->nullable();
            $table->jsonb('points')->nullable();                                                    // [{lng, lat}] where the sample was taken
        });
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignUuid('lab_test_id')->nullable()->index()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $table) => $table->dropConstrainedForeignId('lab_test_id'));
        DB::table('lab_tests')->whereNull('sampled_on')->delete();
        Schema::table('lab_tests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('health_case_id');
            $table->dropConstrainedForeignId('requested_by');
            $table->dropColumn(['requested_at', 'due_on', 'request_note', 'points']);
            $table->date('sampled_on')->nullable(false)->change();
        });
    }
};
