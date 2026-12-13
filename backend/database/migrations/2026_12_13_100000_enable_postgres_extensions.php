<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        // Global, monotonically increasing version used by the offline sync API
        // and incremental analytics ETL ("give me everything changed since X").
        DB::statement('CREATE SEQUENCE IF NOT EXISTS sync_version_seq');

        // Separate schema for reporting / analytics (star schema).
        DB::statement('CREATE SCHEMA IF NOT EXISTS analytics');
    }

    public function down(): void
    {
        DB::statement('DROP SCHEMA IF EXISTS analytics CASCADE');
        DB::statement('DROP SEQUENCE IF EXISTS sync_version_seq');
    }
};
