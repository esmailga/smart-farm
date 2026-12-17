<?php

namespace App\Domains\Reports\Reports;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Farms\Models\Farm;
use App\Domains\Reports\Contracts\Report;
use App\Domains\Reports\Services\ReportContext;
use App\Domains\Weather\Models\WeatherDay;
use App\Domains\Weather\Services\FarmWeatherSettings;
use App\Domains\Weather\Support\Agro;
use App\Domains\Weather\Support\CropWeatherDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Weather over a period or season, by month: rain, temperatures and reference
 * evapotranspiration; growing degree days per planted crop; and the water each area's
 * crop needed (ET0 × Kc at the stage the calendar expects mid-month).
 */
class WeatherReport extends Report
{
    public static function key(): string
    {
        return 'weather.summary';
    }

    public function requiredFeature(): FeatureCode
    {
        return FeatureCode::ReportsStandard;
    }

    public function rules(): array
    {
        return [
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ];
    }

    public function run(ReportContext $context): array
    {
        return self::compute($context->farm, $context->parameters['from'], $context->parameters['to']);
    }

    /** @return array{months: list<array<string, mixed>>, totals: array<string, mixed>, crops: list<array<string, mixed>>, areas: list<array<string, mixed>>} */
    public static function compute(Farm $farm, string $from, string $to): array
    {
        $empty = ['months' => [], 'totals' => null, 'crops' => [], 'areas' => []];
        if (! $farm->weather_location_id) {
            return $empty;
        }
        $days = WeatherDay::query()->where('weather_location_id', $farm->weather_location_id)
            ->whereBetween('date', [$from, $to])->orderBy('date')->get();
        if ($days->isEmpty()) {
            return $empty;
        }

        $byMonth = $days->groupBy(fn (WeatherDay $d) => $d->date->format('Y-m'));
        $months = $byMonth->map(fn (Collection $m, string $month) => [
            'month' => $month,
            'days' => $m->count(),
            'measured_days' => $m->where('source', WeatherDay::SOURCE_POWER)->count(),
            'rain' => round((float) $m->sum('precip_mm'), 1),
            'rainy_days' => $m->filter(fn (WeatherDay $d) => ($d->precip_mm ?? 0) >= 1)->count(),
            'tmin' => self::avg($m, 'tmin_c'),
            'tmax' => self::avg($m, 'tmax_c'),
            'lowest' => $m->min('tmin_c'),
            'highest' => $m->max('tmax_c'),
            'et0' => round((float) $m->sum('et0_mm'), 1),
        ])->values();

        $settings = app(FarmWeatherSettings::class)->forFarm($farm);
        $crops = $settings->values()->map(fn (array $crop) => [
            'crop' => ['id' => $crop['crop_id'], 'code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']],
            'base' => $crop['values']['gdd_base_c'],
            'months' => $byMonth->map(fn (Collection $m) => round($m->filter(fn ($d) => $d->tmin_c !== null && $d->tmax_c !== null)
                ->sum(fn (WeatherDay $d) => Agro::degreeDays($d->tmin_c, $d->tmax_c, $crop['values']['gdd_base_c']))))->all(),
        ])->map(fn (array $c) => [...$c, 'total' => array_sum($c['months'])])->values();

        return [
            'months' => $months->all(),
            'totals' => [
                'days' => $days->count(),
                'rain' => round((float) $days->sum('precip_mm'), 1),
                'rainy_days' => $days->filter(fn (WeatherDay $d) => ($d->precip_mm ?? 0) >= 1)->count(),
                'tmin' => self::avg($days, 'tmin_c'),
                'tmax' => self::avg($days, 'tmax_c'),
                'lowest' => $days->min('tmin_c'),
                'highest' => $days->max('tmax_c'),
                'et0' => round((float) $days->sum('et0_mm'), 1),
            ],
            'crops' => $crops->all(),
            'areas' => self::areas($farm, $byMonth, $settings),
        ];
    }

    /**
     * @param  Collection<string, Collection<int, WeatherDay>>  $byMonth
     * @param  Collection<string, array<string, mixed>>  $settings
     * @return list<array<string, mixed>>
     */
    private static function areas(Farm $farm, Collection $byMonth, Collection $settings): array
    {
        $calendars = app(CropCalendars::class);
        $units = DB::table('plants as p')->join('land_units as u', 'u.id', '=', 'p.land_unit_id')
            ->where('p.farm_id', $farm->id)->whereNull('p.deleted_at')->whereNull('u.deleted_at')->whereNotNull('p.crop_id')
            ->groupBy('u.id', 'u.name', 'u.area_m2', 'p.crop_id')
            ->selectRaw('u.id, u.name, u.area_m2, p.crop_id, COUNT(*) AS plants, percentile_disc(0.5) WITHIN GROUP (ORDER BY p.planted_at) AS planted_at')
            ->get()->groupBy('id');

        return $units->map(function (Collection $rows) use ($farm, $byMonth, $settings, $calendars) {
            $main = $rows->sortByDesc('plants')->first();
            $values = $settings->get($main->crop_id)['values'] ?? CropWeatherDefaults::for(null);
            $calendar = $calendars->for($farm, $main->crop_id, null);
            $mm = 0.0;
            foreach ($byMonth as $month => $days) {
                $mid = CarbonImmutable::parse($month.'-15');
                $code = null;
                if ($calendar) {
                    $reference = $calendars->referenceDate($calendar, $farm, $mid, collect([$main->planted_at]));
                    $code = $calendars->expectedOn($calendar, $mid, $reference)->sortByDesc('sort')->first()?->stage->bbch_code;
                }
                $mm += (float) $days->sum('et0_mm') * $values[CropWeatherDefaults::kcKey($code)];
            }
            $area = $main->area_m2 !== null ? (float) $main->area_m2 : null;
            $plants = (int) $rows->sum('plants');

            return [
                'land_unit' => $main->name,
                'crop' => $settings->get($main->crop_id)['name'] ?? null,
                'plants' => $plants,
                'mm' => round($mm),
                'litres' => $area !== null ? round($mm * $area) : null,
                'per_plant' => $area !== null && $plants > 0 ? round($mm * $area / $plants) : null,
            ];
        })->sortBy('land_unit')->values()->all();
    }

    private static function avg(Collection $days, string $column): ?float
    {
        $values = $days->pluck($column)->filter(fn ($v) => $v !== null);

        return $values->isEmpty() ? null : round((float) $values->avg(), 1);
    }
}
