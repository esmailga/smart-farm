<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Notes and photos people add to a plant's history. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plant_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->date('observed_on');
            $table->text('body')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['plant_id', 'observed_on']);
        });

        Schema::create('plant_note_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('plant_note_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('mime', 64);
            $table->unsignedInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plant_note_photos');
        Schema::dropIfExists('plant_notes');
    }
};
