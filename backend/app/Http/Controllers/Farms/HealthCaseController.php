<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\CaseTarget;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\HealthCasePhoto;
use App\Domains\Health\Services\FieldHistory;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Health\Services\HealthReports;
use App\Filament\Org\Resources\HealthCaseResource;
use App\Http\Controllers\Controller;
use App\Http\Presenters\CasePresenter;
use App\Support\Uploads\ImageUploads;
use App\Support\Uploads\ImageUse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Plant health on the phone: report a problem with photos and symptoms, see the farm's
 * cases (workers see their own reports) and follow one case. Doctors and managers work
 * on cases in the panel.
 */
class HealthCaseController extends Controller
{
    public function __construct(
        private readonly CasePresenter $presenter,
        private readonly HealthCases $cases,
    ) {}

    public function index(Request $request, Farm $farm): Response
    {
        Gate::authorize('view', $farm);
        $all = Gate::allows('viewAll', [HealthCase::class, $farm]);
        abort_unless($all || Gate::allows('report', [HealthCase::class, $farm]), 403);

        $closed = $request->boolean('closed');
        $cases = HealthCase::query()->where('farm_id', $farm->id)
            ->when(! $all, fn ($q) => $q->where('opened_by', $request->user()->id))
            ->when($closed, fn ($q) => $q->where('status', CaseStatus::Closed->value), fn ($q) => $q->active())
            ->with(['landUnit', 'diagnoses'])->withCount('plants')
            ->orderByRaw("CASE WHEN priority = 'urgent' THEN 0 ELSE 1 END")->orderByDesc('opened_at')
            ->limit(200)->get();

        return Inertia::render('Cases/Index', [
            'farm' => $this->farm($farm),
            'closed' => $closed,
            'mine_only' => ! $all,
            'cases' => $cases->map(fn (HealthCase $c) => $this->presenter->row($c))->all(),
            'can' => ['report' => Gate::allows('report', [HealthCase::class, $farm])],
            'visit_request' => OnSiteVisitController::propsFor($request->user(), $farm, doctorOnly: true),
        ]);
    }

    /** Cases for the map's health layer (workers who only report see their own). */
    public function map(Request $request, Farm $farm, HealthReports $reports): JsonResponse
    {
        Gate::authorize('view', $farm);
        $all = Gate::allows('viewAll', [HealthCase::class, $farm]);
        abort_unless($all || Gate::allows('report', [HealthCase::class, $farm]), 403);

        return response()->json($reports->mapLayer($farm, $request->boolean('closed'), $all ? null : $request->user()->id));
    }

    /** The report form, for plants chosen on the map or the plant card, or for an area. */
    public function create(Request $request, Farm $farm, CropCatalogue $catalogue): Response
    {
        Gate::authorize('report', [HealthCase::class, $farm]);
        $data = $request->validate([
            'plant_ids' => ['nullable', 'array', 'max:'.HealthCases::MAX_PLANTS],
            'plant_ids.*' => ['uuid'],
            'land_unit_id' => ['nullable', 'uuid'],
        ]);

        $plants = Plant::query()->where('farm_id', $farm->id)->whereIn('id', $data['plant_ids'] ?? [])
            ->orderBy('tag_code')->get(['id', 'tag_code', 'crop_id', 'land_unit_id']);
        $units = LandUnit::query()->where('farm_id', $farm->id)->orderBy('name')->get(['id', 'name', 'type', 'parent_id']);
        $unit = $units->firstWhere('id', $data['land_unit_id'] ?? null);
        $cropId = $plants->pluck('crop_id')->filter()->countBy()->sortDesc()->keys()->first();
        $crop = $cropId ? $catalogue->byId($farm->organization_id)->get($cropId) : null;

        return Inertia::render('Cases/Report', [
            'farm' => $this->farm($farm),
            'plants' => $plants->map(fn (Plant $p) => ['id' => $p->id, 'tag_code' => $p->tag_code])->all(),
            // Banana mats: the reporter may name the stems the problem is on (up to 10 mats).
            'stems' => $plants->count() <= 10 ? PlantStem::query()->whereIn('plant_id', $plants->pluck('id'))->standing()
                ->orderBy('number')->get()
                ->map(fn (PlantStem $s) => ['value' => $s->id, 'label' => $plants->firstWhere('id', $s->plant_id)?->tag_code.' · '.$s->label()])
                ->all() : [],
            'land_unit_id' => $unit?->id,
            'units' => $units->map(fn (LandUnit $u) => ['id' => $u->id, 'name' => $u->name, 'type_label' => $u->type->getLabel()])->all(),
            'crop' => $crop ? ['name' => $crop['name']] : null,
            'symptom_groups' => $this->presenter->symptomGroups($farm->organization_id, $cropId),
            'severities' => collect(CaseSeverity::cases())->map(fn (CaseSeverity $s) => ['value' => $s->value, 'label' => $s->getLabel()])->all(),
            'limits' => ['photos' => HealthCases::MAX_PHOTOS, 'photo_mb' => intdiv(HealthCases::MAX_SENT_KB, 1024), 'photo_side' => ImageUse::CasePhoto->maxSide()],
            'urls' => ['store' => route('farms.cases.store', $farm), 'back' => $plants->count() === 1
                ? route('farms.plants.show', ['farm' => $farm, 'plant' => $plants->first()->id])
                : route('farms.map', $farm)],
        ]);
    }

