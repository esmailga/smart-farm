<?php

namespace App\Domains\Weather\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Weather\Contracts\ForecastProvider;
use App\Domains\Weather\Contracts\HistoryProvider;
use App\Domains\Weather\Models\WeatherDay;
use App\Domains\Weather\Models\WeatherHour;
use App\Domains\Weather\Models\WeatherLocation;
use App\Domains\Weather\Support\Agro;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps each weather location's forecast and history up to date. Farms are matched
 * to a location by their point (or the middle of their outline or areas), rounded so
 * that nearby farms share one download.
 */
class WeatherSync
{
    public function __construct(
        private readonly ForecastProvider $forecasts,
        private readonly HistoryProvider $history,
    ) {}

    /** The farm's weather location, created or moved when the farm's position changes. Null when the farm has no position yet. */
    public function locationFor(Farm $farm): ?WeatherLocation
    {
        $point = DB::selectOne(<<<'SQL'
            SELECT ST_Y(p) AS lat, ST_X(p) AS lon FROM (
                SELECT COALESCE(
                    f.location::geometry,
                    ST_PointOnSurface(f.boundary::geometry),
                    (SELECT ST_Centroid(ST_Collect(u.geometry::geometry)) FROM land_units u WHERE u.farm_id = f.id AND u.deleted_at IS NULL AND u.geometry IS NOT NULL)
                ) AS p FROM farms f WHERE f.id = ?
            ) x WHERE p IS NOT NULL
            SQL, [$farm->id]);
        if ($point === null) {
            return null;
        }

        $decimals = (int) config('weather.round_decimals', 2);
        $location = WeatherLocation::query()->firstOrCreate(
            ['latitude' => round((float) $point->lat, $decimals), 'longitude' => round((float) $point->lon, $decimals)],
            ['elevation_m' => $farm->elevation_m, 'timezone' => $farm->timezone ?: 'Asia/Aden'],
        );
        if ($farm->weather_location_id !== $location->id) {
            Farm::query()->withoutGlobalScopes()->whereKey($farm->id)->update(['weather_location_id' => $location->id]);
            $farm->setAttribute('weather_location_id', $location->id);
        }

        return $location;
    }

    /** Downloads the forecast when the last one has expired (or always, with $force). True when new data came in. */
    public function refreshForecast(WeatherLocation $location, bool $force = false): bool
    {
        if (! $force && $location->forecast_expires_at?->isFuture()) {
            return false;
        }
        $forecast = $this->forecasts->forecast((float) $location->latitude, (float) $location->longitude,
            $location->elevation_m !== null ? (float) $location->elevation_m : null, $force ? null : $location->forecast_last_modified);

        if ($forecast === null || $forecast->hours === []) {
            $location->forceFill(['forecast_expires_at' => $forecast?->expiresAt ?? now()->addHour(), 'forecast_fetched_at' => now()])->save();

            return false;
        }

        DB::transaction(function () use ($location, $forecast): void {
            $rows = array_map(fn (array $h) => [...$h, 'time' => $h['time']->toDateTimeString(), 'weather_location_id' => $location->id], $forecast->hours);
            foreach (array_chunk($rows, 500) as $chunk) {
                WeatherHour::query()->upsert($chunk, ['weather_location_id', 'time'],
                    ['temp_c', 'humidity', 'dew_point_c', 'wind_ms', 'gust_ms', 'wind_dir', 'cloud_pct', 'precip_mm', 'period_hours', 'symbol']);
            }
            $location->forceFill([
                'elevation_m' => $location->elevation_m ?? $forecast->elevation,
                'forecast_fetched_at' => now(),
                'forecast_expires_at' => $forecast->expiresAt ?? now()->addHour(),
                'forecast_last_modified' => $forecast->lastModified,
            ])->save();

            $dates = collect($forecast->hours)->map(fn (array $h) => $h['time']->setTimezone($location->timezone)->toDateString())->unique();
            $this->rebuildForecastDays($location, $dates);
            WeatherHour::query()->where('weather_location_id', $location->id)
                ->where('time', '<', now()->subDays((int) config('weather.keep_hours_days', 30)))->delete();
        });

        return true;
    }

