<?php

namespace App\Http\Presenters;

use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Calendar\Services\CropCalendars;
use App\Domains\Calendar\Services\CropCycles;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Irrigation\Enums\AssetCondition;
use App\Domains\Irrigation\Enums\IrrigationAssetType;
use App\Domains\Irrigation\Models\IrrigationAsset;
use Clickbar\Magellan\Data\Geometries\Geometry;
use Clickbar\Magellan\IO\Generator\Geojson\GeojsonGenerator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Shapes farms, land units and plants for the web app (labels already translated). */
class MapPresenter
{
    public function __construct(
        private readonly GeojsonGenerator $geojson,
        private readonly CropCatalogue $catalogue,
        private readonly CropCalendars $calendars,
        private readonly CropCycles $cycles,
    ) {}

    /** @return array<string, mixed> */
    public function options(?string $organizationId = null): array
    {
        return [
            'crops' => $organizationId ? $this->catalogue->options($organizationId) : [],
            'land_unit_types' => array_map(fn (LandUnitType $t) => [
                'value' => $t->value,
                'label' => $t->getLabel(),
                'color' => $t->defaultColor(),
                'shape' => $t->defaultShape(),
                'child_default' => LandUnitType::defaultFor($t)->value,
            ], LandUnitType::cases()),
            'irrigation_types' => array_map(fn (IrrigationAssetType $t) => [
                'value' => $t->value,
                'label' => $t->getLabel(),
                'color' => $t->color(),
                'shape' => $t->shape(),
                'fields' => $t->fields(),
            ], IrrigationAssetType::cases()),
            'asset_conditions' => array_map(fn (AssetCondition $c) => [
                'value' => $c->value,
                'label' => $c->getLabel(),
                'color' => $c->color(),
            ], AssetCondition::cases()),
            'plant_statuses' => array_map(fn (PlantStatus $s) => [
                'value' => $s->value,
                'label' => $s->getLabel(),
                'color' => $s->color(),
            ], PlantStatus::cases()),
        ];
    }

    /** @return array<string, mixed> */
    public function landUnit(LandUnit $unit, int $plants = 0): array
    {
        return [
            'id' => $unit->id,
            'parent_id' => $unit->parent_id,
            'type' => $unit->type->value,
            'type_label' => $unit->type->getLabel(),
            'name' => $unit->name,
            'code' => $unit->code,
            'area_m2' => $unit->area_m2 !== null ? (float) $unit->area_m2 : null,
            'length_m' => $unit->length_m !== null ? (float) $unit->length_m : null,
            'color' => $unit->displayColor(),
            'notes' => $unit->notes,
            'has_geometry' => $unit->geometry !== null,
            'plants' => $plants,
            // The crop sown on the whole area, when its plants are not on the map one by one.
            'crop_id' => $unit->crop_id,
            'crop_variety_id' => $unit->crop_variety_id,
            'planted_on' => $unit->planted_on?->toDateString(),
        ];
    }

    /**
     * @param  Collection<int, LandUnit>  $units
     * @return list<array<string, mixed>>
     */
    public function landUnits(Farm $farm, Collection $units): array
    {
        $counts = DB::table('plants')->where('farm_id', $farm->id)->whereNull('deleted_at')
            ->whereNotNull('land_unit_id')->groupBy('land_unit_id')
            ->selectRaw('land_unit_id, count(*) AS total')->pluck('total', 'land_unit_id');

        return $units->map(fn (LandUnit $u) => $this->landUnit($u, (int) ($counts[$u->id] ?? 0)))->values()->all();
    }

    /** @return array<string, mixed> */
    public function plant(Plant $plant, ?Collection $units = null): array
    {
        $units ??= LandUnit::query()->where('farm_id', $plant->farm_id)->get(['id', 'parent_id', 'name', 'type']);

        return [
            'id' => $plant->id,
            'tag_code' => $plant->tag_code,
            'status' => $plant->status->value,
            'status_label' => $plant->status->getLabel(),
            'status_color' => $plant->status->color(),
            'land_unit_id' => $plant->land_unit_id,
            ...$this->crop($plant),
            'land_unit_path' => $this->path($plant->land_unit_id, $units),
            'longitude' => $plant->location?->getLongitude(),
            'latitude' => $plant->location?->getLatitude(),
            'row_no' => $plant->row_no,
            'position_no' => $plant->position_no,
            'planted_at' => $plant->planted_at?->toDateString(),
            'source' => $plant->source,
            'health_score' => $plant->health_score,
            'height_cm' => $plant->height_cm !== null ? (float) $plant->height_cm : null,
            'canopy_diameter_cm' => $plant->canopy_diameter_cm !== null ? (float) $plant->canopy_diameter_cm : null,
            'trunk_circumference_cm' => $plant->trunk_circumference_cm !== null ? (float) $plant->trunk_circumference_cm : null,
            'notes' => $plant->notes,
            'created_at' => $plant->created_at?->toIso8601String(),
            'updated_at' => $plant->updated_at?->toIso8601String(),
            'stems' => app(PlantStems::class)->summary($plant),
            'tag_url' => $plant->tagUrl(),
            'qr_url' => route('farms.plants.qr', ['farm' => $plant->farm_id, 'plant' => $plant->id]),
            'card_url' => route('farms.plants.show', ['farm' => $plant->farm_id, 'plant' => $plant->id]),
        ];
    }

