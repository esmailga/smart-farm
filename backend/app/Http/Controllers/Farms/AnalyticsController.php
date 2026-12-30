<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Analytics\Models\AnalyticsReport;
use App\Domains\Analytics\Services\AnalyticsAccess;
use App\Domains\Analytics\Services\CostAnalysis;
use App\Domains\Analytics\Services\DiseaseAnalysis;
use App\Domains\Analytics\Services\FarmComparison;
use App\Domains\Analytics\Services\FertilizerEffect;
use App\Domains\Analytics\Services\GrowingConditions;
use App\Domains\Analytics\Services\PeerBenchmarks;
use App\Domains\Analytics\Services\ReportBuilder;
use App\Domains\Analytics\Services\ScheduledReports;
use App\Domains\Analytics\Services\SeasonFacts;
use App\Domains\Analytics\Services\SoilAnalysis;
use App\Domains\Analytics\Services\YieldAnalysis;
use App\Domains\Analytics\Support\ReportTable;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Http\Controllers\Controller;
use App\Http\Presenters\AnalyticsExport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The farm's analytics: one page for each analysis, its PDF and Excel files, and saved reports. */
class AnalyticsController extends Controller
{
    public function __construct(
        private readonly AnalyticsAccess $access,
        private readonly PeerBenchmarks $benchmarks,
    ) {}

    public function show(Request $request, Farm $farm, ?string $tab = null): Response|RedirectResponse
    {
        $user = $this->user($request);
        $tabs = $this->access->tabs($user, $farm);
        abort_if($tabs === [], 403);
        // Without a chosen page, open the first one the farm's plan includes.
        $tab ??= collect($tabs)->first(fn (string $t) => $this->access->included($farm, $t)) ?? $tabs[0];
        abort_unless(in_array($tab, $tabs, true), 403);
        $included = $this->access->included($farm, $tab);

        $errors = [];
        $data = null;
        if ($included) {
            try {
                $data = $this->data($request, $farm, $user, $tab);
            } catch (ValidationException $e) {
                // A choice outside the plan, or a broken link: say why and show the first view again.
                $errors = array_values(array_map(fn (array $m) => $m[0], $e->errors()));
                $data = $this->data(new Request, $farm, $user, $tab);
            }
        }
        $organization = tenant();

        return Inertia::render('Analytics/'.ucfirst($tab), [
            'farm' => ['id' => $farm->id, 'name' => $farm->name, 'map_url' => $this->access->can($user, $farm, Permission::MapView) ? route('farms.map', $farm) : null],
            'tab' => $tab,
            'tabs' => array_map(fn (string $t) => ['key' => $t, 'url' => route('farms.analytics', [$farm, $t]), 'included' => $this->access->included($farm, $t)], $tabs),
            'included' => $included,
            'advanced' => $this->access->advanced($farm),
            'problems' => $errors,
            'data' => $data,
            'urls' => [
                'export' => $included && $this->access->can($user, $farm, Permission::ReportsExport) ? route('farms.analytics.export', [$farm, $tab]) : null,
                'upgrade' => $organization instanceof Organization && $this->access->can($user, $farm, Permission::BillingManage) && $user->canAccessTenant($organization) ? url("/org/{$organization->slug}/billing") : null,
                'costs' => $organization instanceof Organization && $this->access->can($user, $farm, Permission::CostsManage) && app(AccessManager::class)->opensPanel($user, $organization) ? url("/org/{$organization->slug}/farm-costs") : null,
            ],
        ]);
    }

