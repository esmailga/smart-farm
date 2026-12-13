<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Feature catalogue: boolean flags and numeric limits used for package gating.
        Schema::create('features', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code')->unique(); // e.g. analytics.advanced, analytics.disease_spread.max_diseases
            $table->string('type', 16); // boolean | limit
            $table->jsonb('name');
            $table->jsonb('description')->nullable();
            $table->timestamps();
        });

        foreach (['packages', 'addons'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('code')->unique();
                $table->jsonb('name');
                $table->jsonb('description')->nullable();
                $table->decimal('price_monthly', 12, 2)->default(0);
                $table->decimal('price_yearly', 12, 2)->default(0);
                $table->char('currency', 3)->default('USD');
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });
        }

        // Values of features per package / add-on. For "limit" features: null = unlimited.
        foreach (['package' => 'packages', 'addon' => 'addons'] as $owner => $ownerTable) {
            Schema::create("{$owner}_features", function (Blueprint $table) use ($owner, $ownerTable) {
                $table->uuid('id')->primary();
                $table->foreignUuid("{$owner}_id")->constrained($ownerTable)->cascadeOnDelete();
                $table->foreignUuid('feature_id')->constrained()->cascadeOnDelete();
                $table->boolean('enabled')->default(true);
                $table->bigInteger('limit_value')->nullable();
                $table->timestamps();
                $table->unique(["{$owner}_id", 'feature_id']);
            });
        }

        // Subscriptions are per farm; the organisation is the billing account.
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('package_id')->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('pending'); // pending | trial | active | grace | expired | cancelled
            $table->string('billing_cycle', 16)->default('monthly'); // monthly | yearly
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->foreignUuid('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['farm_id', 'status']);
        });

        Schema::create('subscription_addons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('addon_id')->constrained()->restrictOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
            $table->unique(['subscription_id', 'addon_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_addons');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('addon_features');
        Schema::dropIfExists('package_features');
        Schema::dropIfExists('addons');
        Schema::dropIfExists('packages');
        Schema::dropIfExists('features');
    }
};
