<?php

namespace App\Domains\Weather\Services;

use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Weather\Models\WeatherAlert;
use App\Domains\Weather\Models\WeatherDay;
use App\Domains\Weather\Models\WeatherHour;
use App\Domains\Weather\Models\WeatherLocation;
use App\Domains\Weather\Support\Agro;
use App\Domains\Weather\Support\CropWeatherDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What the farm's weather page shows: the days ahead, spray hours, alerts, degree days and water need. */
class FarmWeather
{
    public function __construct(
        private readonly FarmWeatherSettings $settings,
        private readonly CropCalendars $calendars,
    ) {}

    /** @return Collection<int, array<string, mixed>> the next days, today first */
    public function days(WeatherLocation $location, int $count = 10): Collection
    {
        $today = CarbonImmutable::now($location->timezone)->toDateString();

        return WeatherDay::query()->where('weather_location_id', $location->id)->where('date', '>=', $today)
            ->orderBy('date')->limit($count)->get()
            ->map(fn (WeatherDay $d) => [
                'date' => $d->date->toDateString(),
                'tmin' => $d->tmin_c, 'tmax' => $d->tmax_c, 'rain' => $d->precip_mm, 'humidity' => $d->humidity,
                'wind' => $d->wind_ms !== null ? round($d->wind_ms / 0.748 * 3.6, 1) : null, // back to 10 m, km/h
                'et0' => $d->et0_mm, 'symbol' => $d->symbol,
            ]);
    }

    /**
     * The next hours with how good each is for spraying.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function hours(WeatherLocation $location, int $count = 48): Collection
    {
        $from = CarbonImmutable::now()->startOfHour();
        $hours = WeatherHour::query()->where('weather_location_id', $location->id)->where('period_hours', 1)
            ->where('time', '>=', $from)->orderBy('time')->limit($count + 6)->get()->values();

        return $hours->take($count)->map(function (WeatherHour $h, int $i) use ($hours) {
            $ahead = $hours->slice($i, 6);
            $rating = Agro::sprayRating($h->temp_c, $h->wind_ms, $h->humidity, (float) $ahead->sum('precip_mm'), (float) $ahead->take(2)->sum('precip_mm'));

            return [
                'time' => $h->time->toIso8601String(),
                'temp' => $h->temp_c, 'humidity' => $h->humidity, 'rain' => $h->precip_mm,
                'wind' => $h->wind_ms !== null ? round($h->wind_ms * 3.6, 1) : null,
                'gust' => $h->gust_ms !== null ? round($h->gust_ms * 3.6, 1) : null,
                'symbol' => $h->symbol,
                'spray' => $rating->value,
            ];
        });
    }

    /** @return Collection<int, WeatherAlert> alerts that haven't ended */
    public function alerts(Farm $farm): Collection
    {
        return WeatherAlert::query()->withoutGlobalScopes()->where('farm_id', $farm->id)
            ->where('ends_at', '>=', now())->orderBy('starts_at')->get();
    }

