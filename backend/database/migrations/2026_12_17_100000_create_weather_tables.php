<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5, weather: forecasts (MET Norway) and past weather (NASA POWER) per rounded
 * location, shared by every farm near it; a farm's own limits per crop for alerts,
 * growing degree days and water need; the alerts raised; and a weather snapshot on
 * fertilizer and treatment records.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Platform data (no organization): one row per rounded coordinate.
        Schema::create('weather_locations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->decimal('latitude', 7, 4);
            $table->decimal('longitude', 7, 4);
            $table->decimal('elevation_m', 8, 2)->nullable();
            $table->string('timezone', 64)->default('Asia/Aden');  // days are counted in this zone
            $table->timestamp('forecast_fetched_at')->nullable();
            $table->timestamp('forecast_expires_at')->nullable();
            $table->string('forecast_last_modified')->nullable();
            $table->date('history_through')->nullable();
            $table->timestamp('history_fetched_at')->nullable();
            $table->timestamps();
            $table->unique(['latitude', 'longitude']);
        });

        // Forecast hours (kept for a while after they pass, for snapshots and alerts).
        Schema::create('weather_hours', function (Blueprint $table) {
            $table->foreignUuid('weather_location_id')->constrained()->cascadeOnDelete();
            $table->timestamp('time');                         // UTC, start of the hour
            $table->decimal('temp_c', 5, 2)->nullable();
            $table->decimal('humidity', 5, 2)->nullable();    // %
            $table->decimal('dew_point_c', 5, 2)->nullable();
            $table->decimal('wind_ms', 5, 2)->nullable();     // at 10 m
            $table->decimal('gust_ms', 5, 2)->nullable();
            $table->unsignedSmallInteger('wind_dir')->nullable();
            $table->decimal('cloud_pct', 5, 2)->nullable();
            $table->decimal('precip_mm', 6, 2)->nullable();   // over the period that starts at this time
            $table->unsignedTinyInteger('period_hours')->default(1); // 1, or 6 further ahead in the forecast
            $table->string('symbol', 40)->nullable();
            $table->primary(['weather_location_id', 'time']);
        });

        // One row per day: from NASA POWER for past days, worked out from forecast hours otherwise.
        Schema::create('weather_days', function (Blueprint $table) {
            $table->foreignUuid('weather_location_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('source', 16);                      // power | forecast
            $table->decimal('tmin_c', 5, 2)->nullable();
            $table->decimal('tmax_c', 5, 2)->nullable();
            $table->decimal('tmean_c', 5, 2)->nullable();
            $table->decimal('humidity', 5, 2)->nullable();
            $table->decimal('precip_mm', 7, 2)->nullable();
            $table->decimal('wind_ms', 5, 2)->nullable();      // at 2 m
            $table->decimal('solar_mj', 6, 2)->nullable();     // MJ/m²/day
            $table->decimal('et0_mm', 5, 2)->nullable();       // FAO-56 reference evapotranspiration
            $table->string('symbol', 40)->nullable();
            $table->primary(['weather_location_id', 'date']);
        });

        Schema::table('farms', function (Blueprint $table) {
            $table->foreignUuid('weather_location_id')->nullable()->constrained()->nullOnDelete();
        });

        // A farm's own values for one crop (or for every crop when crop_id is null). Empty keys use the defaults.
        Schema::create('farm_weather_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_id')->nullable()->constrained()->cascadeOnDelete();
            $table->jsonb('values');
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
        });
        DB::statement("CREATE UNIQUE INDEX farm_weather_settings_unique ON farm_weather_settings (farm_id, COALESCE(crop_id::text, ''))");

        Schema::create('weather_alerts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('crop_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16);                        // frost | heat | wind | heavy_rain | disease_risk
            $table->date('local_date');                        // farm's day the risk starts on
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->decimal('value', 8, 2);                    // worst value in the window
            $table->decimal('threshold', 8, 2);
            $table->timestamp('notified_at')->nullable();
            $table->unsignedBigInteger('sync_version')->default(0)->index();
            $table->timestamps();
            $table->index(['farm_id', 'starts_at']);
        });
        DB::statement("CREATE UNIQUE INDEX weather_alerts_unique ON weather_alerts (farm_id, kind, COALESCE(crop_id::text, ''), local_date)");

        foreach (['fertilizer_applications', 'prescription_applications'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->jsonb('weather')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['fertilizer_applications', 'prescription_applications'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('weather'));
        }
        Schema::dropIfExists('weather_alerts');
        Schema::dropIfExists('farm_weather_settings');
        Schema::table('farms', fn (Blueprint $table) => $table->dropConstrainedForeignId('weather_location_id'));
        Schema::dropIfExists('weather_days');
        Schema::dropIfExists('weather_hours');
        Schema::dropIfExists('weather_locations');
    }
};
