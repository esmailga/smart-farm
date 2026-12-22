<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permissions the owner adds to or removes from one member, on top of the member's role,
 * plus the new per-module "view" permissions and the selling and stock permissions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('membership_id')->constrained('organization_user')->cascadeOnDelete();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 64);
            $table->string('effect', 8);                 // added | removed
            $table->string('scope', 16)->nullable();     // assigned_farms | all_farms: added farm permissions only
            $table->foreignUuid('set_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['membership_id', 'permission']);
            $table->index(['organization_id', 'user_id']);
        });

        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_permissions');
    }
};
