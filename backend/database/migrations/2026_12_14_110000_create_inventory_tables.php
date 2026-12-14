<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A store: on one farm (farm_id) or shared by the whole organization (farm_id null).
        Schema::create('warehouses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 32)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
        });
        DB::statement('CREATE UNIQUE INDEX warehouses_org_code_unique ON warehouses (organization_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL');

        // Quality grades for harvested crops, defined by each organization.
        Schema::create('harvest_grades', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
        });

        // Products and other stock: fertilizers, pesticides, seeds, packing, fuel, tools, harvested crops.
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('name');
            $table->string('code', 64)->nullable();
            $table->string('dimension', 32);          // stock is kept in the base unit of this dimension
            $table->string('default_unit', 32);       // unit offered first when entering quantities
            $table->string('manufacturer')->nullable();
            $table->string('active_ingredient')->nullable();
            $table->decimal('n_pct', 5, 2)->nullable();
            $table->decimal('p_pct', 5, 2)->nullable();
            $table->decimal('k_pct', 5, 2)->nullable();
            $table->unsignedSmallInteger('phi_days')->nullable(); // pre-harvest interval
            $table->unsignedSmallInteger('rei_days')->nullable(); // re-entry interval
            $table->decimal('reorder_level', 18, 6)->nullable();  // base unit
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('harvest_grade_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'type']);
        });
        DB::statement('CREATE UNIQUE INDEX inventory_items_org_code_unique ON inventory_items (organization_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL');
        // One stock item per crop, variety and grade.
        DB::statement("CREATE UNIQUE INDEX inventory_items_harvest_unique ON inventory_items (organization_id, crop_id, COALESCE(crop_variety_id, '00000000-0000-0000-0000-000000000000'), COALESCE(harvest_grade_id, '00000000-0000-0000-0000-000000000000')) WHERE type = 'harvested_crop' AND deleted_at IS NULL");

        // A harvest from plants or an area; its lots (one per grade) go into stock.
        Schema::create('harvests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('season_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('crop_id')->constrained();
            $table->foreignUuid('crop_variety_id')->nullable()->constrained()->nullOnDelete();
            $table->date('harvested_on');
            $table->unsignedInteger('plant_count')->default(0);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'harvested_on']);
        });

        Schema::create('harvest_plants', function (Blueprint $table) {
            $table->foreignUuid('harvest_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('plant_id')->constrained()->cascadeOnDelete();
            $table->primary(['harvest_id', 'plant_id']);
            $table->index('plant_id');
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('warehouse_id')->constrained();
            $table->foreignUuid('item_id')->constrained('inventory_items');
            $table->foreignUuid('farm_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('season_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 32);
            $table->decimal('quantity', 18, 6);           // as entered
            $table->string('unit', 32);                   // as entered
            $table->decimal('quantity_base', 18, 6);      // signed: + in, - out, in the item's base unit
            $table->decimal('unit_cost', 18, 6)->nullable(); // per base unit, organization currency
            $table->decimal('total_cost', 18, 2)->nullable();
            $table->decimal('unit_price', 18, 6)->nullable(); // sales, per base unit
            $table->decimal('total_price', 18, 2)->nullable();
            $table->char('currency', 3);
            $table->decimal('balance_after', 18, 6);
            $table->timestamp('occurred_at');
            $table->string('counterparty')->nullable();   // supplier or buyer
            $table->string('reference')->nullable();      // invoice, receipt, delivery note
            $table->text('notes')->nullable();
            $table->uuid('transfer_id')->nullable()->index();
            $table->uuid('harvest_lot_id')->nullable()->index();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['warehouse_id', 'item_id', 'occurred_at']);
            $table->index(['organization_id', 'type', 'occurred_at']);
        });

        Schema::create('harvest_lots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('harvest_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('harvest_grade_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 32);
            $table->decimal('quantity', 18, 6);
            $table->string('unit', 32);
            $table->decimal('quantity_base', 18, 6);
            $table->foreignUuid('warehouse_id')->constrained();
            $table->foreignUuid('item_id')->constrained('inventory_items');
            $table->foreignUuid('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['organization_id', 'code']);
        });

        // Current stock per warehouse and item, kept in step with the movements.
        Schema::create('inventory_balances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('inventory_items')->cascadeOnDelete();
            $table->decimal('quantity_base', 18, 6)->default(0);
            $table->decimal('average_cost', 18, 6)->nullable(); // weighted average, per base unit
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->unique(['warehouse_id', 'item_id']);
        });
        DB::statement('ALTER TABLE inventory_balances ADD CONSTRAINT inventory_balances_not_negative CHECK (quantity_base >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_balances');
        Schema::dropIfExists('harvest_lots');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('harvest_plants');
        Schema::dropIfExists('harvests');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('harvest_grades');
        Schema::dropIfExists('warehouses');
    }
};
