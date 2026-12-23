<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\FieldCheck;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Analysis\Services\SampleRequests;
use App\Domains\Analysis\Services\TestMap;
use App\Domains\Farms\Models\Farm;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Org\Resources\LabTestResource;
use App\Http\Controllers\Controller;
use App\Http\Presenters\MapPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Taking a sample in the field: the steps, the spots on the map, and recording that it was taken. */
class SampleController extends Controller
{
    public function show(Request $request, Farm $farm, LabTest $test, SampleRequests $requests, MapPresenter $map): Response
    {
        abort_unless($test->farm_id === $farm->id, 404);
        Gate::authorize('viewSample', $test);
        $test->load(['landUnit', 'source', 'sampler']);
        $soil = $test->kind === AnalysisKind::Soil;

        return Inertia::render('Samples/Show', [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm)],
            'sample' => [
                'kind' => $test->kind->value,
                'kind_label' => $test->kind->getLabel(),
                'place' => $test->place(),
                'crop' => $test->crop_id ? (CalendarSchema::crops()[$test->crop_id] ?? null) : null,
                'due_on' => $test->due_on?->toDateString(),
                'instructions' => $requests->instructions($test),
                'sampled_on' => $test->sampled_on?->toDateString(),
                'sampled_by' => $test->sampler?->name,
                'depth_from_cm' => $test->depth_from_cm,
                'depth_to_cm' => $test->depth_to_cm,
                'spots' => $test->spots,
                'lab_name' => $test->lab_name,
                'notes' => $test->notes,
                'points' => $test->points ?? [],
            ],
            'area' => $map->geometry($test->kind === AnalysisKind::Water ? $test->source?->geometry : $test->landUnit?->geometry),
            'checks' => $soil ? array_map(fn (FieldCheck $check) => [
                'key' => $check->value, 'label' => $check->getLabel(), 'answer' => $test->field_check[$check->value] ?? null,
                'options' => collect($check->answerOptions())->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all(),
            ], FieldCheck::cases()) : [],
            'map' => [
                'basemap' => config('map.basemap'),
                'default_center' => config('map.default_center'),
                'default_zoom' => config('map.default_zoom'),
            ],
            'today' => now($farm->timezone)->toDateString(),
            'max_points' => LabTests::MAX_POINTS,
            'can_record' => Gate::allows('collect', $test),
            'urls' => [
                'store' => route('farms.samples.store', [$farm, $test->id]),
                'test' => Gate::allows('view', $test) && app(AccessManager::class)->opensPanel($request->user(), tenant()) ? LabTestResource::getUrl('view', ['record' => $test->id, 'tenant' => tenant()], panel: 'org') : null,
            ],
        ]);
    }

    /** The soil and leaf tests layer of the farm's map. */
    public function map(Request $request, Farm $farm, TestMap $layer): JsonResponse
    {
        Gate::authorize('viewFarm', [LabTest::class, $farm]);

        return response()->json($layer->layer($farm, app(AccessManager::class)->opensPanel($request->user(), tenant())));
    }

    public function store(Request $request, Farm $farm, LabTest $test, SampleRequests $requests): RedirectResponse
    {
        abort_unless($test->farm_id === $farm->id, 404);
        Gate::authorize('collect', $test);
        $data = $request->validate([
            'sampled_on' => ['required', 'date_format:Y-m-d'],
            'depth_from_cm' => ['nullable', 'integer', 'min:0', 'max:500'],
            'depth_to_cm' => ['nullable', 'integer', 'min:1', 'max:500'],
            'spots' => ['nullable', 'integer', 'min:1', 'max:500'],
            'lab_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'field_check' => ['nullable', 'array'],
            'field_check.*' => ['nullable', 'string', 'max:32'],
            'points' => ['nullable', 'array', 'max:'.LabTests::MAX_POINTS],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
        ]);
        $requests->record($test, $request->user(), $data);

        return redirect()->route('farms.samples.show', [$farm, $test->id]);
    }
}
