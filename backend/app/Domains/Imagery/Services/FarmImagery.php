<?php

namespace App\Domains\Imagery\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Imagery\Models\ImageryAlert;
use App\Domains\Imagery\Models\ImageryOverlay;
use App\Domains\Imagery\Models\ImageryScene;
use App\Domains\Imagery\Models\ImageryStat;
use Illuminate\Support\Collection;

/** What the imagery page and the map show: clear scenes, overlays, per-area series and alerts. */
class FarmImagery
{
    /**
     * Clear scenes, newest first, with the overlay of each index.
     *
     * @return list<array{id: string, date: string, platform: string|null, cloud: float|null, weak_spots_url: string|null, overlays: array<string, array{url: string, coordinates: list<array{0: float, 1: float}>}>}>
     */
    public function scenes(Farm $farm): array
    {
        $scenes = ImageryScene::query()->where('farm_id', $farm->id)->where('usable', true)
            ->orderByDesc('acquired_at')->get();
        $overlays = ImageryOverlay::query()->where('farm_id', $farm->id)->get()->groupBy('imagery_scene_id');

        return $scenes->map(fn (ImageryScene $s) => [
            'id' => $s->id,
            'date' => $s->acquired_on->toDateString(),
            'platform' => $s->platform,
            'cloud' => $s->scene_cloud_pct,
            // Null for older images that were not checked for weak spots.
            'weak_spots_url' => $s->weak_spots_checked ? route('farms.map.imagery.weak-spots', ['farm' => $farm->id, 'scene' => $s->id]) : null,
            'overlays' => $overlays->get($s->id, collect())->mapWithKeys(fn (ImageryOverlay $o) => [$o->index => [
                'url' => route('farms.imagery.overlay', ['farm' => $farm->id, 'overlay' => $o->id]),
                'coordinates' => $o->coordinates,
            ]])->all(),
        ])->values()->all();
    }

    /**
     * Areas that have statistics, each with its series per index (oldest first).
     *
     * @return list<array<string, mixed>>
     */
    public function areas(Farm $farm): array
    {
        $stats = ImageryStat::query()->where('farm_id', $farm->id)->orderBy('acquired_on')
            ->get(['land_unit_id', 'index', 'acquired_on', 'mean', 'p10', 'p90']);
        $units = LandUnit::query()->where('farm_id', $farm->id)->whereIn('id', $stats->pluck('land_unit_id')->unique())
            ->orderBy('name')->get(['id', 'name', 'type']);

        return $units->map(function (LandUnit $unit) use ($stats) {
            $own = $stats->where('land_unit_id', $unit->id)->groupBy('index');
            $series = $own->map(fn (Collection $rows) => $rows->map(fn (ImageryStat $s) => [
                'date' => $s->acquired_on->toDateString(), 'mean' => $s->mean, 'p10' => $s->p10, 'p90' => $s->p90,
            ])->values()->all())->all();
            $ndvi = $series['ndvi'] ?? [];
            $latest = end($ndvi) ?: null;
            $previous = count($ndvi) > 1 ? $ndvi[count($ndvi) - 2] : null;

            return [
                'id' => $unit->id,
                'name' => $unit->name,
                'type_label' => $unit->type->getLabel(),
                'latest' => $latest ? ['date' => $latest['date'], 'ndvi' => $latest['mean'], 'change' => $previous ? round($latest['mean'] - $previous['mean'], 4) : null] : null,
                'series' => $series,
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> alerts of the last 90 days, newest first */
    public function alerts(Farm $farm, bool $canReport): array
    {
        $alerts = ImageryAlert::query()->where('farm_id', $farm->id)
            ->where('acquired_on', '>=', now()->subDays(90)->toDateString())
            ->with('landUnit:id,name')->orderByDesc('acquired_on')->orderByDesc('drop_pct')->get();

        return $alerts->map(fn (ImageryAlert $a) => [
            'id' => $a->id,
            'area' => $a->landUnit?->name,
            'land_unit_id' => $a->land_unit_id,
            'index' => $a->index,
            'date' => $a->acquired_on->toDateString(),
            'value' => $a->value,
            'baseline' => $a->baseline,
            'drop' => $a->drop_pct,
            'case_url' => $canReport ? route('farms.cases.create', ['farm' => $farm->id, 'land_unit_id' => $a->land_unit_id]) : null,
        ])->values()->all();
    }

    /** @return list<array{index: string, stops: list<array{0: float, 1: string}>}> */
    public function legends(): array
    {
        return collect(config('imagery.indices'))->map(fn (string $i) => ['index' => $i, 'stops' => config("imagery.ramps.{$i}")])->values()->all();
    }
}
