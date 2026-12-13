<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only "adjustable" units (local units whose size varies, e.g. the Yemeni libnah)
        // may get organization or farm specific values. Physical units never change.
        Schema::table('units', function (Blueprint $table) {
            $table->boolean('is_adjustable')->default(false)->after('is_base');
        });

        // Value of an adjustable unit for one organization (farm_id null) or one farm.
        // Resolution order: farm value, then organization value, then the global unit.
        Schema::create('unit_overrides', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('unit_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->decimal('to_base_factor', 24, 12);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX unit_overrides_org_unique ON unit_overrides (unit_id, organization_id) WHERE farm_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX unit_overrides_farm_unique ON unit_overrides (unit_id, farm_id) WHERE farm_id IS NOT NULL');
        DB::statement('ALTER TABLE unit_overrides ADD CONSTRAINT unit_overrides_factor_positive CHECK (to_base_factor > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_overrides');
        Schema::table('units', fn (Blueprint $table) => $table->dropColumn('is_adjustable'));
    }
};
