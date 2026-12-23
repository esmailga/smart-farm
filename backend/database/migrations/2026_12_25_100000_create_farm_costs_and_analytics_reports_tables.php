<?php

use App\Domains\Access\Services\AccessManager;
use Database\Seeders\BillingSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Costs people enter by hand (wages, water, diesel, rent), so cost per kg covers more than
 * what comes out of stock, and the reports people build and have emailed to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farm_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('land_unit_id')->nullable()->constrained()->nullOnDelete(); // null: the whole farm
            $table->string('category', 24);
            $table->decimal('amount', 18, 2);
            $table->char('currency', 3);
            $table->date('spent_on');
            $table->date('covers_until')->nullable(); // e.g. a year's rent: spread from spent_on to this day
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'spent_on']);
        });

        Schema::create('analytics_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('group_by', 16);
            $table->jsonb('measures');
            $table->jsonb('filters');
            $table->string('schedule', 16)->nullable();   // weekly | monthly; null: not emailed
            $table->jsonb('recipients');                  // user ids of the organization's members
            $table->timestamp('last_sent_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['farm_id', 'name']);
            $table->index('schedule');
        });

        app(AccessManager::class)->syncDefinitions();
        // On a new database the seeders add the features; here they reach one that is already running.
        if (DB::table('features')->exists()) {
            (new BillingSeeder)->run();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_reports');
        Schema::dropIfExists('farm_costs');
    }
};
