<?php

namespace App\Domains\Health\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Services\LabTests;
use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Calendar\Services\CropCycles;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Fertilization\Models\FertilizerApplicationArea;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\DiagnosisStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Irrigation\Enums\AssetCondition;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Irrigation\Models\IrrigationPlanLine;
use App\Domains\Irrigation\Models\Watering;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Domains\Reference\Models\Unit;
use App\Domains\Tasks\Models\Task;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * What happened around a health case, grouped by category, so the doctor (staff or
 * consultant) sees the field's history without opening each tree: fertilizer, irrigation,
 * soil, water and leaf tests, earlier treatments, tasks, growth stages, stems (crops that grow in mats), harvests and
 * worker notes.
 *
 * The scope is the case's trees and its area. A record counts when it names one of the
 * trees, or covers the area, an area containing it, an area inside it, or the whole farm.
 */
class FieldHistory
{
    public const CATEGORIES = ['fertilizer', 'irrigation', 'tests', 'treatments', 'tasks', 'stages', 'stems', 'harvests', 'notes'];

    /** Entries kept per category; the count still says how many there are. */
    public const LIMIT = 50;

    public const MONTHS = 12;

    public function __construct(private readonly KnowledgeBase $knowledge, private readonly IrrigationSchedule $schedule,
        private readonly PlantStems $stems, private readonly LabTests $labTests, private readonly CropCycles $cycles) {}

    /**
     * @return array<string, array{count: int, entries: list<array<string, mixed>>}>
     */
    public function forCase(HealthCase $case, ?CarbonImmutable $today = null): array
    {
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($case->farm_id);
        $plantIds = DB::table('health_case_plants')->where('health_case_id', $case->id)->pluck('plant_id')->all();
        $below = $case->land_unit_id ? $this->descendants([$case->land_unit_id]) : [];
        // For an area case, the trees in it (and in the areas below it) count as the case's trees.
        $treeIds = $plantIds !== [] ? $plantIds
            : ($below === [] ? [] : DB::table('plants')->whereIn('land_unit_id', $below)->whereNull('deleted_at')->limit(5000)->pluck('id')->all());
        $cropIds = array_filter([$case->crop_id, ...($plantIds === [] ? [] : DB::table('plants')->whereIn('id', $plantIds)->pluck('crop_id')->all())]);

        return $this->collect($this->scope($farm, $plantIds, $treeIds, array_filter([$case->land_unit_id]), $below, $cropIds, $case,
            ($today ?? CarbonImmutable::now($farm->timezone))->subMonthsNoOverflow(self::MONTHS)->startOfDay()), self::CATEGORIES);
    }

    /**
     * The same history for one tree, with no time limit, for the tree card.
     *
     * @param  list<string>  $categories
     * @return array<string, array{count: int, entries: list<array<string, mixed>>}>
     */
    public function forPlant(Plant $plant, array $categories = self::CATEGORIES): array
    {
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($plant->farm_id);

        return $this->collect($this->scope($farm, [$plant->id], [$plant->id], [], [], array_filter([$plant->crop_id]), null, null), $categories, null);
    }

    /**
     * The categories to show for a case: stems only for crops that grow in mats, and tests
     * only for people who may see them.
     *
     * @param  array<string, array{count: int, entries: list<array<string, mixed>>}>  $history
     * @return list<string>
     */
    public function categoriesFor(HealthCase $case, array $history): array
    {
        return array_values(array_filter(self::CATEGORIES, fn (string $category) => match ($category) {
            'tests' => Gate::allows('viewFarm', [LabTest::class, Farm::query()->withoutGlobalScopes()->findOrFail($case->farm_id)]),
            'stems' => $history['stems']['count'] > 0
                || ($case->crop_id !== null && $this->stems->maxStemsOf($case->organization_id, $case->crop_id) !== null),
            default => true,
        }));
    }

    /** @param list<string> $categories */
    private function collect(array $scope, array $categories, ?int $limit = self::LIMIT): array
    {
        $history = [];
        foreach ($categories as $category) {
            /** @var Collection<int, array<string, mixed>> $entries */
            $entries = $this->{$category}($scope)
                ->sortBy([fn ($a, $b) => strcmp($b['date'], $a['date']), fn ($a, $b) => strcmp($b['at'] ?? '', $a['at'] ?? '')])
                ->values();
            $history[$category] = ['count' => $entries->count(), 'entries' => ($limit ? $entries->take($limit) : $entries)->all()];
        }

        return $history;
    }