    /**
     * Growing degree days per planted crop, from the start of the current season (or of the year).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function degreeDays(Farm $farm, WeatherLocation $location): Collection
    {
        $today = CarbonImmutable::now($location->timezone)->startOfDay();
        $season = Season::forFarmOn($farm, $today);
        $from = $season ? CarbonImmutable::parse($season->starts_on->toDateString()) : $today->startOfYear();
        $days = WeatherDay::query()->where('weather_location_id', $location->id)
            ->whereBetween('date', [$from->toDateString(), $today->toDateString()])->get(['date', 'tmin_c', 'tmax_c']);

        return $this->settings->forFarm($farm)->values()->map(function (array $crop) use ($days, $season, $from, $today) {
            $base = $crop['values']['gdd_base_c'];
            $total = $days->filter(fn ($d) => $d->tmin_c !== null && $d->tmax_c !== null)
                ->sum(fn ($d) => Agro::degreeDays($d->tmin_c, $d->tmax_c, $base));

            return [
                'crop' => ['id' => $crop['crop_id'], 'code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']],
                'base' => $base,
                'total' => round($total),
                'from' => $from->toDateString(),
                'season' => $season?->name,
                'days_counted' => $days->count(),
                'days_in_period' => (int) $from->diffInDays($today) + 1,
            ];
        });
    }

    /**
     * Water need of each area with plants: ET0 × the crop's Kc at the stage the calendar
     * expects, in mm, litres for the area and litres per plant. Advice only.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function waterNeed(Farm $farm, WeatherLocation $location): Collection
    {
        $today = CarbonImmutable::now($location->timezone)->startOfDay();
        $et0 = WeatherDay::query()->where('weather_location_id', $location->id)
            ->whereIn('date', [$today->toDateString(), $today->addDay()->toDateString()])->pluck('et0_mm', 'date')
            ->mapWithKeys(fn ($v, $d) => [CarbonImmutable::parse($d)->toDateString() => $v]);
        $et0Today = $et0->get($today->toDateString());
        $et0Tomorrow = $et0->get($today->addDay()->toDateString());
        if ($et0Today === null && $et0Tomorrow === null) {
            return collect();
        }

        $settings = $this->settings->forFarm($farm);
        $rows = DB::table('plants as p')->join('land_units as u', 'u.id', '=', 'p.land_unit_id')
            ->where('p.farm_id', $farm->id)->whereNull('p.deleted_at')->whereNull('u.deleted_at')->whereNotNull('p.crop_id')
            ->groupBy('u.id', 'u.name', 'u.area_m2', 'p.crop_id')
            ->selectRaw('u.id, u.name, u.area_m2, p.crop_id, COUNT(*) AS plants, percentile_disc(0.5) WITHIN GROUP (ORDER BY p.planted_at) AS planted_at')
            ->get()->groupBy('id');

        return $rows->map(function (Collection $crops) use ($farm, $settings, $today, $et0Today, $et0Tomorrow) {
            $main = $crops->sortByDesc('plants')->first();
            $crop = $settings->get($main->crop_id);
            $stage = $this->expectedStage($farm, $main->crop_id, $today, $main->planted_at);
            $kcKey = CropWeatherDefaults::kcKey($stage['code'] ?? null);
            $kc = $crop['values'][$kcKey] ?? CropWeatherDefaults::for(null)[$kcKey];
            $plants = (int) $crops->sum('plants');
            $area = $main->area_m2 !== null ? (float) $main->area_m2 : null;
            $need = fn (?float $et0) => $et0 === null ? null : [
                'mm' => round($et0 * $kc, 1),
                'litres' => $area !== null ? round($et0 * $kc * $area) : null,
                'per_plant' => $area !== null && $plants > 0 ? round($et0 * $kc * $area / $plants, 1) : null,
            ];

            return [
                'land_unit' => ['id' => $main->id, 'name' => $main->name],
                'crop' => $crop ? ['code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']] : null,
                'stage' => $stage['name'] ?? null,
                'kc' => $kc,
                'plants' => $plants,
                'area_m2' => $area,
                'today' => $need($et0Today),
                'tomorrow' => $need($et0Tomorrow),
            ];
        })->sortBy('land_unit.name')->values();
    }

    /** @return array{code: string, name: string}|null */
    private function expectedStage(Farm $farm, string $cropId, CarbonImmutable $on, ?string $plantedAt): ?array
    {
        $calendar = $this->calendars->for($farm, $cropId, null);
        if (! $calendar) {
            return null;
        }
        $reference = $this->calendars->referenceDate($calendar, $farm, $on, collect([$plantedAt]));
        $stage = $this->calendars->expectedOn($calendar, $on, $reference)->sortByDesc('sort')->first();

        return $stage ? ['code' => $stage->stage->bbch_code, 'name' => (string) $stage->stage->name] : null;
    }
}
