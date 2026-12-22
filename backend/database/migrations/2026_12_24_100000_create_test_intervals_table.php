<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How many months a soil, water or leaf test stays current, set by the platform. No row: never overdue. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_intervals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 8);
            $table->foreignUuid('crop_id')->nullable()->constrained()->cascadeOnDelete(); // null: every crop
            $table->unsignedSmallInteger('months');
            $table->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX test_intervals_unique ON test_intervals (kind, crop_id) NULLS NOT DISTINCT');
    }

    public function down(): void
    {
        Schema::dropIfExists('test_intervals');
    }
};
