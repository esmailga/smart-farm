<?php

namespace App\Domains\Health\Services;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Enums\CaseSeverity;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\DiagnosisStatus;
use App\Domains\Health\Models\Diagnosis;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\SprayRestriction;
use App\Domains\Inventory\Models\Harvest;
use App\Support\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Figures for the health reports and the map's health layer: cases by status, severity
 * and condition, how a disease spreads week by week, and safety-interval compliance.
 */
class HealthReports
{
    /** The condition chosen for cases that have no (or only ruled-out) diagnoses. */
    public const UNDIAGNOSED = 'none';

    public function __construct(
        private readonly KnowledgeBase $knowledge,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * The condition a case is counted under: the confirmed diagnosis, else the latest
     * provisional one, else null.
     */
    public function mainCondition(HealthCase $case): ?string
    {
        $diagnoses = $case->diagnoses->where('status', '!=', DiagnosisStatus::RuledOut)->sortByDesc('created_at');
        $confirmed = $diagnoses->first(fn (Diagnosis $d) => $d->status === DiagnosisStatus::Confirmed);

        return ($confirmed ?? $diagnoses->first())?->health_condition_id;
    }

    /** @return Collection<string, string> condition id => name */
    public function conditionNames(string $organizationId, iterable $ids): Collection
    {
        $known = $this->knowledge->conditions($organizationId);

        return collect($ids)->filter(fn ($id) => $id && $id !== self::UNDIAGNOSED)->unique()->mapWithKeys(fn (string $id) => [
            $id => $known->get($id)?->name ?? $this->knowledge->conditionName($id, $organizationId),
        ])->sort();
    }

    /**
     * Cases for the map's health layer: each with its plants (or area), severity colour and
     * main condition. $mineOnly limits to cases the user reported (workers).
     *
     * @return array{conditions: list<array{id: string, name: string}>, cases: list<array<string, mixed>>, severities: list<array{value: string, label: string, color: string}>}
     */
    public function mapLayer(Farm $farm, bool $includeClosed, ?string $mineOnly = null): array
    {
        $cases = HealthCase::query()->where('farm_id', $farm->id)
            ->when(! $includeClosed, fn ($q) => $q->active())
            ->when($includeClosed, fn ($q) => $q->where(fn ($q) => $q->active()
                ->orWhere('closed_at', '>=', now()->subDays(90))))
            ->when($mineOnly, fn ($q) => $q->where('opened_by', $mineOnly))
            ->with('diagnoses')->orderBy('number')->limit(500)->get();

        $plants = DB::table('health_case_plants')->whereIn('health_case_id', $cases->modelKeys())->get()
            ->groupBy('health_case_id');
        $conditions = $cases->mapWithKeys(fn (HealthCase $c) => [$c->id => $this->mainCondition($c)]);
        $names = $this->conditionNames($farm->organization_id, $conditions->values());

        return [
            'conditions' => $names->map(fn (string $name, string $id) => ['id' => $id, 'name' => $name])->values()->all(),
            'severities' => array_map(fn (CaseSeverity $s) => ['value' => $s->value, 'label' => $s->getLabel(), 'color' => $s->hex()], CaseSeverity::cases()),
            'cases' => $cases->map(fn (HealthCase $c) => [
                'id' => $c->id,
                'reference' => $c->reference(),
                'status' => $c->status->value,
                'status_label' => $c->status->getLabel(),
                'closed' => $c->status === CaseStatus::Closed,
                'severity' => $c->severity->value,
                'color' => $c->severity->hex(),
                'condition_id' => $conditions[$c->id] ?? self::UNDIAGNOSED,
                'condition' => isset($conditions[$c->id]) ? $names[$conditions[$c->id]] : null,
                'plant_ids' => $plants->get($c->id, collect())->pluck('plant_id')->all(),
                'land_unit_id' => $c->target->value === 'area' ? $c->land_unit_id : null,
                'url' => route('farms.cases.show', [$c->farm_id, $c->id]),
            ])->values()->all(),
        ];
    }

    /** @param list<string> $farmIds */
    private function casesBetween(array $farmIds, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return HealthCase::query()->whereIn('farm_id', $farmIds)
            ->whereBetween('opened_at', [$from->startOfDay(), $to->endOfDay()])
            ->with('diagnoses')->withCount('plants')->get();
    }

    /**
     * Totals for cases opened in the period.
     *
     * @param  list<string>  $farmIds
     * @return array<string, mixed>
     */
    public function summary(string $organizationId, array $farmIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $cases = $this->casesBetween($farmIds, $from, $to);
        $closed = $cases->filter(fn (HealthCase $c) => $c->closed_at !== null);
        $byCondition = $cases->groupBy(fn (HealthCase $c) => $this->mainCondition($c) ?? self::UNDIAGNOSED);
        $names = $this->conditionNames($organizationId, $byCondition->keys()->reject(fn ($k) => $k === self::UNDIAGNOSED));

        return [
            'total' => $cases->count(),
            'open' => $cases->count() - $closed->count(),
            'plants' => (int) $cases->sum('plants_count'),
            'days_to_close' => $closed->isEmpty() ? null
                : round($closed->avg(fn (HealthCase $c) => $c->opened_at->diffInHours($c->closed_at) / 24), 1),
            'by_status' => collect(CaseStatus::cases())->map(fn (CaseStatus $s) => [
                'label' => $s->getLabel(), 'count' => $cases->where('status', $s)->count(),
            ])->all(),
            'by_severity' => collect(CaseSeverity::cases())->map(fn (CaseSeverity $s) => [
                'label' => $s->getLabel(), 'color' => $s->hex(), 'count' => $cases->where('severity', $s)->count(),
            ])->all(),
            'by_condition' => $byCondition->map(fn (Collection $group, string $id) => [
                'id' => $id,
                'name' => $id === self::UNDIAGNOSED ? __('web.health_reports.undiagnosed') : ($names[$id] ?? '—'),
                'cases' => $group->count(),
                'plants' => (int) $group->sum('plants_count'),
                'open' => $group->whereNull('closed_at')->count(),
            ])->sortByDesc('cases')->values()->all(),
        ];
    }

    /** How many conditions the spread report may follow at a time on this farm (null = any). */
    public function spreadLimit(Farm $farm): ?int
    {
        return $this->entitlements->enabled($farm, FeatureCode::DiseaseSpread)
            ? $this->entitlements->limit($farm, FeatureCode::DiseaseSpreadMaxDiseases)
            : 0;
    }

    /**
     * New cases and newly reported plants per week for the chosen conditions on one farm.
     *
     * @param  list<string>  $conditionIds
     * @return array{weeks: list<string>, series: list<array{id: string, name: string, cases: list<int>, plants: list<int>, total_plants: int}>}
     */
    public function spread(Farm $farm, array $conditionIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $limit = $this->spreadLimit($farm);
        if ($limit !== null && count($conditionIds) > $limit) {
            throw ValidationException::withMessages(['conditions' => $limit === 0
                ? __('messages.disease_spread_unavailable')
                : __('messages.disease_spread_limit', ['count' => $limit])]);
        }

        $weeks = [];
        for ($week = $from->startOfWeek(); $week->lte($to); $week = $week->addWeek()) {
            $weeks[] = $week->toDateString();
        }
        $cases = $this->casesBetween([$farm->id], $from, $to);
        $names = $this->conditionNames($farm->organization_id, $conditionIds);

        $series = [];
        foreach ($conditionIds as $id) {
            $matching = $cases->filter(fn (HealthCase $c) => ($this->mainCondition($c) ?? self::UNDIAGNOSED) === $id);
            $byWeek = $matching->groupBy(fn (HealthCase $c) => $c->opened_at->startOfWeek()->toDateString());
            $series[] = [
                'id' => $id,
                'name' => $id === self::UNDIAGNOSED ? __('web.health_reports.undiagnosed') : ($names[$id] ?? '—'),
                'cases' => array_map(fn (string $w) => $byWeek->get($w, collect())->count(), $weeks),
                'plants' => array_map(fn (string $w) => (int) $byWeek->get($w, collect())->sum('plants_count'), $weeks),
                'total_plants' => (int) $matching->sum('plants_count'),
            ];
        }

        return ['weeks' => $weeks, 'series' => $series];
    }

    /**
     * Safety-interval compliance on the chosen farms: harvests taken inside a pre-harvest
     * interval (owner overrides), intervals running now and treatments recorded late.
     *
     * @param  list<string>  $farmIds
     * @return array<string, mixed>
     */
    public function compliance(array $farmIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $overrides = Harvest::query()->whereIn('farm_id', $farmIds)->whereNotNull('phi_override_reason')
            ->whereBetween('harvested_on', [$from->toDateString(), $to->toDateString()])
            ->with(['farm', 'landUnit'])->orderByDesc('harvested_on')->get();
        $overriders = DB::table('users')->whereIn('id', $overrides->pluck('phi_override_by')->filter())->pluck('name', 'id');

        $late = DB::table('prescription_applications as a')
            ->join('prescriptions as p', 'p.id', '=', 'a.prescription_id')
            ->join('health_cases as c', 'c.id', '=', 'p.health_case_id')
            ->whereIn('c.farm_id', $farmIds)->where('a.status', 'done')
            ->whereBetween('a.applied_at', [$from->startOfDay(), $to->endOfDay()])
            ->selectRaw('count(*) as done, sum(case when a.applied_at::date > a.due_on then 1 else 0 end) as late')
            ->first();

        return [
            'phi_overrides' => $overrides->map(fn (Harvest $h) => [
                'date' => $h->harvested_on->toDateString(),
                'farm' => $h->farm?->name,
                'place' => $h->landUnit?->name,
                'by' => $overriders[$h->phi_override_by] ?? '—',
                'reason' => $h->phi_override_reason,
            ])->all(),
            'harvest_blocks' => SprayRestriction::query()->whereIn('farm_id', $farmIds)
                ->where('harvest_allowed_on', '>', LocalDay::in(tenant()?->timezone)->toDateString())->count(),
            'no_entry' => SprayRestriction::query()->whereIn('farm_id', $farmIds)
                ->where('entry_allowed_at', '>', now())->count(),
            'applications' => (int) ($late->done ?? 0),
            'late_applications' => (int) ($late->late ?? 0),
        ];
    }
}