    /** Loads measured days from the last one stored (or a year back) to yesterday. Returns the number of days stored. */
    public function refreshHistory(WeatherLocation $location): int
    {
        $tz = $location->timezone;
        $to = CarbonImmutable::now($tz)->subDay()->startOfDay();
        $from = $location->history_through
            ? CarbonImmutable::parse($location->history_through->toDateString(), $tz)->addDay()
            : $to->subDays((int) config('weather.nasa_power.backfill_days', 400));
        // Recent days arrive late at the provider, so look back a week each time.
        $from = $from->min($to->subDays(7));
        if ($from->gt($to)) {
            return 0;
        }

        $days = $this->history->daily((float) $location->latitude, (float) $location->longitude, $from, $to);
        $rows = [];
        foreach ($days as $date => $day) {
            $rows[] = [
                'weather_location_id' => $location->id,
                'date' => $date,
                'source' => WeatherDay::SOURCE_POWER,
                ...$day,
                'et0_mm' => $this->et0($location, CarbonImmutable::parse($date), $day['tmin_c'], $day['tmax_c'], $day['humidity'], $day['wind_ms'], $day['solar_mj']),
                'symbol' => null,
            ];
        }
        DB::transaction(function () use ($rows, $location, $days): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                WeatherDay::query()->upsert($chunk, ['weather_location_id', 'date'],
                    ['source', 'tmin_c', 'tmax_c', 'tmean_c', 'humidity', 'precip_mm', 'wind_ms', 'solar_mj', 'et0_mm']);
            }
            $last = $days === [] ? null : max(array_keys($days));
            $location->forceFill([
                'history_through' => $last && (! $location->history_through || $last > $location->history_through->toDateString()) ? $last : $location->history_through,
                'history_fetched_at' => now(),
            ])->save();
        });

        return count($rows);
    }

    /**
     * Daily values worked out from the forecast hours of each date (in the location's
     * time zone). Days already measured by NASA POWER are kept.
     *
     * @param  Collection<int, string>  $dates
     */
    public function rebuildForecastDays(WeatherLocation $location, Collection $dates): void
    {
        $tz = $location->timezone;
        $measured = WeatherDay::query()->where('weather_location_id', $location->id)->where('source', WeatherDay::SOURCE_POWER)
            ->whereIn('date', $dates->all())->pluck('date')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->flip();

        foreach ($dates as $date) {
            if ($measured->has($date)) {
                continue;
            }
            $start = CarbonImmutable::parse($date, $tz)->startOfDay();
            $hours = WeatherHour::query()->where('weather_location_id', $location->id)
                ->where('time', '>=', $start->utc())->where('time', '<', $start->addDay()->utc())->orderBy('time')->get();
            $covered = $hours->sum('period_hours');
            if ($covered < 6 || $hours->whereNotNull('temp_c')->isEmpty()) {
                continue;
            }
            $tmin = (float) $hours->min('temp_c');
            $tmax = (float) $hours->max('temp_c');
            $humidity = $hours->whereNotNull('humidity')->avg('humidity');
            $wind = $hours->whereNotNull('wind_ms')->avg('wind_ms');
            $wind2m = $wind !== null ? Agro::windAt2m((float) $wind) : null;
            $noon = $hours->sortBy(fn (WeatherHour $h) => abs($h->time->setTimezone($tz)->hour - 12))->first(fn (WeatherHour $h) => $h->symbol !== null);

            WeatherDay::query()->upsert([[
                'weather_location_id' => $location->id,
                'date' => $date,
                'source' => WeatherDay::SOURCE_FORECAST,
                'tmin_c' => $tmin,
                'tmax_c' => $tmax,
                'tmean_c' => round(($tmin + $tmax) / 2, 2),
                'humidity' => $humidity !== null ? round((float) $humidity, 2) : null,
                'precip_mm' => round((float) $hours->sum('precip_mm'), 2),
                'wind_ms' => $wind2m !== null ? round($wind2m, 2) : null,
                'solar_mj' => null,
                'et0_mm' => $this->et0($location, CarbonImmutable::parse($date), $tmin, $tmax, $humidity !== null ? (float) $humidity : null, $wind2m, null),
                'symbol' => $noon?->symbol ? preg_replace('/_(day|night|polartwilight)$/', '', $noon->symbol) : null,
            ]], ['weather_location_id', 'date'], ['source', 'tmin_c', 'tmax_c', 'tmean_c', 'humidity', 'precip_mm', 'wind_ms', 'solar_mj', 'et0_mm', 'symbol']);
        }
    }

    private function et0(WeatherLocation $location, CarbonImmutable $date, ?float $tmin, ?float $tmax, ?float $humidity, ?float $wind2m, ?float $solar): ?float
    {
        if ($tmin === null || $tmax === null) {
            return null;
        }

        return Agro::et0($tmin, $tmax, $humidity ?? 50.0, $wind2m ?? 2.0, $solar,
            (float) ($location->elevation_m ?? 0), (float) $location->latitude, $date->dayOfYear);
    }
}
