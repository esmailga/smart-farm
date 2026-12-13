<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cached / background report executions.
        Schema::create('report_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('report_key');
            $table->jsonb('parameters');
            $table->string('parameters_hash', 64);
            $table->string('locale', 5);
            $table->string('status', 16)->default('pending'); // pending | running | completed | failed
            $table->jsonb('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'report_key', 'parameters_hash']);
        });

        // Analytics star schema: shared date dimension (other dims/facts arrive with their domains).
        DB::statement(<<<'SQL'
            CREATE TABLE analytics.dim_date (
                date_key      integer PRIMARY KEY,   -- yyyymmdd
                date          date NOT NULL UNIQUE,
                year          smallint NOT NULL,
                quarter       smallint NOT NULL,
                month         smallint NOT NULL,
                day           smallint NOT NULL,
                day_of_week   smallint NOT NULL,     -- ISO: 1 = Monday
                day_of_year   smallint NOT NULL,
                iso_week      smallint NOT NULL
            )
        SQL);

        DB::statement(<<<'SQL'
            INSERT INTO analytics.dim_date
            SELECT to_char(d, 'YYYYMMDD')::int,
                   d::date,
                   extract(year from d), extract(quarter from d), extract(month from d), extract(day from d),
                   extract(isodow from d), extract(doy from d), extract(week from d)
            FROM generate_series('2000-01-01'::date, '2060-12-31'::date, interval '1 day') AS d
        SQL);

        // Bookkeeping for incremental ETL jobs (last processed sync_version per source).
        DB::statement(<<<'SQL'
            CREATE TABLE analytics.etl_watermarks (
                source        varchar(100) PRIMARY KEY,
                last_version  bigint NOT NULL DEFAULT 0,
                updated_at    timestamptz NOT NULL DEFAULT now()
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS analytics.etl_watermarks');
        DB::statement('DROP TABLE IF EXISTS analytics.dim_date');
        Schema::dropIfExists('report_runs');
    }
};