    public function store(Request $request, Farm $farm): RedirectResponse
    {
        Gate::authorize('report', [HealthCase::class, $farm]);
        $data = $request->validate([
            'target' => ['required', Rule::enum(CaseTarget::class)],
            'plant_ids' => ['required_if:target,plants', 'array', 'max:'.HealthCases::MAX_PLANTS],
            'plant_ids.*' => ['uuid'],
            'land_unit_id' => ['required_if:target,area', 'nullable', 'uuid'],
            'symptom_ids' => ['nullable', 'array', 'max:60'],
            'symptom_ids.*' => ['uuid'],
            'stem_ids' => ['nullable', 'array', 'max:40'],
            'stem_ids.*' => ['uuid'],
            'severity' => ['required', Rule::enum(CaseSeverity::class)],
            'urgent' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
            'photos' => ['nullable', 'array', 'max:'.HealthCases::MAX_PHOTOS],
            'photos.*' => ImageUploads::rules(HealthCases::MAX_SENT_KB),
        ]);
        if (empty($data['symptom_ids']) && empty($data['photos']) && blank($data['description'] ?? null)) {
            return back()->withErrors(['symptom_ids' => __('messages.case_empty')]);
        }

        $case = $this->cases->open($farm, $request->user(), [
            ...$data,
            'priority' => ($data['urgent'] ?? false) ? 'urgent' : 'normal',
        ], $request->file('photos', []));

        return redirect()->route('farms.cases.show', [$farm, $case->id, 'reported' => 1]);
    }

    public function show(Request $request, Farm $farm, HealthCase $case): Response
    {
        abort_unless($case->farm_id === $farm->id, 404);
        Gate::authorize('view', $case);

        return Inertia::render('Cases/Show', [
            'farm' => $this->farm($farm),
            'case' => $this->presenter->full($case),
            'history' => Gate::allows('viewAll', [HealthCase::class, $farm]) ? $this->history($case) : null,
            'panel_url' => $this->panelUrl($request, $farm, $case),
            'list_url' => route('farms.cases.index', $farm),
            'just_reported' => $request->boolean('reported'),
            'visit_request' => OnSiteVisitController::propsFor($request->user(), $farm, $case, doctorOnly: true),
        ]);
    }

    public function photo(Farm $farm, HealthCasePhoto $photo, ImageUploads $images): StreamedResponse
    {
        $case = HealthCase::query()->findOrFail($photo->health_case_id);
        abort_unless($case->farm_id === $farm->id, 404);
        Gate::authorize('view', $case);

        return $images->response($photo->disk, $photo->path);
    }

    /**
     * The field history by category, as on the case page in the panels.
     *
     * @return list<array<string, mixed>>
     */
    private function history(HealthCase $case): array
    {
        $service = app(FieldHistory::class);
        $history = $service->forCase($case);

        return array_map(fn (string $category) => [
            'key' => $category,
            'label' => __("history.categories.{$category}"),
            'empty' => __("history.empty.{$category}"),
            ...$history[$category],
        ], $service->categoriesFor($case, $history));
    }

    /** Doctors and engineers open the case in their own panel, managers in the organization panel. */
    private function panelUrl(Request $request, Farm $farm, HealthCase $case): ?string
    {
        $user = $request->user();
        if ($user->doctorOrganizations()->contains('id', $case->organization_id) && Gate::allows('examine', $case)) {
            return HealthCaseResource::getUrl('view', ['record' => $case, 'tenant' => tenant()], panel: 'doctor');
        }

        if ($user->engineerOrganizations()->contains('id', $case->organization_id) && Gate::allows('viewAll', [HealthCase::class, $farm])
            && app(Entitlements::class)->enabled($farm, FeatureCode::AgriEngineer)) {
            return HealthCaseResource::getUrl('view', ['record' => $case, 'tenant' => tenant()], panel: 'engineer');
        }

        return Gate::allows('update', $case) && app(AccessManager::class)->opensPanel($user, tenant())
            ? HealthCaseResource::getUrl('view', ['record' => $case, 'tenant' => tenant()], panel: 'org')
            : null;
    }

    /** @return array<string, string> */
    private function farm(Farm $farm): array
    {
        return ['id' => $farm->id, 'name' => $farm->name, 'map_url' => route('farms.map', $farm), 'cases_url' => route('farms.cases.index', $farm)];
    }
}
