<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kinds of equipment: the platform list (organization_id null) plus each organization's own.
        Schema::create('equipment_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('code', 40)->nullable();
            $table->jsonb('name');
            $table->boolean('tracks_hours')->default(false); // offered as the default for new equipment
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
        });
        DB::statement('CREATE UNIQUE INDEX equipment_types_platform_code_unique ON equipment_types (code) WHERE organization_id IS NULL AND deleted_at IS NULL');

        // A machine or tool: on one farm or shared by the whole organization.
        Schema::create('equipment', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('equipment_type_id')->constrained();
            $table->string('name');
            $table->string('code', 32)->nullable();
            $table->string('make')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->date('purchased_on')->nullable();
            $table->decimal('purchase_cost', 18, 2)->nullable(); // organization currency
            $table->string('status', 16)->default('active');
            // Engine hours and the service interval the organization sets for this machine.
            $table->boolean('tracks_hours')->default(false);
            $table->decimal('current_hours', 10, 1)->default(0);
            $table->decimal('service_interval_hours', 10, 1)->nullable();
            $table->decimal('remind_before_hours', 10, 1)->default(0);
            $table->decimal('last_service_hours', 10, 1)->default(0);
            $table->decimal('reminded_for_hours', 10, 1)->nullable(); // service point already reminded about
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
        });
        DB::statement('CREATE UNIQUE INDEX equipment_org_code_unique ON equipment (organization_id, code) WHERE code IS NOT NULL AND deleted_at IS NULL');

        Schema::create('equipment_hour_readings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->decimal('hours', 10, 1);
            $table->timestamp('read_at');
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['equipment_id', 'read_at']);
        });

        // Services, repairs and inspections. Parts and fuel come out of stock (maintenance_parts).
        Schema::create('maintenance_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->date('performed_on');
            $table->decimal('hours', 10, 1)->nullable(); // engine hours at the time
            $table->boolean('resets_service')->default(false);
            $table->string('performed_by')->nullable();  // mechanic or workshop
            $table->text('description')->nullable();
            $table->decimal('labor_cost', 18, 2)->default(0);
            $table->decimal('parts_cost', 18, 2)->default(0);
            $table->decimal('total_cost', 18, 2)->default(0);
            $table->char('currency', 3);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['equipment_id', 'performed_on']);
        });

        Schema::create('maintenance_parts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('maintenance_log_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('inventory_items');
            $table->foreignUuid('warehouse_id')->constrained();
            $table->foreignUuid('stock_movement_id')->constrained();
            $table->decimal('quantity', 18, 6);
            $table->string('unit', 32);
            $table->decimal('cost', 18, 2)->default(0);
            $table->timestamps();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignUuid('equipment_id')->nullable()->after('season_id')->constrained('equipment')->nullOnDelete();
        });

        // In-app notifications (the bell in the organization panel).
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->uuidMorphs('notifiable');
            $table->jsonb('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // New equipment permissions and role grants.
        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::table('stock_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('equipment_id'));
        Schema::dropIfExists('maintenance_parts');
        Schema::dropIfExists('maintenance_logs');
        Schema::dropIfExists('equipment_hour_readings');
        Schema::dropIfExists('equipment');
        Schema::dropIfExists('equipment_types');
    }
};
