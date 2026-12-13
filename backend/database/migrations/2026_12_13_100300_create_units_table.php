<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Units of measure. Every quantity is stored in the canonical (base) unit of its
        // dimension, plus the value and unit the user originally entered.
        Schema::create('units', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete(); // null = global
            $table->string('code', 32);
            $table->string('dimension', 32); // mass, volume, length, area, temperature, count, ...
            $table->jsonb('name');   // translatable {"en": "...", "ar": "..."}
            $table->jsonb('symbol'); // translatable
            $table->decimal('to_base_factor', 24, 12); // value_in_base = value * factor + offset
            $table->decimal('to_base_offset', 24, 12)->default(0);
            $table->boolean('is_base')->default(false);
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
        });
        // Global codes must be unique too (NULL organization_id is not unique in a plain index).
        DB::statement('CREATE UNIQUE INDEX units_global_code_unique ON units (code) WHERE organization_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('units');
    }
};
