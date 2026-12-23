<?php

namespace App\Domains\Imagery\Services;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Imagery\Models\ImageryOverlay;
use App\Domains\Imagery\Models\ImageryScene;
use App\Domains\Imagery\Models\ImageryStat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Sends a farm's areas to the imagery worker and stores what comes back: one row
 * per scene, index statistics and weak spots per clear area, and the coloured overlays. The first
 * run fetches the last 12 months; later runs look back a few days for new scenes.
 */
class ImageryRefresher
{
    /** Calls to the worker per farm and run (each handles up to scenes_per_call scenes). */
    private const MAX_CALLS = 48;

    public function __construct(
        private readonly ImageryWorker $worker,
        private readonly Entitlements $entitlements,
        private readonly ImageryAlerts $alerts,
        private readonly WeakSpots $weakSpots,
    ) {}

    /**
     * With $seconds, no further call is started that might end after that time. Finished
     * calls are stored, so the next run continues where this one stopped.
     *
     * @return array{scenes: int, usable: int, more: bool}|null null when the farm has no
     *                                                          imagery add-on or no areas drawn
     */
    public function refresh(Farm $farm, ?int $seconds = null): ?array
    {
        if (! $this->entitlements->enabled($farm, FeatureCode::SatelliteImagery)) {
            return null;
        }
        $areas = $this->areas($farm);
        if ($areas === []) {
            return null;
        }

        $now = CarbonImmutable::now();
        $from = $farm->imagery_checked_at
            ? CarbonImmutable::parse($farm->imagery_checked_at)->subDays((int) config('imagery.lookback_days'))
            : $now->subMonths((int) config('imagery.backfill_months'));
        // Recent scenes stored before weak spots existed are read once more.
        $unchecked = ImageryScene::query()->withoutGlobalScopes()->where('farm_id', $farm->id)
            ->where('usable', true)->where('weak_spots_checked', false)
            ->where('acquired_at', '>=', $now->subDays((int) config('imagery.weak_spots.history_days')))
            ->orderBy('acquired_at')->get(['id', 'scene_key', 'acquired_at']);
        if ($unchecked->isNotEmpty()) {
            $from = $from->min(CarbonImmutable::parse($unchecked->first()->acquired_at));
        }
        $skip = ImageryScene::query()->withoutGlobalScopes()->where('farm_id', $farm->id)
            ->where('acquired_at', '>=', $from->subDay())->whereNotIn('id', $unchecked->pluck('id'))->pluck('scene_key')->all();

        $request = [
            'bbox' => $this->bbox($farm, array_column($areas, 'id')),
            'from' => $from->toDateString(),
            'to' => $now->toDateString(),
            'areas' => $areas,
            'mask' => $this->outline($farm),
            'max_scene_cloud' => (float) config('imagery.max_scene_cloud'),
            'max_area_cloud' => (float) config('imagery.max_area_cloud'),
            'max_scenes' => (int) config('imagery.scenes_per_call'),
            'ramps' => config('imagery.ramps'),
            'weak_spots' => Arr::only(config('imagery.weak_spots'), ['min_difference', 'min_pixels', 'min_area_pixels', 'min_ndvi']),
        ];

        $started = hrtime(true);
        $count = $usable = 0;
        $more = false;
        for ($call = 0; $call < self::MAX_CALLS; $call++) {
            $result = $this->worker->process($request + ['skip_scenes' => $skip]);
            foreach ($result['scenes'] as $scene) {
                $stored = $this->store($farm, $scene);
                $skip[] = $stored->scene_key;
                $count++;
                $usable += (int) $stored->usable;
            }
            $more = (bool) ($result['more'] ?? false);
            if (! $more || $result['scenes'] === []) {
                break;
            }
            if ($seconds !== null && (hrtime(true) - $started) / 1e9 + (int) config('imagery.timeout') > $seconds) {
                break;
            }
        }

        if (! $more) {
            DB::table('farms')->where('id', $farm->id)->update(['imagery_checked_at' => $now]);
            $farm->imagery_checked_at = $now;
        }
        $this->alerts->evaluate($farm);

        return ['scenes' => $count, 'usable' => $usable, 'more' => $more];
    }

