<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 32)->nullable();
            $table->text('description')->nullable();
            $table->string('timezone', 64)->default('Asia/Aden');
            $table->string('governorate')->nullable();
            $table->string('district')->nullable();
            $table->text('address')->nullable();
            $table->magellanPoint('location', 4326)->nullable();
            $table->magellanMultiPolygon('boundary', 4326)->nullable();
            $table->decimal('area_m2', 14, 2)->nullable(); // canonical unit: m²
            $table->decimal('elevation_m', 8, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['organization_id', 'code']);
            $table->spatialIndex('location');
            $table->spatialIndex('boundary');
        });

        Schema::create('farm_user', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['farm_id', 'user_id']);
        });

        Schema::create('seasons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete(); // null = all farms of the org
            $table->string('name');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'farm_id', 'starts_on']);
        });

        DB::statement('ALTER TABLE seasons ADD CONSTRAINT seasons_dates_check CHECK (ends_on >= starts_on)');
    }

    public function down(): void
    {
        Schema::dropIfExists('seasons');
        Schema::dropIfExists('farm_user');
        Schema::dropIfExists('farms');
    }
};
