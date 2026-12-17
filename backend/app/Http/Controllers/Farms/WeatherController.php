<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Reports\Reports\WeatherReport;
use App\Domains\Weather\Models\WeatherAlert;
use App\Domains\Weather\Models\WeatherLocation;
use App\Domains\Weather\Services\FarmWeather;
use App\Domains\Weather\Services\FarmWeatherSettings;
use App\Domains\Weather\Services\WeatherSync;
use App\Domains\Weather\Support\CropWeatherDefaults;
use App\Domains\Weather\Support\WeatherText;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** The farm's weather: forecast, spray hours, alerts, degree days, water need, settings and the weather report. */
class WeatherController extends Controller
{
    public function show(Farm $farm, WeatherSync $sync, FarmWeather $weather, FarmWeatherSettings $settings, CropCatalogue $catalogue): Response
    {
        Gate::authorize('view', $farm);
        $location = $sync->locationFor($farm);
        $crops = $catalogue->byId($farm->organization_id);

        return Inertia::render('Weather/Show', [
            'farm' => $this->farm($farm),
            'location' => $location ? $this->location($location) : null,
            'days' => $location ? $weather->days($location) : [],
            'hours' => $location ? $weather->hours($location) : [],
            'alerts' => $location ? $weather->alerts($farm)->map(fn (WeatherAlert $a) => [
                'id' => $a->id,
                'kind' => $a->kind->value,
                'label' => $a->kind->getLabel(),
                'text' => WeatherText::alert($a, $crops->get((string) $a->crop_id)['name'] ?? null, $farm->timezone),
                'starts_at' => $a->starts_at->toIso8601String(),
            ])->values() : [],
            'degree_days' => $location ? $weather->degreeDays($farm, $location) : [],
            'water' => $location ? $weather->waterNeed($farm, $location) : [],
            'settings' => Gate::allows('update', $farm) ? [
                'keys' => CropWeatherDefaults::KEYS,
                'ranges' => CropWeatherDefaults::RANGES,
                'crops' => $settings->forFarm($farm)->values(),
                'url' => route('farms.weather.settings', $farm),
            ] : null,
            'urls' => ['report' => route('farms.weather.report', $farm)],
        ]);
    }

    public function settings(Request $request, Farm $farm, FarmWeatherSettings $settings): JsonResponse
    {
        Gate::authorize('update', $farm);
        $data = $request->validate([
            'crop_id' => ['required', 'uuid'],
            'values' => ['present', 'array'],
            'values.*' => ['nullable', 'numeric'],
        ]);
        $settings->save($farm, $data['crop_id'], $data['values'] ?? []);

        return response()->json(['crops' => $settings->forFarm($farm)->values()]);
    }

    public function report(Request $request, Farm $farm, WeatherSync $sync): Response
    {
        Gate::authorize('view', $farm);
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'season_id' => ['nullable', 'uuid'],
        ]);
        $sync->locationFor($farm);
        $seasons = Season::query()->where('organization_id', $farm->organization_id)
            ->where(fn ($q) => $q->where('farm_id', $farm->id)->orWhereNull('farm_id'))->orderByDesc('starts_on')->get();
        $season = isset($filters['season_id']) ? $seasons->firstWhere('id', $filters['season_id']) : null;
        $today = CarbonImmutable::now($farm->timezone ?: 'Asia/Aden');
        $from = $season?->starts_on->toDateString() ?? ($filters['from'] ?? $today->startOfYear()->toDateString());
        $to = $season?->ends_on->toDateString() ?? ($filters['to'] ?? $today->toDateString());

        return Inertia::render('Weather/Report', [
            'farm' => $this->farm($farm),
            'filters' => ['from' => $from, 'to' => $to, 'season_id' => $season?->id],
            'seasons' => $seasons->map(fn (Season $s) => ['value' => $s->id, 'label' => $s->name])->values(),
            'report' => WeatherReport::compute($farm, $from, $to),
        ]);
    }

    /** @return array<string, mixed> */
    private function farm(Farm $farm): array
    {
        return [
            'id' => $farm->id, 'name' => $farm->name, 'timezone' => $farm->timezone ?: 'Asia/Aden',
            'map_url' => route('farms.map', $farm), 'weather_url' => route('farms.weather', $farm),
        ];
    }

    /** @return array<string, mixed> */
    private function location(WeatherLocation $location): array
    {
        return [
            'latitude' => (float) $location->latitude,
            'longitude' => (float) $location->longitude,
            'elevation' => $location->elevation_m !== null ? (float) $location->elevation_m : null,
            'updated_at' => $location->forecast_fetched_at?->toIso8601String(),
            'history_through' => $location->history_through?->toDateString(),
        ];
    }
}
