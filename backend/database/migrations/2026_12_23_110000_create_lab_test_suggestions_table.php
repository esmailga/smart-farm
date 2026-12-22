<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How much a low or high number changes a fertilizer amount, and the changes suggested from a reviewed test. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('measurement_ranges', function (Blueprint $table) {
            $table->decimal('raise_percent', 5, 2)->nullable();                                      // when low; null: nothing is suggested
            $table->decimal('reduce_percent', 5, 2)->nullable();                                     // when high
        });

        Schema::create('lab_test_suggestions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('lab_test_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fertilization_plan_line_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('fertilization_plan_amount_id')->nullable()->constrained()->nullOnDelete(); // null: the amount is gone
            $table->jsonb('reasons');                                                                // [{measurement, level, percent}]
            $table->decimal('percent', 6, 2)->nullable();                                            // null: the reasons disagree, a person decides
            $table->string('status', 12)->default('pending');                                        // pending | accepted | left
            $table->decimal('quantity_before', 18, 6)->nullable();                                   // kept when it is decided
            $table->decimal('quantity_after', 18, 6)->nullable();
            $table->string('unit', 16)->nullable();
            $table->foreignUuid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['fertilization_plan_line_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_test_suggestions');
        Schema::table('measurement_ranges', fn (Blueprint $table) => $table->dropColumn(['raise_percent', 'reduce_percent']));
    }
};