    public function export(Request $request, Farm $farm, string $tab, AnalyticsExport $export): HttpResponse
    {
        $user = $this->user($request);
        abort_unless(in_array($tab, $this->access->tabs($user, $farm), true) && $this->access->included($farm, $tab), 403);
        abort_unless($this->access->can($user, $farm, Permission::ReportsExport), 403);
        $format = $request->validate(['format' => ['required', 'in:pdf,xlsx']])['format'];
        $data = $this->data($request, $farm, $user, $tab);
        $table = match ($tab) {
            'fertilizer' => app(FertilizerEffect::class)->table($data['comparison']),
            'costs' => app(CostAnalysis::class)->table($data),
            'yield' => app(YieldAnalysis::class)->table($data),
            'conditions' => app(GrowingConditions::class)->table($data),
            'soil' => app(SoilAnalysis::class)->table($data),
            'disease' => app(DiseaseAnalysis::class)->table($data),
            'compare' => app(FarmComparison::class)->table($data),
            default => $request->boolean('raw') ? app(ReportBuilder::class)->raw($farm, $user) : $this->report($request, $farm, $user),
        };
        if ($tab !== 'compare' && ! $request->boolean('raw')) {
            $table = $this->benchmarks->appendToTable($table, $data['benchmark'] ?? null);
        }
        $file = AnalyticsExport::filename($table, $format);

        return response($format === 'pdf' ? $export->pdf($table, $farm) : $export->excel($table, $farm), 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"report.{$format}\"; filename*=UTF-8''".rawurlencode($file),
        ]);
    }

    public function store(Request $request, Farm $farm): RedirectResponse
    {
        $user = $this->builder($request, $farm);
        $report = AnalyticsReport::query()->create([...$this->validated($request, $farm, $user), 'farm_id' => $farm->id, 'organization_id' => $farm->organization_id, 'created_by' => $user->id]);

        return redirect()->route('farms.analytics', ['farm' => $farm, 'tab' => 'reports', 'report' => $report->id]);
    }

    public function update(Request $request, Farm $farm, AnalyticsReport $report): RedirectResponse
    {
        $user = $this->builder($request, $farm);
        abort_unless($report->farm_id === $farm->id, 404);
        abort_unless($this->owns($user, $farm, $report), 403);
        $report->update($this->validated($request, $farm, $user, $report));

        return redirect()->route('farms.analytics', ['farm' => $farm, 'tab' => 'reports', 'report' => $report->id]);
    }

    public function destroy(Request $request, Farm $farm, AnalyticsReport $report): RedirectResponse
    {
        $user = $this->builder($request, $farm);
        abort_unless($report->farm_id === $farm->id, 404);
        abort_unless($this->owns($user, $farm, $report), 403);
        $report->delete();

        return redirect()->route('farms.analytics', [$farm, 'reports']);
    }

    /** @return array<string, mixed> */
    private function data(Request $request, Farm $farm, User $user, string $tab): array
    {
        return match ($tab) {
            'fertilizer' => $this->fertilizer($request, $farm),
            'costs' => $this->costs($request, $farm),
            'yield' => $this->yield($request, $farm),
            'conditions' => $this->conditions($request, $farm, $user),
            'soil' => $this->soil($request, $farm),
            'disease' => $this->disease($request, $farm),
            'compare' => $this->compare($request, $farm, $user),
            default => $this->reports($request, $farm, $user),
        };
    }

    /** @return array<string, mixed> */
    private function costs(Request $request, Farm $farm): array
    {
        $data = app(CostAnalysis::class)->for($farm, $request->string('period')->toString() ?: null, $request->string('crop')->toString() ?: null);
        $year = $this->periodYear($farm, $data['period_id'] ?? null);
        $data['benchmark'] = $this->benchmarks->forCosts($farm, $data['crop_id'] ?? null, $year, $data['totals'], $data['categories'], $data['currency']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function yield(Request $request, Farm $farm): array
    {
        $data = app(YieldAnalysis::class)->for($farm, $request->string('crop')->toString() ?: null, $request->string('period')->toString() ?: null);
        $year = $this->periodYear($farm, $data['period_id'] ?? null);
        $data['benchmark'] = $this->benchmarks->forYield($farm, $data['crop_id'] ?? null, $year, $data['per'], $data['mean']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function conditions(Request $request, Farm $farm, User $user): array
    {
        $weather = $this->access->can($user, $farm, Permission::WeatherView);
        $water = $this->access->can($user, $farm, Permission::IrrigationView);
        $imagery = $this->access->can($user, $farm, Permission::ImageryView);
        $data = app(GrowingConditions::class)->for($farm, $request->string('crop')->toString() ?: null, $weather, $water, $imagery);
        $latestSeason = collect($data['seasons'])->last();
        $year = $latestSeason ? (int) substr($latestSeason['from'], 0, 4) : null;
        $data['benchmark'] = $this->benchmarks->forConditions($farm, $data['crop_id'] ?? null, $year, $data['per'], $weather, $water, $imagery);

        return $data;
    }

    /** @return array<string, mixed> */
    private function soil(Request $request, Farm $farm): array
    {
        $data = app(SoilAnalysis::class)->for($farm, $request->string('crop')->toString() ?: null);
        $data['benchmark'] = $this->benchmarks->forSoil($farm, $data['crop_id'] ?? null, $data['measurements']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function compare(Request $request, Farm $farm, User $user): array
    {
        $data = app(FarmComparison::class)->for($farm, $user, $request->string('crop')->toString() ?: null, $request->string('year')->toString() ?: null);
        $year = $data['year'] !== null ? (int) $data['year'] : null;
        $data['benchmark'] = $this->benchmarks->forCompare($farm, $user, $data['crop_id'] ?? null, $year, $data['measures']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function fertilizer(Request $request, Farm $farm): array
    {
        $input = validator($request->query(), [
            'crop' => ['nullable', 'uuid'],
            'items' => ['nullable', 'array', 'max:20'], 'items.*' => ['uuid'],
            'periods' => ['nullable', 'array', 'max:50'], 'periods.*' => ['string', 'max:40'],
            'metric' => ['nullable', Rule::in(FertilizerEffect::METRICS)],
            'level' => ['nullable', Rule::in(FertilizerEffect::LEVELS)],
            'per' => ['nullable', 'in:tree,ha'],
            'controls' => ['nullable', 'array', 'max:200'], 'controls.*' => ['uuid'],
        ])->validate();
        $effect = app(FertilizerEffect::class);
        $crops = app(CropCatalogue::class)->byId($farm->organization_id);
        $options = $effect->options($farm, $input['crop'] ?? null);
        $comparison = $effect->compare($farm, [...$input, 'crop_id' => $input['crop'] ?? null]);
        $year = $this->periodYear($farm, $comparison['periods'][0] ?? null);

        return [
            'limits' => $effect->limits($farm),
            'options' => [...$options, 'crops' => array_map(fn (string $id) => ['id' => $id, 'name' => $crops->get($id)['name'] ?? '—'], $options['crops'])],
            'comparison' => $comparison,
            'unit' => $unit = FertilizerEffect::unit($comparison['metric'], $comparison['per']),
            'sentences' => array_map(fn (array $r) => FertilizerEffect::sentence($r, $unit), $comparison['results']),
            'benchmark' => $this->benchmarks->forFertilizer($farm, $options['crop_id'] ?? null, $year, $comparison['per'] ?? 'ha'),
        ];
    }

    /** @return array<string, mixed> */
    private function disease(Request $request, Farm $farm): array
    {
        $input = validator($request->query(), [
            'conditions' => ['nullable', 'array', 'max:20'], 'conditions.*' => ['string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'distance' => ['nullable', 'integer', Rule::in(DiseaseAnalysis::DISTANCES)],
        ])->validate();
        $today = CarbonImmutable::now($farm->timezone ?: config('app.timezone'))->startOfDay();
        $to = isset($input['to']) ? CarbonImmutable::parse($input['to']) : $today;
        $from = isset($input['from']) ? CarbonImmutable::parse($input['from']) : $to->subDays(181);
        if ($from->diffInDays($to) > 1100) {
            throw ValidationException::withMessages(['from' => __('web.analytics.limit.dates')]);
        }

        $data = app(DiseaseAnalysis::class)->for($farm, $input['conditions'] ?? [], $from, $to, (int) ($input['distance'] ?? 10), $this->access->advanced($farm));
        $data['benchmark'] = $this->benchmarks->forDisease($farm, $data['conditions'], $from, $to);

        return $data;
    }

    /** @return array<string, mixed> */
    private function reports(Request $request, Farm $farm, User $user): array
    {
        $builder = app(ReportBuilder::class);
        $people = app(ScheduledReports::class)->people($farm);
        $saved = AnalyticsReport::query()->where('farm_id', $farm->id)->orderBy('name')->get();
        $open = $saved->firstWhere('id', $request->query('report'));
        $wanted = $open !== null || $request->has('group_by');
        $query = $wanted ? $this->definition($request, $open) : null;
        $table = $wanted ? $this->report($request, $farm, $user, $open) : null;
        $benchmark = $query !== null ? $this->benchmarks->forReport($farm, $user, $query['measures'], $query['filters']) : null;

        return [
            'groups' => array_map(fn (string $g) => ['id' => $g, 'name' => __("web.analytics.groups.{$g}")], ReportBuilder::GROUPS),
            'measures' => array_map(fn (string $m) => ['id' => $m, 'name' => ReportBuilder::label($m)], $builder->offered($user, $farm)),
            'filters' => $builder->filters($farm),
            'people' => $people->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values()->all(),
            'can_send' => $this->access->can($user, $farm, Permission::ReportsExport),
            'saved' => $saved->map(fn (AnalyticsReport $r) => [
                'id' => $r->id, 'name' => $r->name, 'group_by' => $r->group_by, 'measures' => $r->measures, 'filters' => (object) $r->filters,
                'schedule' => $r->schedule, 'recipients' => $r->recipients, 'last_sent_at' => $r->last_sent_at?->toIso8601String(),
                'can_edit' => $this->owns($user, $farm, $r), 'url' => route('farms.analytics', ['farm' => $farm, 'tab' => 'reports', 'report' => $r->id]),
            ])->all(),
            'open_id' => $open?->id,
            'query' => $query,
            'table' => $table === null ? null : ['title' => $table->title, 'columns' => $table->columns, 'rows' => $table->rows, 'notes' => $table->notes],
            'benchmark' => $benchmark,
            'currency' => __('billing.currencies.'.(tenant()?->currency ?? 'YER')),
            'store_url' => route('farms.analytics.reports.store', $farm),
        ];
    }

    private function periodYear(Farm $farm, ?string $periodId): ?int
    {
        if ($periodId === null || $periodId === '') {
            return null;
        }
        $fact = app(SeasonFacts::class)->for($farm)->firstWhere('periodId', $periodId);

        return $fact !== null ? (int) substr($fact->to, 0, 4) : null;
    }

    private function report(Request $request, Farm $farm, User $user, ?AnalyticsReport $open = null): ReportTable
    {
        $open ??= $request->query('report') !== null ? AnalyticsReport::query()->where('farm_id', $farm->id)->whereKey($request->query('report'))->firstOrFail() : null;
        $d = $this->definition($request, $open);

        return app(ReportBuilder::class)->build($farm, $user, $open->name ?? __('web.analytics.tabs.reports'), $d['group_by'], $d['measures'], $d['filters']);
    }

    /** @return array{group_by: string, measures: list<string>, filters: array<string, string|null>} what to show: the choices in the address, else the saved report's */
    private function definition(Request $request, ?AnalyticsReport $open): array
    {
        if (! $request->has('group_by') && $open !== null) {
            return ['group_by' => $open->group_by, 'measures' => $open->measures, 'filters' => $open->filters];
        }

        return $this->choices($request->query());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{group_by: string, measures: list<string>, filters: array<string, string|null>}
     */
    private function choices(array $input): array
    {
        $data = validator($input, [
            'group_by' => ['required', Rule::in(ReportBuilder::GROUPS)],
            'measures' => ['required', 'array', 'min:1'], 'measures.*' => [Rule::in(ReportBuilder::measures())],
            'crop_id' => ['nullable', 'uuid'], 'period_id' => ['nullable', 'string', 'max:40'],
        ], ['measures.required' => __('web.analytics.reports.pick_measures')])->validate();

        return [
            'group_by' => $data['group_by'], 'measures' => array_values(array_unique($data['measures'])),
            'filters' => ['crop_id' => $data['crop_id'] ?? null, 'period_id' => $data['period_id'] ?? null],
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Farm $farm, User $user, ?AnalyticsReport $report = null): array
    {
        $people = app(ScheduledReports::class)->people($farm)->keys()->all();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'schedule' => ['nullable', Rule::in(ReportBuilder::SCHEDULES)],
            'recipients' => ['array', 'max:50', Rule::requiredIf(fn () => $request->filled('schedule'))],
            'recipients.*' => ['uuid', Rule::in($people)],
        ], ['recipients.required' => __('web.analytics.reports.pick_people')]);
        $schedule = $data['schedule'] ?? null;
        if ($schedule !== null && ! $this->access->can($user, $farm, Permission::ReportsExport)) {
            abort_if($report?->schedule !== $schedule, 403);
        }

        return [
            ...$this->choices($request->all()), 'name' => $data['name'], 'schedule' => $schedule,
            'recipients' => $schedule === null ? [] : array_values(array_unique($data['recipients'] ?? [])),
        ];
    }

    /** Whoever made a report changes it; so does anyone who manages the farm. */
    private function owns(User $user, Farm $farm, AnalyticsReport $report): bool
    {
        return $report->created_by === $user->id || $this->access->can($user, $farm, Permission::FarmsManage);
    }

    private function builder(Request $request, Farm $farm): User
    {
        $user = $this->user($request);
        abort_unless(in_array('reports', $this->access->tabs($user, $farm), true) && $this->access->included($farm, 'reports'), 403);

        return $user;
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize('view', $request->route('farm'));

        return $user;
    }
}
