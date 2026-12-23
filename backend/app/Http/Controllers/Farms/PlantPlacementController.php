<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\LandUnitType;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Farms\Services\GridGenerator;
use App\Domains\Farms\Services\PlantImporter;
use App\Domains\Farms\Services\PlantPlacement;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use Clickbar\Magellan\Data\Geometries\LineString;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Many plants at once: orchard grid generator and file import. Both preview before saving. */
class PlantPlacementController extends Controller
{
    /** Preview returns at most this many points to draw on the map. */
    private const PREVIEW_POINTS = 5000;

    public function __construct(
        private readonly PlantPlacement $placement,
        private readonly MapPresenter $presenter,
        private readonly GeoJson $geo,
        private readonly CropCatalogue $catalogue,
    ) {}

    public function grid(Request $request, Farm $farm, GridGenerator $grid): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $request->validate([
            'land_unit_id' => ['nullable', 'uuid', Rule::exists('land_units', 'id')->where('farm_id', $farm->id)->whereNull('deleted_at')],
            'geometry' => ['required_without:land_unit_id', 'nullable', 'array'],
            'row_spacing' => ['required', 'numeric', 'min:0.2', 'max:100'],
            'plant_spacing' => ['required', 'numeric', 'min:0.1', 'max:100'],
            'bearing' => ['nullable', 'numeric', 'min:0', 'max:360'],
            'margin' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'pattern' => ['nullable', Rule::in(GridGenerator::PATTERNS)],
            'create_rows' => ['sometimes', 'boolean'],
            'planted_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'crop_id' => ['nullable', 'uuid'],
            'crop_variety_id' => ['nullable', 'uuid'],
            'rootstock_id' => ['nullable', 'uuid'],
            'commit' => ['sometimes', 'boolean'],
        ]);

        $crop = $this->catalogue->resolveSelection($farm->organization_id, $data['crop_id'] ?? null, $data['crop_variety_id'] ?? null, $data['rootstock_id'] ?? null);
        $this->catalogue->assertCropAllowed($farm, $crop['crop_id']);

        $unit = null;
        if (! empty($data['land_unit_id'])) {
            $unit = LandUnit::query()->findOrFail($data['land_unit_id']);
            $polygon = $this->presenter->geometry($unit->geometry);
            if (! in_array($polygon['type'] ?? null, GeoJson::AREA_TYPES, true)) {
                throw ValidationException::withMessages(['land_unit_id' => __('messages.grid_needs_area')]);
            }
        } else {
            $polygon = $this->presenter->geometry($this->geo->toGeometry($data['geometry'], GeoJson::AREA_TYPES));
        }

        // A multipolygon is filled part by part with continuous row numbers.
        $parts = $polygon['type'] === 'MultiPolygon' ? $polygon['coordinates'] : [$polygon['coordinates']];
        $points = [];
        foreach ($parts as $rings) {
            $offset = $points === [] ? 0 : max(array_column($points, 'row_no'));
            foreach ($grid->generate(
                $rings,
                (float) $data['row_spacing'],
                (float) $data['plant_spacing'],
                (float) ($data['bearing'] ?? 0),
                (float) ($data['margin'] ?? 0),
                $data['pattern'] ?? 'rectangular',
                PlantPlacement::MAX_BATCH - count($points),
            ) as $point) {
                $point['row_no'] += $offset;
                $points[] = $point;
            }
        }

        if ($points === []) {
            throw ValidationException::withMessages(['plant_spacing' => __('messages.grid_empty')]);
        }

        $rowCount = count(array_unique(array_column($points, 'row_no')));

        if (! $request->boolean('commit')) {
            $this->placement->assertCanAdd($farm, count($points), 'plant_spacing');

            return response()->json([
                'count' => count($points),
                'rows' => $rowCount,
                'points' => array_map(fn (array $p) => [$p['longitude'], $p['latitude']], array_slice($points, 0, self::PREVIEW_POINTS)),
            ]);
        }