    /**
     * Crop, variety and rootstock of a plant, named as its organization sees them.
     *
     * @return array<string, mixed>
     */
    public function crop(Plant $plant): array
    {
        $crop = $plant->crop_id ? $this->catalogue->byId($plant->organization_id)->get($plant->crop_id) : null;
        $find = fn (string $list, ?string $id) => $crop && $id ? collect($crop[$list])->firstWhere('id', $id) : null;

        return [
            'crop_id' => $plant->crop_id,
            'crop_variety_id' => $plant->crop_variety_id,
            'rootstock_id' => $plant->rootstock_id,
            'crop' => $crop ? ['id' => $crop['id'], 'code' => $crop['code'], 'name' => $crop['name'], 'image_url' => $crop['image_url']] : null,
            'variety_name' => $find('varieties', $plant->crop_variety_id)['name'] ?? null,
            'rootstock_name' => $find('rootstocks', $plant->rootstock_id)['name'] ?? null,
        ];
    }

    /**
     * Names from the top of the hierarchy down to the unit, e.g. ["North field", "Block A", "Row 3"].
     *
     * @param  Collection<int, LandUnit>  $units
     * @return list<array{id: string, name: string, type: string}>
     */
    public function path(?string $unitId, Collection $units): array
    {
        $byId = $units->keyBy('id');
        $path = [];
        $guard = 0;
        while ($unitId !== null && ($unit = $byId->get($unitId)) && $guard++ < 50) {
            array_unshift($path, ['id' => $unit->id, 'name' => $unit->name, 'type' => $unit->type->getLabel()]);
            $unitId = $unit->parent_id;
        }

        return $path;
    }

    /** @return array{land_units: array<string, mixed>, plants: array<string, mixed>} */
    public function features(Farm $farm): array
    {
        $units = DB::select(<<<'SQL'
            SELECT id, parent_id, type, name, color, ST_AsGeoJSON(geometry, 7) AS geometry,
                   ST_AsGeoJSON(ST_PointOnSurface(geometry), 7) AS label_point
            FROM land_units
            WHERE farm_id = ? AND deleted_at IS NULL AND geometry IS NOT NULL
            ORDER BY ST_Area(geometry::geography) DESC
            SQL, [$farm->id]);

        $plants = DB::select(<<<'SQL'
            SELECT p.id, p.tag_code, p.status, p.land_unit_id, p.crop_id, p.crop_variety_id, p.row_no, p.position_no, p.planted_at, p.health_score,
                   ST_X(p.location) AS lon, ST_Y(p.location) AS lat, st.stems, st.bunches
            FROM plants p
            LEFT JOIN (
                SELECT plant_id, count(*) AS stems, count(*) FILTER (WHERE stage IN ('bunch_emerged', 'ready')) AS bunches
                FROM plant_stems
                WHERE farm_id = ? AND removed_on IS NULL AND deleted_at IS NULL
                GROUP BY plant_id
            ) st ON st.plant_id = p.id
            WHERE p.farm_id = ? AND p.deleted_at IS NULL AND p.location IS NOT NULL
            SQL, [$farm->id, $farm->id]);

        $assets = DB::select(<<<'SQL'
            SELECT id, type, name, condition, ST_AsGeoJSON(geometry, 7) AS geometry
            FROM irrigation_assets
            WHERE farm_id = ? AND deleted_at IS NULL AND geometry IS NOT NULL
            ORDER BY type
            SQL, [$farm->id]);

        $outline = DB::selectOne('SELECT ST_AsGeoJSON(boundary, 7) AS geometry FROM farms WHERE id = ? AND boundary IS NOT NULL', [$farm->id]);

        $colors = collect(PlantStatus::cases())->mapWithKeys(fn (PlantStatus $s) => [$s->value => $s->color()]);

        return [
            // The farm's own outline (MultiPolygon), or null.
            'outline' => $outline ? json_decode($outline->geometry, true) : null,
            'land_units' => [
                'type' => 'FeatureCollection',
                'features' => array_map(fn ($u) => [
                    'type' => 'Feature',
                    'id' => $u->id,
                    'geometry' => json_decode($u->geometry, true),
                    'properties' => [
                        'id' => $u->id,
                        'parent_id' => $u->parent_id,
                        'type' => $u->type,
                        'name' => $u->name,
                        'color' => $u->color ?: LandUnitType::from($u->type)->defaultColor(),
                        'label_point' => json_decode((string) $u->label_point, true)['coordinates'] ?? null,
                    ],
                ], $units),
            ],
            'plants' => [
                'type' => 'FeatureCollection',
                'features' => array_map(fn ($p) => [
                    'type' => 'Feature',
                    'geometry' => ['type' => 'Point', 'coordinates' => [round((float) $p->lon, 7), round((float) $p->lat, 7)]],
                    'properties' => [
                        'id' => $p->id,
                        'tag' => $p->tag_code,
                        'status' => $p->status,
                        'color' => $colors[$p->status] ?? '#16a34a',
                        'land_unit_id' => $p->land_unit_id,
                        'crop' => $p->crop_id,
                        'variety' => $p->crop_variety_id,
                        'row' => $p->row_no,
                        'pos' => $p->position_no,
                        // For the hover summary.
                        'planted' => $p->planted_at ? substr((string) $p->planted_at, 0, 10) : null,
                        'health' => $p->health_score,
                        // Banana mats: stems standing and how many carry a bunch.
                        'stems' => $p->stems !== null ? (int) $p->stems : null,
                        'bunches' => $p->bunches !== null ? (int) $p->bunches : null,
                    ],
                ], $plants),
            ],
            'irrigation' => [
                'type' => 'FeatureCollection',
                'features' => array_map(fn ($a) => [
                    'type' => 'Feature',
                    'id' => $a->id,
                    'geometry' => json_decode($a->geometry, true),
                    'properties' => [
                        'id' => $a->id,
                        'type' => $a->type,
                        'name' => $a->name,
                        'color' => IrrigationAssetType::from($a->type)->color(),
                        'condition' => $a->condition,
                    ],
                ], $assets),
            ],
        ];
    }

