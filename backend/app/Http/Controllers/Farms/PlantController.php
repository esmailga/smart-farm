<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Services\GeoJson;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Farms\Services\PlantPlacement;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Farms\Services\PlantTimeline;
use App\Domains\Farms\Services\QrCodes;
use App\Domains\Farms\Services\TagCodeGenerator;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Services\SafetyIntervals;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PlantController extends Controller
{
    public function __construct(
        private readonly MapPresenter $presenter,
        private readonly PlantPlacement $placement,
        private readonly GeoJson $geo,
        private readonly CropCatalogue $catalogue,
    ) {}

    /** The plant card as a full page (also where a scanned QR tag lands). */
    public function show(Request $request, Farm $farm, Plant $plant): Response
    {
        Gate::authorize('view', $plant);

        /** @var Organization $organization */
        $organization = tenant();

        return Inertia::render('Plants/Show', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'organization' => $organization->name, 'map_url' => route('farms.map', $farm)],
            'plant' => [...$this->presenter->plant($plant), 'safety' => self::safety($farm, $plant)],
            'qrSvg' => app(QrCodes::class)->svg($plant->tagUrl()),
            'timeline' => app(PlantTimeline::class)->for($plant),
            'fruit' => Gate::allows('viewFruit', [Fruit::class, $farm]) ? FruitController::plantData($farm, $plant) : null,
            // Banana mats: the stems on the mat (null for other crops).
            'stems' => PlantStemController::data($farm, $plant),
            // Logging a bunch's harvest from the card.
            'harvest' => Gate::allows('record', [Harvest::class, $farm]) ? [
                'options' => HarvestController::options($farm),
                'crops' => $this->catalogue->options($farm->organization_id),
                'url' => route('farms.harvests.store', $farm),
                'manage_url' => Gate::allows('create', Warehouse::class) && app(AccessManager::class)->opensPanel($request->user(), $organization) ? url("/org/{$organization->slug}/warehouses/create") : null,
            ] : null,
            'taskWorkers' => Gate::allows('manageFarm', [Task::class, $farm])
                ? app(TaskBoard::class)->workers($farm)->map(fn ($u) => ['value' => $u->id, 'label' => $u->name])->all() : [],
            'can' => [
                'stems' => Gate::allows('record', [PlantStem::class, $farm]),
                'tasks_manage' => Gate::allows('manageFarm', [Task::class, $farm]),
                'fruit' => Gate::allows('recordFruit', [Fruit::class, $farm]),
                'edit' => Gate::allows('update', $plant),
                'note' => Gate::allows('create', [PlantNote::class, $farm]),
                'report' => Gate::allows('report', [HealthCase::class, $farm]),
            ],
            'urls' => [
                'report' => route('farms.cases.create', ['farm' => $farm, 'plant_ids' => [$plant->id]]),
                'notes' => route('farms.plants.notes.store', ['farm' => $farm, 'plant' => $plant->id]),
                'timeline' => route('farms.plants.timeline', ['farm' => $farm, 'plant' => $plant->id]),
            ],
        ]);
    }

    /** Data for the map's side panel. */
    public function panel(Farm $farm, Plant $plant): JsonResponse
    {
        Gate::authorize('view', $plant);

        return response()->json(['plant' => [...$this->presenter->plant($plant), 'growth' => $this->presenter->growth($plant), 'safety' => self::safety($farm, $plant)]]);
    }

    /**
     * Running spray intervals for the plant: no entry (REI) and no harvest (PHI).
     *
     * @return array{no_entry: string|null, no_harvest: string|null}
     */
    public static function safety(Farm $farm, Plant $plant): array
    {
        $safety = app(SafetyIntervals::class);
        $timezone = $farm->timezone ?: (string) config('app.timezone');
        $entry = $safety->noEntry($farm, [$plant->id])->first();
        $harvest = $safety->harvestBlocks($farm, [$plant->id], null, now($timezone)->toDateString())->first();

        return [
            'no_entry' => $entry ? $safety->noEntryText($entry, $timezone) : null,
            'no_harvest' => $harvest ? __('messages.no_harvest_until', [
                'date' => $harvest->harvest_allowed_on->translatedFormat('j M Y'), 'products' => $harvest->products,
            ]) : null,
        ];
    }

    public function store(Request $request, Farm $farm): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $this->validated($request, $farm);
        $this->placement->assertCanAdd($farm, 1, 'longitude');

        $plant = DB::transaction(function () use ($data, $farm): Plant {
            $plant = Plant::query()->create([...$data, 'farm_id' => $farm->id]);
            if ($plant->land_unit_id === null) {
                $this->placement->assignContainingUnits($farm, plantId: $plant->id);
            }
            app(PlantStems::class)->seedMothers($farm, [$plant->id]);

            return $plant->fresh();
        });

        return response()->json(['plant' => $this->presenter->plant($plant)], 201);
    }

    public function update(Request $request, Farm $farm, Plant $plant): JsonResponse
    {
        Gate::authorize('update', $plant);

        $plant->update($this->validated($request, $farm, $plant));
        if ($plant->wasChanged('crop_id')) {
            app(PlantStems::class)->seedMothers($farm, [$plant->id]);
        }

        return response()->json(['plant' => $this->presenter->plant($plant->fresh())]);
    }

    public function destroy(Farm $farm, Plant $plant): JsonResponse
    {
        Gate::authorize('delete', $plant);

        $plant->delete();

        return response()->json(['deleted' => true]);
    }

    /** Plants inside a polygon drawn on the map. */
    public function select(Request $request, Farm $farm): JsonResponse
    {
        $data = $request->validate(['geometry' => ['required', 'array']]);
        $polygon = $this->geo->toGeometry($data['geometry'], GeoJson::AREA_TYPES);

        $ids = DB::table('plants')
            ->where('farm_id', $farm->id)->whereNull('deleted_at')
            ->whereRaw('ST_Covers(ST_GeomFromGeoJSON(?), location)', [json_encode($this->presenter->geometry($polygon))])
            ->limit(PlantPlacement::MAX_BATCH)
            ->pluck('id');

        return response()->json(['ids' => $ids]);
    }

    /** New positions for plants dragged on the map (one plant or a whole selection). */
    public function move(Request $request, Farm $farm): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $request->validate([
            'positions' => ['required', 'array', 'min:1', 'max:'.PlantPlacement::MAX_BATCH],
            'positions.*.id' => ['required', 'uuid', 'distinct'],
            'positions.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'positions.*.latitude' => ['required', 'numeric', 'between:-90,90'],
        ]);

        return response()->json(['moved' => $this->placement->move($farm, array_values($data['positions']))]);
    }

    /** Change status, land unit or crop of, or delete, many plants at once. */
    public function bulk(Request $request, Farm $farm): JsonResponse
    {
        Gate::authorize('update', $farm);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.PlantPlacement::MAX_BATCH],
            'ids.*' => ['uuid'],
            'action' => ['required', Rule::in(['status', 'land_unit', 'crop', 'delete'])],
            'status' => ['required_if:action,status', 'nullable', Rule::enum(PlantStatus::class)],
            'land_unit_id' => ['nullable', 'uuid', $this->unitOfFarm($farm)],
            'crop_id' => ['required_if:action,crop', 'nullable', 'uuid'],
            'crop_variety_id' => ['nullable', 'uuid'],
            'rootstock_id' => ['nullable', 'uuid'],
        ]);

        $crop = [];
        if ($data['action'] === 'crop') {
            $crop = $this->catalogue->resolveSelection($farm->organization_id, $data['crop_id'], $data['crop_variety_id'] ?? null, $data['rootstock_id'] ?? null);
            $this->catalogue->assertCropAllowed($farm, $crop['crop_id'], $data['ids']);
        }

        $query = Plant::query()->where('farm_id', $farm->id)->whereIn('id', $data['ids']);

        $count = DB::transaction(function () use ($query, $data, $farm, $crop): int {
            $count = match ($data['action']) {
                'delete' => $query->update(['deleted_at' => now(), 'sync_version' => DB::raw("nextval('sync_version_seq')")]),
                'status' => $query->update(['status' => $data['status'], 'updated_at' => now(), 'sync_version' => DB::raw("nextval('sync_version_seq')")]),
                'land_unit' => $query->update(['land_unit_id' => $data['land_unit_id'] ?? null, 'updated_at' => now(), 'sync_version' => DB::raw("nextval('sync_version_seq')")]),
                'crop' => $query->update([...$crop, 'updated_at' => now(), 'sync_version' => DB::raw("nextval('sync_version_seq')")]),
            };
            if ($data['action'] === 'crop') {
                app(PlantStems::class)->seedMothers($farm, array_values(array_unique($data['ids'])));
            }

            activity('model')
                ->performedOn($farm)
                ->causedBy(auth()->user())
                ->withProperties(['action' => $data['action'], 'ids' => $data['ids'], 'status' => $data['status'] ?? null, 'land_unit_id' => $data['land_unit_id'] ?? null, ...$crop])
                ->event('plants_bulk_'.$data['action'])
                ->log('plants_bulk_'.$data['action']);

            return $count;
        });

        return response()->json(['updated' => $count]);
    }

    public function qr(Farm $farm, Plant $plant, QrCodes $qr): HttpResponse
    {
        Gate::authorize('view', $plant);

        return response($qr->svg($plant->tagUrl()), 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** Printable sheet of QR labels for chosen plants, a land unit (with everything inside it) or the whole farm. */
    public function labels(Request $request, Farm $farm, QrCodes $qr): Response
    {
        $data = $request->validate([
            'land_unit' => ['nullable', 'uuid', $this->unitOfFarm($farm)],
            'ids' => ['nullable', 'array', 'max:2000'],
            'ids.*' => ['uuid'],
        ]);

        $query = Plant::query()->where('farm_id', $farm->id)
            ->orderBy('row_no')->orderBy('position_no')->orderBy('tag_code');

        $unitName = null;
        if (! empty($data['ids'])) {
            $query->whereIn('id', $data['ids']);
        } elseif (! empty($data['land_unit'])) {
            /** @var LandUnit $unit */
            $unit = LandUnit::query()->findOrFail($data['land_unit']);
            $unitName = $unit->name;
            $query->whereIn('land_unit_id', app(LandUnitHierarchy::class)->descendantIds($unit));
        }

        $total = (clone $query)->count();
        $units = LandUnit::query()->where('farm_id', $farm->id)->get(['id', 'parent_id', 'name', 'type']);

        return Inertia::render('Plants/Labels', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm)],
            'unitName' => $unitName,
            'total' => $total,
            'limit' => 500,
            'labels' => $query->limit(500)->get()->map(fn (Plant $plant) => [
                'id' => $plant->id,
                'tag_code' => $plant->tag_code,
                'row_no' => $plant->row_no,
                'position_no' => $plant->position_no,
                'unit' => collect($this->presenter->path($plant->land_unit_id, $units))->pluck('name')->implode(' › '),
                'svg' => $qr->svg($plant->tagUrl()),
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Farm $farm, ?Plant $plant = null): array
    {
        $sometimes = $plant ? ['sometimes'] : [];

        $data = $request->validate([
            'longitude' => [...$sometimes, 'required', 'numeric', 'between:-180,180'],
            'latitude' => [...$sometimes, 'required', 'numeric', 'between:-90,90'],
            'tag_code' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[\pL\pN\-_.\/ ]+$/u'],
            'land_unit_id' => ['sometimes', 'nullable', 'uuid', $this->unitOfFarm($farm)],
            'row_no' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999'],
            'position_no' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999999'],
            'planted_at' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'source' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'required', Rule::enum(PlantStatus::class)],
            'health_score' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'height_cm' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'canopy_diameter_cm' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'trunk_circumference_cm' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'crop_id' => ['sometimes', 'nullable', 'uuid'],
            'crop_variety_id' => ['sometimes', 'nullable', 'uuid'],
            'rootstock_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $data = $this->withCrop($data, $farm, $plant);

        // A tag cannot be cleared: an empty value keeps the current (or a generated) tag.
        if (array_key_exists('tag_code', $data) && blank($data['tag_code'])) {
            unset($data['tag_code']);
        }

        if (filled($data['tag_code'] ?? null)) {
            $tag = TagCodeGenerator::normalize($data['tag_code']);
            $taken = Plant::query()->where('tag_code', $tag)->when($plant, fn ($q) => $q->whereKeyNot($plant->id))->exists();
            if ($taken) {
                throw ValidationException::withMessages(['tag_code' => __('messages.tag_taken')]);
            }
            $data['tag_code'] = $tag;
        }

        if (isset($data['longitude']) || isset($data['latitude'])) {
            $data['location'] = $this->geo->point(
                (float) ($data['longitude'] ?? $plant?->location?->getLongitude()),
                (float) ($data['latitude'] ?? $plant?->location?->getLatitude()),
            );
        }
        unset($data['longitude'], $data['latitude']);

        return $data;
    }

    /**
     * Checks the crop, variety and rootstock together. Changing the crop clears a
     * variety or rootstock that is not sent again. A plant keeps a hidden item it
     * already has.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withCrop(array $data, Farm $farm, ?Plant $plant): array
    {
        $fields = ['crop_id', 'crop_variety_id', 'rootstock_id'];
        if (! array_intersect($fields, array_keys($data))) {
            return $data;
        }

        $cropChanged = array_key_exists('crop_id', $data) && $data['crop_id'] !== $plant?->crop_id;
        $current = fn (string $field) => $cropChanged ? null : $plant?->getAttribute($field);
        $selection = [
            'crop_id' => array_key_exists('crop_id', $data) ? $data['crop_id'] : $plant?->crop_id,
            'crop_variety_id' => array_key_exists('crop_variety_id', $data) ? $data['crop_variety_id'] : $current('crop_variety_id'),
            'rootstock_id' => array_key_exists('rootstock_id', $data) ? $data['rootstock_id'] : $current('rootstock_id'),
        ];

        $unchanged = $plant !== null && $selection === [
            'crop_id' => $plant->crop_id, 'crop_variety_id' => $plant->crop_variety_id, 'rootstock_id' => $plant->rootstock_id,
        ];
        $resolved = $this->catalogue->resolveSelection(
            $farm->organization_id, $selection['crop_id'], $selection['crop_variety_id'], $selection['rootstock_id'], allowHidden: $unchanged,
        );
        if ($cropChanged) {
            $this->catalogue->assertCropAllowed($farm, $resolved['crop_id'], $plant ? [$plant->id] : []);
        }

        return [...$data, ...$resolved];
    }

    private function unitOfFarm(Farm $farm): Exists
    {
        return Rule::exists('land_units', 'id')->where('farm_id', $farm->id)->whereNull('deleted_at');
    }
}