        $result = DB::transaction(function () use ($farm, $unit, $points, $data, $crop): array {
            $rowUnits = [];
            if (($data['create_rows'] ?? false)) {
                $rowUnits = $this->createRowUnits($farm, $unit, $points);
            }

            $rows = array_map(fn (array $p) => [
                ...$p,
                'land_unit_id' => $rowUnits[$p['row_no']] ?? $unit?->id,
                'planted_at' => $data['planted_at'] ?? null,
                ...$crop,
            ], $points);

            return $this->placement->insert($farm, $rows, 'grid');
        });

        return response()->json([...$result, 'rows' => $rowCount], 201);
    }

    public function import(Request $request, Farm $farm, PlantImporter $importer): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $request->validate([
            'file' => ['required', 'file', 'max:10240'],
            'land_unit_id' => ['nullable', 'uuid', Rule::exists('land_units', 'id')->where('farm_id', $farm->id)->whereNull('deleted_at')],
            'skip_invalid' => ['sometimes', 'boolean'],
            'commit' => ['sometimes', 'boolean'],
        ]);

        if (! in_array(strtolower($data['file']->getClientOriginalExtension()), PlantImporter::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => __('messages.import_unsupported_file')]);
        }

        $result = $importer->read($farm, $data['file']);
        $this->catalogue->assertCropAllowed($farm, array_column($result['rows'], 'crop_id'), field: 'file');
        $badLines = count(array_unique(array_column($result['errors'], 'line')));

        if (! $request->boolean('commit')) {
            return response()->json([
                'total' => $result['total'],
                'valid' => count($result['rows']),
                'errors' => array_slice($result['errors'], 0, 200),
                'invalid' => $badLines,
                'points' => array_map(fn (array $r) => [$r['longitude'], $r['latitude']], array_slice($result['rows'], 0, self::PREVIEW_POINTS)),
            ]);
        }

        if ($result['errors'] !== [] && ! $request->boolean('skip_invalid')) {
            throw ValidationException::withMessages(['file' => __('messages.import_has_errors', ['count' => $badLines])]);
        }

        $rows = array_map(function (array $r) {
            unset($r['line']);

            return array_filter($r, fn ($v) => $v !== null);
        }, $result['rows']);

        $inserted = $this->placement->insert($farm, $rows, 'import', $data['land_unit_id'] ?? null);

        return response()->json([...$inserted, 'skipped' => $badLines], 201);
    }

    /** CSV template with English headers (Arabic headers are accepted too). */
    public function template(Farm $farm): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            echo "\xEF\xBB\xBF".implode(',', PlantImporter::TEMPLATE_COLUMNS)."\n";
            echo "15.3547210,44.2066120,,1,1,healthy,2026-01-15,coffee,udaini,\n";
            echo "15.3547480,44.2066650,,1,2,healthy,2026-01-15,coffee,udaini,\n";
        }, 'plants-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * One "row" land unit per generated row, drawn from its first to its last plant.
     *
     * @param  list<array{longitude: float, latitude: float, row_no: int, position_no: int}>  $points
     * @return array<int, string> row number => land unit id
     */
    private function createRowUnits(Farm $farm, ?LandUnit $parent, array $points): array
    {
        $byRow = [];
        foreach ($points as $p) {
            $byRow[$p['row_no']][] = $p;
        }

        $ids = [];
        foreach ($byRow as $rowNo => $rowPoints) {
            $first = $rowPoints[0];
            $last = $rowPoints[count($rowPoints) - 1];
            $geometry = count($rowPoints) > 1
                ? LineString::make([
                    Point::makeGeodetic($first['latitude'], $first['longitude']),
                    Point::makeGeodetic($last['latitude'], $last['longitude']),
                ])
                : null;

            $ids[$rowNo] = LandUnit::query()->create([
                'farm_id' => $farm->id,
                'parent_id' => $parent?->id,
                'type' => LandUnitType::Row,
                'name' => __('messages.row_name', ['number' => $rowNo]),
                'geometry' => $geometry,
                'sort' => $rowNo,
            ])->id;
        }

        return $ids;
    }
}