    /**
     * The growth stage the crop calendar expects today and the last stage recorded.
     *
     * @return array{expected: list<string>, calendar: string|null, last: array{stage: string, observed_on: string, deviation_days: int|null}|null}
     */
    public function growth(Plant $plant): array
    {
        $last = StageObservation::query()->whereHas('plants', fn ($q) => $q->whereKey($plant->id))
            ->with('stage')->latest('observed_on')->latest()->first();
        $result = [
            'expected' => [],
            'calendar' => null,
            'last' => $last ? ['stage' => $last->stage->name, 'observed_on' => $last->observed_on->toDateString(), 'deviation_days' => $last->deviation_days] : null,
        ];
        if (! $plant->crop_id) {
            return $result;
        }
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plant->farm_id);
        $calendar = $this->calendars->for($farm, $plant->crop_id, $plant->crop_variety_id);
        if (! $calendar) {
            return $result;
        }
        $today = $farm->today();
        $reference = $this->cycles->reference($calendar, $farm, $today, collect([$plant->planted_at]),
            $plant->land_unit_id ? $this->cycles->withAncestors($plant->land_unit_id) : [], [$plant->id]);
        $result['calendar'] = $calendar->mode->getLabel();
        $result['expected'] = $this->calendars->expectedOn($calendar, $today, $reference)
            ->map(fn ($s) => (string) $s->stage->name)->values()->all();

