<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 billing: invoices, manual payments, trials, renewals and platform settings.
 * All prices and invoices are in Yemeni rials (YER).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['packages', 'addons'] as $tableName) {
            DB::table($tableName)->update(['currency' => 'YER']);
            Schema::table($tableName, function (Blueprint $table) {
                $table->char('currency', 3)->default('YER')->change();
            });
        }

        // Key/value settings the platform admin edits (trial length, grace period,
        // payment instructions...). Values are JSON.
        Schema::create('platform_settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->jsonb('value')->nullable();
            $table->timestamps();
        });

        Schema::table('farms', function (Blueprint $table) {
            // Set when the farm's one free trial starts. A platform admin can grant another.
            $table->timestamp('trial_used_at')->nullable();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            // Downgrades and removals chosen mid-term, applied at the next renewal.
            $table->foreignUuid('scheduled_package_id')->nullable()->constrained('packages')->nullOnDelete();
            $table->jsonb('scheduled_addon_ids')->nullable();
            $table->string('scheduled_billing_cycle', 16)->nullable();
            // Reminders already sent for the current end date, e.g. {"2027-01-31": [14, 7]}.
            $table->jsonb('reminders_sent')->nullable();
        });

        Schema::create('invoice_counters', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary();
            $table->unsignedInteger('last_number')->default(0);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 32)->unique(); // INV-2026-00001
            $table->string('kind', 16); // new | renewal | change
            $table->string('status', 16)->default('unpaid'); // unpaid | paid | cancelled
            // What the farm gets once the invoice is paid.
            $table->foreignUuid('package_id')->constrained()->restrictOnDelete();
            $table->jsonb('addon_ids')->nullable();
            $table->string('billing_cycle', 16);
            $table->jsonb('scheduled_plan')->nullable(); // {package_id, addon_ids, billing_cycle} for the next renewal
            $table->timestamp('period_starts_at')->nullable();
            $table->timestamp('period_ends_at')->nullable();
            $table->char('currency', 3)->default('YER');
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('amount_paid', 14, 2)->default(0);
            $table->timestamp('issued_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['organization_id', 'status']);
            $table->index(['farm_id', 'status']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('invoice_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16); // package | addon | discount
            $table->foreignUuid('package_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('addon_id')->nullable()->constrained()->nullOnDelete();
            $table->jsonb('description'); // {"ar": "...", "en": "..."}
            $table->unsignedInteger('days')->nullable(); // set on prorated lines
            $table->decimal('amount', 14, 2);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('payment_submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('submitted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->char('currency', 3)->default('YER');
            $table->string('method', 24); // bank_transfer | exchange_office | cash | other
            $table->string('reference')->nullable();
            $table->date('paid_on');
            $table->string('receipt_path')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->decimal('approved_amount', 14, 2)->nullable();
            $table->foreignUuid('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_submissions');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('invoice_counters');
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('scheduled_package_id');
            $table->dropColumn(['scheduled_addon_ids', 'scheduled_billing_cycle', 'reminders_sent']);
        });
        Schema::table('farms', fn (Blueprint $table) => $table->dropColumn('trial_used_at'));
        Schema::dropIfExists('platform_settings');
        foreach (['packages', 'addons'] as $tableName) {
            Schema::table($tableName, fn (Blueprint $table) => $table->char('currency', 3)->default('USD')->change());
        }
    }
};