    /**
     * @param  list<string>  $plantIds  trees the record names
     * @param  list<string>  $treeIds  trees whose notes, stages and harvests count
     * @param  list<string>  $units  areas the case is on (the trees' areas are added)
     * @param  list<string>  $below  areas inside the case's area
     * @param  list<string|null>  $cropIds
     */
    private function scope(Farm $farm, array $plantIds, array $treeIds, array $units, array $below, array $cropIds, ?HealthCase $case, ?CarbonImmutable $since): array
    {
        $plantUnits = $plantIds === [] ? [] : DB::table('plants')->whereIn('id', $plantIds)->whereNotNull('land_unit_id')->distinct()->pluck('land_unit_id')->all();
        $base = array_values(array_unique([...$units, ...$plantUnits]));
        $above = $this->ancestors($base);
        $varieties = $treeIds === [] ? collect() : DB::table('plants')->whereIn('id', $treeIds)->pluck('crop_variety_id')->unique();

        return [
            'farm' => $farm,
            'since' => $since,
            'plantIds' => $plantIds,
            'treeIds' => $treeIds,
            'units' => array_values(array_unique([...$above, ...$below])),
            'cropIds' => array_values(array_unique(array_filter($cropIds))),
            'names' => LandUnit::query()->withoutGlobalScopes()->withTrashed()->where('farm_id', $farm->id)->pluck('name', 'id'),
            'case' => $case,
            // For the irrigation plan: the area (smallest first, then the areas above it) and the trees' variety.
            'path' => $this->commonAncestors($base),
            'varietyId' => $varieties->count() === 1 ? $varieties->first() : null,
            'today' => CarbonImmutable::now($farm->timezone)->startOfDay(),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> the areas (and the areas above them) shared by all of them, smallest first
     */
    private function commonAncestors(array $ids): array
    {
        $sets = array_map(fn (string $id) => $this->schedule->path([$id]), $ids);

        return match (count($sets)) {
            0 => [],
            1 => $sets[0],
            default => array_values(array_intersect(...$sets)),
        };
    }

    /**
     * The fertilizer plans in effect, then the fertilizer given to the area (or an area above
     * or inside it) or the whole farm, for the case's crop.
     */
    private function fertilizer(array $s): Collection
    {
        return $this->fertilizerPlans($s)->concat($this->fertilizerGiven($s));
    }

    /**
     * Active plans for the crop (and the trees' variety, this season) with an amount for the
     * area or the whole farm. Several can apply at once.
     */
    private function fertilizerPlans(array $s): Collection
    {
        if ($s['cropIds'] === []) {
            return collect();
        }
        $season = Season::forFarmOn($s['farm'], $s['today'])?->id;
        $covers = fn (FertilizationPlanAmount $a) => $a->land_unit_id === null || in_array($a->land_unit_id, $s['units'], true);

        return FertilizationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $s['farm']->id)->whereIn('crop_id', $s['cropIds'])->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('crop_variety_id')->when($s['varietyId'], fn ($q, $id) => $q->orWhere('crop_variety_id', $id)))
            ->where(fn ($q) => $q->whereNull('season_id')->when($season, fn ($q) => $q->orWhere('season_id', $season)))
            ->with(['lines.item' => fn ($q) => $q->withoutGlobalScopes(), 'lines.stage', 'lines.amounts'])->orderBy('name')->get()
            ->map(function (FertilizationPlan $plan) use ($covers, $s): ?array {
                $amounts = $plan->lines->flatMap(fn (FertilizationPlanLine $line) => $line->amounts->filter($covers));
                if ($amounts->isEmpty()) {
                    return null;
                }

                return [
                    'date' => '9999-12-31',
                    'at' => null,
                    'kind' => 'plan',
                    'title' => __('history.plan_in_effect', ['name' => $plan->name]),
                    'details' => [
                        __('enums.approval_state.'.$plan->approvalState()),
                        ...$plan->lines->filter(fn (FertilizationPlanLine $line) => $line->amounts->contains($covers))
                            ->map(fn (FertilizationPlanLine $line) => implode(' · ', array_filter([
                                $line->item?->name,
                                $line->method->getLabel(),
                                $line->amounts->filter($covers)->map(fn (FertilizationPlanAmount $a) => $this->number((float) $a->quantity).' '.Unit::symbolOf((string) $a->unit))->implode(' + '),
                                $line->schedule(),
                            ])))->values()->all(),
                    ],
                    'area' => $amounts->contains(fn (FertilizationPlanAmount $a) => $a->land_unit_id === null) ? __('history.whole_farm')
                        : $amounts->map(fn (FertilizationPlanAmount $a) => $s['names'][$a->land_unit_id] ?? null)->filter()->unique()->implode(Locales::listSeparator()),
                    'by' => null,
                    'body' => $plan->notes,
                    'warning' => false,
                ];
            })->filter()->values();
    }