        return $result;
    }

    /** @return array<string, mixed> */
    public function irrigationAsset(IrrigationAsset $asset): array
    {
        $asset->loadMissing(['landUnits:id,name', 'equipment:id,name']);

        return [
            'id' => $asset->id,
            'type' => $asset->type->value,
            'type_label' => $asset->type->getLabel(),
            'name' => $asset->name,
            'code' => $asset->code,
            'condition' => $asset->condition->value,
            'condition_label' => $asset->condition->getLabel(),
            'depth_m' => $asset->depth_m !== null ? (float) $asset->depth_m : null,
            'capacity_m3' => $asset->capacity_m3 !== null ? (float) $asset->capacity_m3 : null,
            'flow_rate_m3h' => $asset->flow_rate_m3h !== null ? (float) $asset->flow_rate_m3h : null,
            'diameter_mm' => $asset->diameter_mm,
            'length_m' => $asset->length_m !== null ? (float) $asset->length_m : null,
            'equipment_id' => $asset->equipment_id,
            'equipment_name' => $asset->equipment?->name,
            'land_unit_ids' => $asset->landUnits->pluck('id')->values()->all(),
            'notes' => $asset->notes,
            'geometry' => $this->geometry($asset->geometry),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function irrigationAssets(Farm $farm): array
    {
        return IrrigationAsset::query()->where('farm_id', $farm->id)->with(['landUnits:id,name', 'equipment:id,name'])
            ->orderBy('type')->orderBy('name')->get()
            ->map(fn (IrrigationAsset $a) => $this->irrigationAsset($a))->values()->all();
    }

    /** Bounding box [west, south, east, north] of everything on the farm map, or null. */
    public function bounds(Farm $farm): ?array
    {
        $box = DB::selectOne(<<<'SQL'
            SELECT ST_XMin(e) AS w, ST_YMin(e) AS s, ST_XMax(e) AS e, ST_YMax(e) AS n FROM (
                SELECT ST_Extent(g) AS e FROM (
                    SELECT geometry AS g FROM land_units WHERE farm_id = ? AND deleted_at IS NULL AND geometry IS NOT NULL
                    UNION ALL SELECT location FROM plants WHERE farm_id = ? AND deleted_at IS NULL AND location IS NOT NULL
                    UNION ALL SELECT geometry FROM irrigation_assets WHERE farm_id = ? AND deleted_at IS NULL AND geometry IS NOT NULL
                    UNION ALL SELECT boundary FROM farms WHERE id = ? AND boundary IS NOT NULL
                    UNION ALL SELECT location FROM farms WHERE id = ? AND location IS NOT NULL
                ) parts
            ) extent
            SQL, [$farm->id, $farm->id, $farm->id, $farm->id, $farm->id]);

        return $box?->w !== null ? [(float) $box->w, (float) $box->s, (float) $box->e, (float) $box->n] : null;
    }

    /** @return array{latitude: float, longitude: float}|null */
    public function farmLocation(Farm $farm): ?array
    {
        if (! $farm->location) {
            return null;
        }

        return [
            'latitude' => round($farm->location->getLatitude(), 6),
            'longitude' => round($farm->location->getLongitude(), 6),
        ];
    }

    /**
     * Initial center and zoom when a farm has coordinates saved but no polygon extent yet.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}|null  $bounds
     * @return array{center: array{0: float, 1: float}, zoom: int}|null
     */
    public function initialView(Farm $farm, ?array $bounds): ?array
    {
        if (! $farm->location) {
            return null;
        }
        if ($bounds !== null && ($bounds[0] !== $bounds[2] || $bounds[1] !== $bounds[3])) {
            return null;
        }

        return [
            'center' => [round($farm->location->getLongitude(), 6), round($farm->location->getLatitude(), 6)],
            'zoom' => $farm->map_zoom ?? (int) config('map.default_farm_zoom', 17),
        ];
    }

    /**
     * Bounding box [west, south, east, north] constraining pan/zoom when the farm map is locked.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public function lockBounds(Farm $farm): ?array
    {
        $bounds = $this->bounds($farm);
        if ($bounds === null) {
            return null;
        }

        [$w, $s, $e, $n] = $bounds;
        if ($w !== $e || $s !== $n) {
            $padLng = max(($e - $w) * 0.25, 0.0015);
            $padLat = max(($n - $s) * 0.25, 0.0015);

            return [
                max(-180.0, round($w - $padLng, 6)),
                max(-85.0, round($s - $padLat, 6)),
                min(180.0, round($e + $padLng, 6)),
                min(85.0, round($n + $padLat, 6)),
            ];
        }

        $zoom = $farm->map_zoom ?? (int) config('map.default_farm_zoom', 17);
        $halfLat = min(0.5, max(0.0015, 180.0 / (2 ** max(1, $zoom - 1))));
        $halfLng = $halfLat / max(0.2, cos(deg2rad($s)));

        return [
            max(-180.0, round($w - $halfLng, 6)),
            max(-85.0, round($s - $halfLat, 6)),
            min(180.0, round($w + $halfLng, 6)),
            min(85.0, round($s + $halfLat, 6)),
        ];
    }

    /** Minimum zoom allowed while the farm map is locked, ensuring the full farm still fits on screen. */
    public function lockMinZoom(Farm $farm): ?int
    {
        $bounds = $this->lockBounds($farm);
        if ($bounds === null) {
            return null;
        }

        $spanLng = max(0.0005, $bounds[2] - $bounds[0]);

        return max(6, min(17, (int) floor(log(360.0 / $spanLng, 2))));
    }

    public function geometry(?Geometry $geometry): ?array
    {
        return $geometry ? $this->geojson->generate($geometry) : null;
    }
}