    /**
     * Fields, blocks, sections and greenhouses that have been drawn.
     *
     * @return list<array{id: string, geometry: array<string, mixed>}>
     */
    public function areas(Farm $farm): array
    {
        return DB::table('land_units')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')
            ->whereIn('type', config('imagery.area_types'))
            ->whereNotNull('geometry')->whereRaw('ST_Dimension(geometry) = 2')
            ->orderBy('name')
            ->get(['id', DB::raw('ST_AsGeoJSON(geometry, 7) AS geojson')])
            ->map(fn ($row) => ['id' => $row->id, 'geometry' => json_decode($row->geojson, true)])
            ->all();
    }

    /** @return array<string, mixed>|null the farm outline, so overlays cover the whole farm */
    private function outline(Farm $farm): ?array
    {
        $json = DB::table('farms')->where('id', $farm->id)->whereNotNull('boundary')->value(DB::raw('ST_AsGeoJSON(boundary, 7)'));

        return $json ? json_decode($json, true) : null;
    }

    /**
     * @param  list<string>  $unitIds
     * @return array{0: float, 1: float, 2: float, 3: float} west, south, east, north
     */
    private function bbox(Farm $farm, array $unitIds): array
    {
        $row = DB::selectOne(
            'SELECT ST_XMin(e) AS w, ST_YMin(e) AS s, ST_XMax(e) AS e, ST_YMax(e) AS n FROM (
                SELECT ST_Extent(g) AS e FROM (
                    SELECT geometry AS g FROM land_units WHERE id = ANY(?::uuid[])
                    UNION ALL SELECT boundary FROM farms WHERE id = ? AND boundary IS NOT NULL
                ) parts
            ) extent',
            ['{'.implode(',', $unitIds).'}', $farm->id],
        );

        return [(float) $row->w, (float) $row->s, (float) $row->e, (float) $row->n];
    }

    /** @param  array<string, mixed>  $scene  one scene from the worker's response */
    private function store(Farm $farm, array $scene): ImageryScene
    {
        $acquired = CarbonImmutable::parse($scene['datetime']);
        $usableAreas = array_values(array_filter($scene['areas'], fn (array $a) => $a['usable'] ?? false));

        return DB::transaction(function () use ($farm, $scene, $acquired, $usableAreas) {
            $record = ImageryScene::query()->withoutGlobalScopes()->updateOrCreate(
                ['farm_id' => $farm->id, 'scene_key' => $scene['id']],
                [
                    'organization_id' => $farm->organization_id,
                    'platform' => $scene['platform'] ?? null,
                    'acquired_at' => $acquired,
                    'acquired_on' => $acquired->setTimezone($farm->timezone ?: 'Asia/Aden')->toDateString(),
                    'scene_cloud_pct' => $scene['cloud_cover'] ?? null,
                    'usable' => $usableAreas !== [],
                    'weak_spots_checked' => array_filter($usableAreas, fn (array $a) => ! array_key_exists('weak_spots', $a)) === [],
                ],
            );

            foreach ($usableAreas as $area) {
                foreach ($area['indices'] as $index => $stats) {
                    if (($stats['mean'] ?? null) === null) {
                        continue;
                    }
                    ImageryStat::query()->withoutGlobalScopes()->updateOrCreate(
                        ['land_unit_id' => $area['id'], 'imagery_scene_id' => $record->id, 'index' => $index],
                        [
                            'organization_id' => $farm->organization_id, 'farm_id' => $farm->id,
                            'acquired_on' => $record->acquired_on,
                            ...array_map(fn ($v) => $v === null ? null : round((float) $v, 4), array_intersect_key($stats, array_flip(['mean', 'min', 'max', 'p10', 'p90', 'std']))),
                            'pixels' => (int) $stats['pixels'],
                            'cloud_pct' => $area['cloud_pct'] ?? null,
                        ],
                    );
                }
            }

            $this->weakSpots->store($farm, $record, $usableAreas);

            $disk = (string) config('imagery.disk');
            foreach ($scene['overlays'] ?? [] as $index => $overlay) {
                $path = "imagery/{$farm->id}/{$scene['id']}-{$index}.png";
                Storage::disk($disk)->put($path, base64_decode($overlay['png']));
                ImageryOverlay::query()->withoutGlobalScopes()->updateOrCreate(
                    ['imagery_scene_id' => $record->id, 'index' => $index],
                    ['organization_id' => $farm->organization_id, 'farm_id' => $farm->id, 'path' => $path, 'coordinates' => $overlay['coordinates']],
                );
            }

            return $record;
        });
    }
}
