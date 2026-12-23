<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Farms\Services\QrCodes;
use App\Domains\Harvest\Enums\CountMethod;
use App\Domains\Harvest\Enums\FruitColour;
use App\Domains\Harvest\Enums\FruitStage;
use App\Domains\Harvest\Enums\FruitStatus;
use App\Domains\Harvest\Models\Fruit;
use App\Domains\Harvest\Models\FruitCount;
use App\Domains\Harvest\Models\FruitMeasurement;
use App\Domains\Harvest\Services\FruitCounter;
use App\Domains\Harvest\Services\SampleFruits;
use App\Http\Controllers\Controller;
use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Fruit counts (one plant or a sampled area) and tagged sample fruits with their measurements. */
class FruitController extends Controller
{
    /** Largest file the fruit page sends, after it shrank the photo. */
    public const MAX_PHOTO_KB = 2048;

    /** The farm's fruit page: latest estimate per area, recent counts and the sample fruits. */
    public function index(Farm $farm, FruitCounter $counter, CropCatalogue $catalogue): Response
    {
        Gate::authorize('viewFruit', [Fruit::class, $farm]);

        $crops = $catalogue->byId($farm->organization_id);
        $units = LandUnit::query()->where('farm_id', $farm->id)->withTrashed()->pluck('name', 'id');
        $cropRef = fn (?string $id) => $id && ($c = $crops->get($id)) ? ['code' => $c['code'], 'name' => $c['name'], 'image_url' => $c['image_url']] : null;

        $counts = FruitCount::query()->where('farm_id', $farm->id)->with(['plant', 'creator'])
            ->orderByDesc('counted_on')->orderByDesc('created_at')->limit(200)->get();
        $fruits = Fruit::query()->where('farm_id', $farm->id)->with(['plant', 'measurements' => fn ($q) => $q->orderByDesc('measured_on')->orderByDesc('created_at')])
            ->orderBy('status')->orderByDesc('created_at')->limit(300)->get();

        return Inertia::render('Fruit/Index', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm)],
            'estimates' => $counter->latestByArea($farm)->values()->map(fn (array $e) => [
                'land_unit' => $units[$e['land_unit_id']] ?? null,
                'crop' => $cropRef($e['crop_id']),
                'stage' => $e['stage']->getLabel(),
                'method' => $e['method']->getLabel(),
                'counted_on' => $e['counted_on'],
                'estimated_total' => $e['estimated_total'],
            ])->all(),
            'counts' => $counts->map(fn (FruitCount $c) => [
                'id' => $c->id,
                'counted_on' => $c->counted_on->toDateString(),
                'crop' => $cropRef($c->crop_id),
                'plant' => $c->plant ? ['tag_code' => $c->plant->tag_code, 'url' => route('farms.plants.show', ['farm' => $farm, 'plant' => $c->plant_id])] : null,
                'land_unit' => $c->land_unit_id ? ($units[$c->land_unit_id] ?? null) : null,
                'stage' => $c->stage->getLabel(),
                'method' => $c->method->getLabel(),
                'count' => $c->count,
                'sample_size' => $c->sample_size,
                'plants_total' => $c->plants_total,
                'estimated_total' => $c->estimated_total,
                'by' => $c->creator?->name,
            ])->all(),
            'fruits' => $fruits->map(fn (Fruit $f) => $this->fruitRow($farm, $f))->all(),
            'labels_url' => route('farms.fruit.labels', $farm),
        ]);
    }

    public function storePlantCount(Request $request, Farm $farm, Plant $plant, FruitCounter $counter): JsonResponse
    {
        Gate::authorize('recordFruit', [Fruit::class, $farm]);
        $data = $request->validate([
            'stage' => ['required', Rule::enum(FruitStage::class)],
            'method' => ['nullable', Rule::in([CountMethod::Full->value, CountMethod::Estimated->value])],
            'counted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'count' => ['required', 'integer', 'min:0', 'max:10000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'plant_stem_id' => ['nullable', 'uuid'],
        ]);
        $count = $counter->countPlant($farm, $plant, $data);

        return response()->json(['count' => ['id' => $count->id, 'estimated_total' => $count->estimated_total]], 201);
    }

    public function storeAreaCount(Request $request, Farm $farm, FruitCounter $counter): JsonResponse
    {
        Gate::authorize('recordFruit', [Fruit::class, $farm]);
        $data = $request->validate([
            'land_unit_id' => ['required', 'uuid'],
            'crop_id' => ['nullable', 'uuid'],
            'stage' => ['required', Rule::enum(FruitStage::class)],
            'method' => ['required', Rule::in([CountMethod::Sampled->value, CountMethod::Estimated->value])],
            'counted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'samples' => ['nullable', 'array', 'max:500'],
            'samples.*.plant_id' => ['required', 'uuid', 'distinct'],
            'samples.*.count' => ['required', 'integer', 'min:0', 'max:10000000'],
            'estimated_total' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $unit = LandUnit::query()->where('farm_id', $farm->id)->findOrFail($data['land_unit_id']);
        $count = $counter->countArea($farm, $unit, $data);

        return response()->json(['count' => [
            'id' => $count->id, 'estimated_total' => $count->estimated_total, 'plants_total' => $count->plants_total, 'sample_size' => $count->sample_size,
        ]], 201);
    }

    /** Sample plants for an area count: plants of the area, a spread of them first. */
    public function samplePlants(Request $request, Farm $farm, LandUnit $landUnit): JsonResponse
    {
        Gate::authorize('recordFruit', [Fruit::class, $farm]);
        abort_unless($landUnit->farm_id === $farm->id, 404);
        $size = max(1, min(100, (int) $request->integer('size', 10)));
        $ids = app(LandUnitHierarchy::class)->descendantIds($landUnit);
        $plants = Plant::query()->whereIn('land_unit_id', $ids)->whereNotNull('crop_id')
            ->orderBy('row_no')->orderBy('position_no')->orderBy('tag_code')->get(['id', 'tag_code', 'row_no', 'position_no', 'crop_id']);
        $step = max(1, intdiv($plants->count(), $size));
        $picked = $plants->values()->filter(fn ($p, $i) => $i % $step === 0)->take($size)->values();

        return response()->json([
            'total' => $plants->count(),
            'plants' => $picked->map(fn (Plant $p) => ['id' => $p->id, 'tag_code' => $p->tag_code, 'row_no' => $p->row_no, 'position_no' => $p->position_no])->all(),
        ]);
    }

    /** Fruit facts for a plant: last counts and its sample fruits (map side panel and plant card). */
    public function plant(Farm $farm, Plant $plant): JsonResponse
    {
        Gate::authorize('viewFruit', [Fruit::class, $farm]);
        abort_unless($plant->farm_id === $farm->id, 404);

        return response()->json(self::plantData($farm, $plant));
    }

    /** @return array<string, mixed> */
    public static function plantData(Farm $farm, Plant $plant): array
    {
        $counts = FruitCount::query()->where('plant_id', $plant->id)->orderByDesc('counted_on')->orderByDesc('created_at')->limit(10)->get();
        $stems = PlantStem::query()->where('plant_id', $plant->id)->orderBy('number')->get();
        $fruits = Fruit::query()->where('plant_id', $plant->id)->with(['measurements' => fn ($q) => $q->orderByDesc('measured_on')->orderByDesc('created_at')])
            ->orderByDesc('created_at')->get();

        return [
            'countable' => FruitCounter::countable($plant->crop_id),
            'counts' => $counts->map(fn (FruitCount $c) => [
                'id' => $c->id, 'counted_on' => $c->counted_on->toDateString(), 'stage' => $c->stage->getLabel(),
                'method' => $c->method->getLabel(), 'count' => $c->count,
                'stem' => $c->plant_stem_id ? $stems->firstWhere('id', $c->plant_stem_id)?->label() : null,
            ])->all(),
            // Banana mats: standing stems a count can be for.
            'stems' => $stems->filter(fn (PlantStem $s) => $s->isStanding())->map(fn (PlantStem $s) => ['value' => $s->id, 'label' => $s->label()])->values()->all(),
            'fruits' => $fruits->each(fn (Fruit $f) => $f->setRelation('plant', $plant))->map(fn (Fruit $f) => (new self)->fruitRow($farm, $f))->all(),
            'urls' => [
                'count' => route('farms.plants.fruit-counts.store', ['farm' => $farm, 'plant' => $plant->id]),
                'tag' => route('farms.plants.fruits.store', ['farm' => $farm, 'plant' => $plant->id]),
                'labels' => route('farms.fruit.labels', ['farm' => $farm, 'plant' => $plant->id]),
            ],
        ];
    }

    public function tag(Request $request, Farm $farm, Plant $plant, SampleFruits $fruits): JsonResponse
    {
        Gate::authorize('recordFruit', [Fruit::class, $farm]);
        $data = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:'.SampleFruits::MAX_BATCH],
            'position' => ['nullable', 'string', 'max:255'],
            'set_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $tagged = $fruits->tag($farm, $plant, $data);

        return response()->json([
            'fruits' => array_map(fn (Fruit $f) => ['id' => $f->id, 'tag_code' => $f->tag_code], $tagged),
            'labels_url' => route('farms.fruit.labels', ['farm' => $farm, 'ids' => array_map(fn (Fruit $f) => $f->id, $tagged)]),
        ], 201);
    }

    public function show(Farm $farm, Fruit $fruit): Response
    {
        Gate::authorize('view', $fruit);
        abort_unless($fruit->farm_id === $farm->id, 404);
        $fruit->load(['plant', 'measurements.creator']);

        return Inertia::render('Fruit/Show', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm), 'fruit_url' => route('farms.fruit.index', $farm)],
            'fruit' => $this->fruitRow($farm, $fruit),
            'measurements' => $fruit->measurements->sortByDesc(fn ($m) => $m->measured_on->toDateString().$m->created_at)->values()
                ->map(fn (FruitMeasurement $m) => [
                    'id' => $m->id,
                    'measured_on' => $m->measured_on->toDateString(),
                    'diameter_mm' => $m->diameter_mm !== null ? (float) $m->diameter_mm : null,
                    'length_mm' => $m->length_mm !== null ? (float) $m->length_mm : null,
                    'weight_g' => $m->weight_g !== null ? (float) $m->weight_g : null,
                    'colour' => $m->colour?->getLabel(),
                    'brix' => $m->brix !== null ? (float) $m->brix : null,
                    'defects' => $m->defects,
                    'notes' => $m->notes,
                    'photo_url' => $m->photo_path ? route('farms.fruit-photos.show', ['farm' => $farm, 'measurement' => $m->id]) : null,
                    'by' => $m->creator?->name,
                ])->all(),
            'qrSvg' => app(QrCodes::class)->svg($fruit->tagUrl()),
            'options' => [
                'colours' => collect(FruitColour::options())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
                'statuses' => collect(FruitStatus::options())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            ],
            'can' => ['record' => Gate::allows('recordFruit', [Fruit::class, $farm])],
            'urls' => [
                'measure' => route('farms.fruits.measurements.store', ['farm' => $farm, 'fruit' => $fruit->id]),
                'status' => route('farms.fruits.update', ['farm' => $farm, 'fruit' => $fruit->id]),
                'labels' => route('farms.fruit.labels', ['farm' => $farm, 'ids' => [$fruit->id]]),
            ],
            'limits' => ['photo_mb' => intdiv(self::MAX_PHOTO_KB, 1024), 'photo_side' => ImageUse::FruitPhoto->maxSide()],
        ]);
    }

    public function measure(Request $request, Farm $farm, Fruit $fruit, SampleFruits $fruits): JsonResponse
    {
        Gate::authorize('recordFruit', [Fruit::class, $farm]);
        abort_unless($fruit->farm_id === $farm->id, 404);
        $data = $request->validate([
            'measured_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
            'diameter_mm' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'length_mm' => ['nullable', 'numeric', 'min:0', 'max:2000'],
            'weight_g' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'colour' => ['nullable', Rule::enum(FruitColour::class)],
            'brix' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'defects' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'photo' => ['nullable', ...ImageUploads::rules(self::MAX_PHOTO_KB)],
        ]);
        $measurement = $fruits->measure($fruit, $data, $request->file('photo'));

        return response()->json(['measurement' => ['id' => $measurement->id]], 201);
    }

    public function update(Request $request, Farm $farm, Fruit $fruit, SampleFruits $fruits): JsonResponse
    {
        Gate::authorize('recordFruit', [Fruit::class, $farm]);
        abort_unless($fruit->farm_id === $farm->id, 404);
        $data = $request->validate([
            'status' => ['required', Rule::enum(FruitStatus::class)],
            'status_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$farm->today()->toDateString()],
        ]);
        $fruits->setStatus($fruit, FruitStatus::from($data['status']), $data['status_on'] ?? null);

        return response()->json(['fruit' => $this->fruitRow($farm, $fruit->fresh(['plant', 'measurements']))]);
    }

    public function photo(Farm $farm, FruitMeasurement $measurement, ImageUploads $images): StreamedResponse
    {
        $fruit = Fruit::query()->withoutGlobalScopes()->findOrFail($measurement->fruit_id);
        abort_unless($fruit->farm_id === $farm->id && $measurement->photo_path, 404);
        Gate::authorize('view', $fruit);

        return $images->response((string) config('filesystems.default'), $measurement->photo_path);
    }

    /** A4 sheet of QR labels for sample fruits (chosen ones, or all growing fruits of a plant). */
    public function labels(Request $request, Farm $farm, QrCodes $qr): Response
    {
        Gate::authorize('viewFruit', [Fruit::class, $farm]);
        $data = $request->validate([
            'ids' => ['nullable', 'array', 'max:500'],
            'ids.*' => ['uuid'],
            'plant' => ['nullable', 'uuid'],
        ]);
        $query = Fruit::query()->where('farm_id', $farm->id)->with('plant')
            ->when($data['ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids))
            ->when($data['plant'] ?? null, fn ($q, $plant) => $q->where('plant_id', $plant)->where('status', FruitStatus::Growing))
            ->when(empty($data['ids']) && empty($data['plant']), fn ($q) => $q->where('status', FruitStatus::Growing))
            ->orderBy('plant_id')->orderBy('created_at');

        return Inertia::render('Fruit/Labels', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm), 'fruit_url' => route('farms.fruit.index', $farm)],
            'labels' => $query->limit(500)->get()->map(fn (Fruit $f) => [
                'id' => $f->id,
                'tag_code' => $f->tag_code,
                'plant' => $f->plant?->tag_code,
                'position' => $f->position,
                'svg' => $qr->svg($f->tagUrl()),
            ])->all(),
        ]);
    }

    /** @return array<string, mixed> */
    private function fruitRow(Farm $farm, Fruit $f): array
    {
        $last = $f->relationLoaded('measurements') ? $f->measurements->first() : null;

        return [
            'id' => $f->id,
            'tag_code' => $f->tag_code,
            'plant' => $f->plant ? ['tag_code' => $f->plant->tag_code, 'url' => route('farms.plants.show', ['farm' => $farm, 'plant' => $f->plant_id])] : null,
            'position' => $f->position,
            'set_on' => $f->set_on?->toDateString(),
            'status' => $f->status->value,
            'status_label' => $f->status->getLabel(),
            'status_on' => $f->status_on?->toDateString(),
            'notes' => $f->notes,
            'url' => route('farms.fruits.show', ['farm' => $farm, 'fruit' => $f->id]),
            'last' => $last ? [
                'measured_on' => $last->measured_on->toDateString(),
                'diameter_mm' => $last->diameter_mm !== null ? (float) $last->diameter_mm : null,
                'weight_g' => $last->weight_g !== null ? (float) $last->weight_g : null,
                'brix' => $last->brix !== null ? (float) $last->brix : null,
                'colour' => $last->colour?->getLabel(),
            ] : null,
            'measurements' => $f->relationLoaded('measurements') ? $f->measurements->count() : null,
        ];
    }
}
