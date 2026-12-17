<?php

namespace App\Domains\Health\Services;

use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantNote;
use App\Domains\Fertilization\Models\FertilizerApplicationArea;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\DiagnosisStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Irrigation\Enums\AssetCondition;
use App\Domains\Irrigation\Models\IrrigationAsset;
use App\Domains\Tasks\Models\Task;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What happened around a health case, grouped by category, so the doctor (staff or
 * consultant) sees the field's history without opening each tree: fertilizer, irrigation,
 * earlier treatments, tasks, growth stages, harvests and worker notes.
 *
 * The scope is the case's trees and its area. A record counts when it names one of the
 * trees, or covers the area, an area containing it, an area inside it, or the whole farm.
 */
class FieldHistory
{
    public const CATEGORIES = ['fertilizer', 'irrigation', 'treatments', 'tasks', 'stages', 'harvests', 'notes'];

    /** Entries kept per category; the count still says how many there are. */
    public const LIMIT = 50;

    public const MONTHS = 12;

    public function __construct(private readonly KnowledgeBase $knowledge) {}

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
        $above = $this->ancestors(array_values(array_unique([...$units, ...$plantUnits])));

        return [
            'farm' => $farm,
            'since' => $since,
            'plantIds' => $plantIds,
            'treeIds' => $treeIds,
            'units' => array_values(array_unique([...$above, ...$below])),
            'cropIds' => array_values(array_unique(array_filter($cropIds))),
            'names' => LandUnit::query()->withoutGlobalScopes()->withTrashed()->where('farm_id', $farm->id)->pluck('name', 'id'),
            'case' => $case,
        ];
    }

    /** Fertilizer given to the area (or an area above or inside it) or the whole farm, for the case's crop. */
    private function fertilizer(array $s): Collection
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
                    (float) $a->quantity > 0 ? $this->number((float) $a->quantity).' '.$a->unit : null,
                    $a->application->plan ? __('history.plan', ['name' => $a->application->plan->name]) : null,
                ])),
                'area' => $a->land_unit_id ? ($s['names'][$a->land_unit_id] ?? null) : __('history.whole_farm'),
                'by' => $a->application->creator?->name,
                'body' => $a->application->notes,
            ]);
    }

    /** The irrigation equipment that serves the area: wells, pumps, tanks and lines. */
    private function irrigation(array $s): Collection
    {
        if ($s['units'] === []) {
            return collect();
        }

        return IrrigationAsset::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $s['farm']->id)
            ->whereHas('landUnits', fn ($q) => $q->withoutGlobalScopes()->whereIn('land_units.id', $s['units']))
            ->with(['landUnits' => fn ($q) => $q->withoutGlobalScopes()])
            ->get()
            ->map(fn (IrrigationAsset $asset) => [
                'date' => $asset->updated_at?->toDateString() ?? '',
                'at' => null,
                'kind' => 'equipment',
                'title' => $asset->name,
                'details' => array_values(array_filter([$asset->type->getLabel(), $asset->condition->getLabel()])),
                'area' => $asset->landUnits->whereIn('id', $s['units'])->pluck('name')->implode('، '),
                'by' => null,
                'body' => null,
                'warning' => $asset->condition !== AssetCondition::Working,
            ]);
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
                'products' => $a->items->map(fn ($i) => $i->line?->name)->filter()->unique()->implode('، '),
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
                'by' => $t->assignees->map(fn ($a) => $a->user?->name)->filter()->implode('، ') ?: null,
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