    private function fertilizerGiven(array $s): Collection
    {
        return FertilizerApplicationArea::query()
            ->where(fn ($q) => $q->whereNull('land_unit_id')->when($s['units'] !== [], fn ($q) => $q->orWhereIn('land_unit_id', $s['units'])))
            ->whereHas('application', fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $s['farm']->id)
                ->when($s['since'], fn ($q, $since) => $q->whereDate('applied_on', '>=', $since)))
            ->with(['application' => fn ($q) => $q->withoutGlobalScopes()->with(['item', 'plan', 'creator'])])
            ->get()
            ->filter(fn (FertilizerApplicationArea $a) => ! $a->application->plan || $s['cropIds'] === [] || in_array($a->application->plan->crop_id, $s['cropIds'], true))
            ->map(fn (FertilizerApplicationArea $a) => [
                'date' => $a->application->applied_on->toDateString(),
                'at' => $a->application->created_at?->toIso8601String(),
                'title' => $a->application->item?->name ?? $a->application->plan?->name ?? '—',
                'details' => array_values(array_filter([
                    $a->application->method->getLabel(),
                    (float) $a->quantity > 0 ? $this->number((float) $a->quantity).' '.Unit::symbolOf((string) $a->unit) : null,
                    $a->application->plan ? __('history.plan', ['name' => $a->application->plan->name]) : null,
                ])),
                'area' => $a->land_unit_id ? ($s['names'][$a->land_unit_id] ?? null) : __('history.whole_farm'),
                'by' => $a->application->creator?->name,
                'body' => $a->application->notes,
            ]);
    }

    /**
     * The irrigation plan in effect (with the last watering and whether one is late), the
     * waterings recorded (flagging gaps longer than the plan allows), and the equipment that
     * serves the area.
     */
    private function irrigation(array $s): Collection
    {
        $entries = collect();
        $line = null;
        $cropId = count($s['cropIds']) === 1 ? $s['cropIds'][0] : null;
        if ($cropId) {
            $plan = $this->schedule->planFor($s['farm'], $cropId, $s['varietyId'], $s['path'], $s['today']);
            if ($plan) {
                $planted = $s['treeIds'] === [] ? collect() : DB::table('plants')->whereIn('id', $s['treeIds'])->whereNotNull('planted_at')->pluck('planted_at');
                $line = $this->schedule->lineFor($plan, $s['farm'], $planted->isEmpty() ? $this->cycles->plantedDates($s['farm'], $cropId, $s['varietyId'], $s['units']) : $planted, $s['today'], $s['path'], $s['treeIds']);
                $last = $this->schedule->lastWatering($s['farm'], $s['units'], $s['treeIds'], $s['today'], $line);
                $due = $line ? $this->schedule->due($line, $last, $s['today']) : null;
                $entries->push([
                    'date' => '9999-12-31',
                    'at' => null,
                    'kind' => 'plan',
                    'title' => __('history.plan_in_effect', ['name' => $plan->name]),
                    'details' => array_values(array_filter([
                        $line?->stage?->name,
                        $line?->summary(),
                        $last ? __('history.last_watered', ['date' => $last->watered_on->toDateString()]) : __('history.never_watered'),
                        $due && $due['late_days'] === 0 ? __('history.next_due', ['date' => $due['due']->toDateString()]) : null,
                        $due && $due['late_days'] > 0 ? __('history.late', ['days' => $due['late_days']]) : null,
                    ])),
                    'area' => $plan->landUnit?->name ?? __('history.whole_farm'),
                    'by' => null,
                    'body' => $line?->notes,
                    'warning' => $due !== null && $due['late_days'] > 0,
                ]);
            } else {
                $entries->push(['date' => '9999-12-31', 'at' => null, 'kind' => 'plan', 'title' => __('history.no_plan'), 'details' => [],
                    'area' => null, 'by' => null, 'body' => null, 'warning' => false]);
            }
        }

        $waterings = $this->schedule->waterings($s['farm'], $s['units'], $s['treeIds'])
            ->when($s['since'], fn ($q, $since) => $q->whereDate('watered_on', '>=', $since))
            ->with(['source', 'creator', 'line'])->orderBy('watered_on')->get();
        $previous = null;
        foreach ($waterings as $w) {
            /** @var Watering $w */
            $every = ($w->line instanceof IrrigationPlanLine ? $w->line->every_days : null) ?? $line?->every_days;
            $gap = $previous ? (int) $previous->watered_on->diffInDays($w->watered_on) : null;
            $late = $every && $gap !== null && $gap > $every;
            $entries->push([
                'key' => $w->id,
                'date' => $w->watered_on->toDateString(),
                'at' => $w->created_at?->toIso8601String(),
                'title' => $w->method->getLabel(),
                'details' => array_values(array_filter([
                    $w->hours !== null ? __('history.hours', ['hours' => $this->number((float) $w->hours)]) : null,
                    $w->litres !== null ? __('history.litres', ['litres' => $this->number((float) $w->litres)]) : null,
                    $w->source?->name,
                    $w->plant_count > 0 ? __('history.trees', ['count' => $w->plant_count]) : null,
                    $late ? __('history.gap', ['days' => $gap, 'every' => $every]) : null,
                ])),
                'area' => $w->land_unit_id ? ($s['names'][$w->land_unit_id] ?? null) : ($w->plant_count === 0 ? __('history.whole_farm') : null),
                'by' => $w->creator?->name,
                'body' => $w->notes,
                'warning' => $late,
            ]);
            $previous = $w;
        }

        if ($s['units'] !== []) {
            IrrigationAsset::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $s['farm']->id)
                ->whereHas('landUnits', fn ($q) => $q->withoutGlobalScopes()->whereIn('land_units.id', $s['units']))
                ->with(['landUnits' => fn ($q) => $q->withoutGlobalScopes()])
                ->get()
                ->each(fn (IrrigationAsset $asset) => $entries->push([
                    'date' => '0000-00-00',
                    'at' => null,
                    'kind' => 'equipment',
                    'title' => $asset->name,
                    'details' => array_values(array_filter([$asset->type->getLabel(), $asset->condition->getLabel()])),
                    'area' => $asset->landUnits->whereIn('id', $s['units'])->pluck('name')->implode(Locales::listSeparator()),
                    'by' => null,
                    'body' => null,
                    'warning' => $asset->condition !== AssetCondition::Working,
                ]));
        }

        return $entries;
    }

    /**
     * Soil and leaf tests of the area (or above or inside it) or the whole farm, water tests of
     * the sources that serve it or an unnamed source, and tests asked for from the case. The
     * numbers outside the platform's ranges come first.
     */
    private function tests(array $s): Collection
    {
        return LabTest::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $s['farm']->id)
            ->when($s['since'], fn ($q, $since) => $q->where(fn ($q) => $q->whereNull('sampled_on')->orWhereDate('sampled_on', '>=', $since)))
            ->where(function ($q) use ($s) {
                $q->where(fn ($q) => $q->where('kind', '!=', AnalysisKind::Water)
                    ->where(fn ($q) => $q->whereNull('land_unit_id')->when($s['units'] !== [], fn ($q) => $q->orWhereIn('land_unit_id', $s['units'])))
                    ->where(fn ($q) => $q->where('kind', AnalysisKind::Soil)->when($s['cropIds'] !== [], fn ($q) => $q->orWhereIn('crop_id', $s['cropIds']))))
                    ->orWhere(fn ($q) => $q->where('kind', AnalysisKind::Water)->where(fn ($q) => $q->whereNull('irrigation_asset_id')
                        ->when($s['units'] !== [], fn ($q) => $q->orWhereHas('source.landUnits', fn ($q) => $q->withoutGlobalScopes()->whereIn('land_units.id', $s['units'])))))
                    ->when($s['case'], fn ($q, $case) => $q->orWhere('health_case_id', $case->id));
            })
            ->with(['results', 'landUnit', 'source', 'sampler', 'requester'])->get()
            // A test still to be sampled matters here only when it was asked for from this case.
            ->filter(fn (LabTest $t) => $t->sampled_on !== null || ($s['case'] && $t->health_case_id === $s['case']->id))
            ->map(function (LabTest $t) {
                $readings = collect($this->labTests->readings($t));
                $outside = fn (array $r) => $r['level'] !== null && $r['level'] !== Level::Suitable;

                return [
                    'key' => $t->id,
                    'date' => ($t->sampled_on ?? $t->requested_at ?? $t->created_at)->toDateString(),
                    'at' => $t->created_at?->toIso8601String(),
                    'title' => __('history.test_of', ['kind' => $t->kind->getLabel()]),
                    'details' => [
                        __('enums.lab_test_state.'.$t->state()),
                        ...$readings->sortByDesc($outside)->map(fn (array $r) => trim(implode(' ', array_filter([
                            $r['measurement']->getLabel().':', (string) $r['value'], $r['unit'], $r['level'] ? '('.$r['level']->getLabel().')' : null,
                        ]))))->values()->all(),
                    ],
                    'area' => $t->place(),
                    'by' => $t->sampler?->name ?? $t->requester?->name,
                    'body' => $t->advice,
                    'warning' => $readings->contains($outside),
                ];
            })->values();
    }

    /** Earlier health cases on the same trees or area, with their diagnosis and the treatments given. */
    private function treatments(array $s): Collection
    {
        $cases = HealthCase::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('farm_id', $s['farm']->id)->when($s['case'], fn ($q, $case) => $q->whereKeyNot($case->id))
            ->when($s['since'], fn ($q, $since) => $q->where('opened_at', '>=', $since))
            ->where(function ($q) use ($s) {
                $q->whereRaw('false');
                if ($s['treeIds'] !== []) {
                    $q->orWhereIn('id', DB::table('health_case_plants')->whereIn('plant_id', $s['treeIds'])->select('health_case_id'));
                }
                if ($s['units'] !== []) {
                    $q->orWhereIn('land_unit_id', $s['units']);
                }
            })
            ->with(['diagnoses', 'doctor'])->get();

        $applications = PrescriptionApplication::query()
            ->whereHas('prescription', fn ($q) => $q->withoutGlobalScopes()->whereIn('health_case_id', $cases->pluck('id')))
            ->where('status', ApplicationStatus::Done)
            ->with(['prescription' => fn ($q) => $q->withoutGlobalScopes(), 'items.line', 'recorder'])
            ->get()->groupBy(fn (PrescriptionApplication $a) => $a->prescription->health_case_id);
        $tz = $s['farm']->timezone ?: config('app.timezone');

        return $cases->map(function (HealthCase $case) use ($applications, $s, $tz) {
            $diagnosis = $case->diagnoses->where('status', DiagnosisStatus::Confirmed)->first()
                ?? $case->diagnoses->where('status', DiagnosisStatus::Provisional)->first();
            $given = $applications->get($case->id, collect())->sortBy('applied_at')->map(fn (PrescriptionApplication $a) => [
                'date' => $a->applied_at?->setTimezone($tz)->toDateString(),
                'products' => $a->items->map(fn ($i) => $i->line?->name)->filter()->unique()->implode(Locales::listSeparator()),
            ])->values()->all();

            return [
                'key' => $case->id,
                'date' => $case->opened_at->setTimezone($tz)->toDateString(),
                'at' => $case->opened_at->toIso8601String(),
                'title' => __('resources.health_case.singular').' '.$case->reference().' · '.($diagnosis instanceof Diagnosis
                    ? $this->knowledge->conditionName($diagnosis->health_condition_id, $case->organization_id)
                    : __('fields.not_diagnosed')),
                'details' => array_values(array_filter([$case->status->getLabel(), $case->severity->getLabel(), $case->outcome?->getLabel()])),
                'area' => $case->land_unit_id ? ($s['names'][$case->land_unit_id] ?? null) : null,
                'by' => $case->doctor?->name,
                'body' => $case->closing_note,
                'applications' => $given,
            ];
        });
    }

    /** Tasks in the area (or above or inside it), and tasks of the earlier cases. */
    private function tasks(array $s): Collection
    {
        return Task::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $s['farm']->id)
            ->when($s['since'], fn ($q, $since) => $q->where(fn ($q) => $q->where('due_on', '>=', $since)
                ->orWhere(fn ($q) => $q->whereNull('due_on')->where('created_at', '>=', $since))))
            ->where(function ($q) use ($s) {
                $q->whereRaw('false');
                if ($s['case']) {
                    $q->orWhere('health_case_id', $s['case']->id);
                }
                if ($s['units'] !== []) {
                    $q->orWhereIn('land_unit_id', $s['units']);
                }
            })
            ->with(['assignees.user'])->get()
            ->map(fn (Task $t) => [
                'key' => $t->id,
                'date' => ($t->due_on ?? $t->created_at)->toDateString(),
                'at' => $t->created_at?->toIso8601String(),
                'title' => $t->title,
                'details' => array_values(array_filter([$t->kind->getLabel(), $t->status->getLabel()])),
                'area' => $t->land_unit_id ? ($s['names'][$t->land_unit_id] ?? null) : null,
                'by' => $t->assignees->map(fn ($a) => $a->user?->name)->filter()->implode(Locales::listSeparator()) ?: null,
                'body' => null,
            ]);
    }

    /** Growth stages seen on the trees or the area. */
    private function stages(array $s): Collection
    {
        return StageObservation::query()->withoutGlobalScopes()->where('farm_id', $s['farm']->id)
            ->when($s['since'], fn ($q, $since) => $q->whereDate('observed_on', '>=', $since))
            ->where(function ($q) use ($s) {
                $q->whereRaw('false');
                if ($s['treeIds'] !== []) {
                    $q->orWhereIn('id', DB::table('stage_observation_plants')->whereIn('plant_id', $s['treeIds'])->select('stage_observation_id'));
                }
                if ($s['units'] !== []) {
                    $q->orWhereIn('land_unit_id', $s['units']);
                }
            })
            ->with(['stage', 'creator'])->get()
            ->map(fn (StageObservation $o) => [
                'date' => $o->observed_on->toDateString(),
                'at' => $o->created_at?->toIso8601String(),
                'title' => $o->stage->name,
                'details' => array_values(array_filter([
                    $o->deviation_days === null ? null : ($o->deviation_days === 0 ? __('history.on_time')
                        : ($o->deviation_days < 0 ? __('history.days_ahead', ['days' => -$o->deviation_days]) : __('history.days_behind', ['days' => $o->deviation_days]))),
                    $o->plant_count > 0 ? __('history.trees', ['count' => $o->plant_count]) : null,
                ])),
                'area' => $o->land_unit_id ? ($s['names'][$o->land_unit_id] ?? null) : null,
                'by' => $o->creator?->name,
                'body' => $o->notes,
                'warning' => $o->deviation_days !== null && abs($o->deviation_days) > 0,
            ]);
    }

    /** Crops that grow in mats: stems coming up, bunches, stems cut or lost, and desuckering rounds. */
    private function stems(array $s): Collection
    {
        if ($s['treeIds'] === []) {
            return collect();
        }
        $since = $s['since']?->toDateString();
        $events = $this->stems->events($s['treeIds'])->filter(fn (array $e) => $since === null || $e['date'] >= $since);
        $tags = DB::table('plants')->whereIn('id', $events->pluck('plant_id')->unique())->pluck('tag_code', 'id');
        $entry = fn (array $e, string $title, array $details) => [
            'date' => $e['date'], 'at' => $e['at'], 'title' => $title, 'details' => $details, 'area' => null, 'by' => $e['by'], 'body' => $e['body'],
        ];
        [$rounds, $stems] = $events->partition(fn (array $e) => $e['kind'] === 'desuckering');

        // One round over many mats is recorded on each mat: show it once.
        return $stems->map(fn (array $e) => $entry($e, $e['text'], array_values(array_filter([$tags[$e['plant_id']] ?? null]))))
            ->concat($rounds->groupBy(fn (array $e) => implode('|', [$e['date'], $e['by'], $e['text'], $e['body']]))
                ->map(fn (Collection $same) => $entry($same->first(), $same->first()['text'], $same->count() === 1
                    ? array_values(array_filter([$tags[$same->first()['plant_id']] ?? null]))
                    : [__('history.trees', ['count' => $same->count()])])))
            ->values();
    }

    /** Harvests that named the trees, or harvested the area. */
    private function harvests(array $s): Collection
    {
        return Harvest::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNull('cancelled_at')
            ->where('farm_id', $s['farm']->id)
            ->when($s['since'], fn ($q, $since) => $q->whereDate('harvested_on', '>=', $since))
            ->where(function ($q) use ($s) {
                $q->whereRaw('false');
                if ($s['treeIds'] !== []) {
                    $q->orWhereIn('id', DB::table('harvest_plants')->whereIn('plant_id', $s['treeIds'])->select('harvest_id'));
                }
                if ($s['units'] !== []) {
                    $q->orWhereIn('land_unit_id', $s['units']);
                }
            })
            ->when($s['cropIds'] !== [], fn ($q) => $q->whereIn('crop_id', $s['cropIds']))
            ->with(['lots', 'creator'])->get()
            ->map(fn (Harvest $h) => [
                'date' => $h->harvested_on->toDateString(),
                'at' => $h->created_at?->toIso8601String(),
                'title' => $h->lots->groupBy('unit')->map(fn ($lots, $unit) => $this->number((float) $lots->sum('quantity')).' '.$unit)->implode(' + ') ?: '—',
                'details' => $h->lots->pluck('code')->filter()->values()->all(),
                'area' => $h->land_unit_id ? ($s['names'][$h->land_unit_id] ?? null) : null,
                'by' => $h->creator?->name,
                'body' => $h->notes,
            ]);
    }

    /** Notes workers left on the trees. */
    private function notes(array $s): Collection
    {
        if ($s['treeIds'] === []) {
            return collect();
        }

        return PlantNote::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('plant_id', $s['treeIds'])
            ->when($s['since'], fn ($q, $since) => $q->whereDate('observed_on', '>=', $since))
            ->with(['author', 'plant' => fn ($q) => $q->withoutGlobalScopes()])
            ->withCount('photos')->get()
            ->map(fn (PlantNote $n) => [
                'date' => $n->observed_on->toDateString(),
                'at' => $n->created_at?->toIso8601String(),
                'title' => $n->plant?->tag_code ?? '—',
                'details' => $n->photos_count > 0 ? [__('history.photos', ['count' => $n->photos_count])] : [],
                'area' => null,
                'by' => $n->author?->name,
                'body' => $n->body,
            ]);
    }

    /** @param list<string> $ids  @return list<string> the units and every unit above them */
    private function ancestors(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE up AS (
                SELECT id, parent_id FROM land_units WHERE id = ANY(?::uuid[])
                UNION SELECT u.id, u.parent_id FROM land_units u JOIN up ON u.id = up.parent_id
            ) SELECT id FROM up
            SQL, ['{'.implode(',', $ids).'}']);

        return array_column($rows, 'id');
    }

    /** @param list<string> $ids  @return list<string> the units and every unit inside them */
    private function descendants(array $ids): array
    {
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE down AS (
                SELECT id FROM land_units WHERE id = ANY(?::uuid[])
                UNION SELECT u.id FROM land_units u JOIN down ON u.parent_id = down.id WHERE u.deleted_at IS NULL
            ) SELECT id FROM down
            SQL, ['{'.implode(',', $ids).'}']);

        return array_column($rows, 'id');
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
