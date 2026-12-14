<?php

use App\Domains\Access\Services\AccessManager;
use Illuminate\Database\Migrations\Migration;

/**
 * Phase 2 adds permissions (catalogue, inventory, harvests). Existing installs get them,
 * and the default roles get their new grants, when they migrate. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AccessManager::class)->syncDefinitions();
    }

    public function down(): void {}
};
