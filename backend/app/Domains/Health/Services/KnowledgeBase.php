<?php

namespace App\Domains\Health\Services;

use App\Domains\Health\Models\HealthCondition;
use App\Domains\Health\Models\HealthConditionCrop;
use App\Domains\Health\Models\HealthConditionSymptom;
use App\Domains\Health\Models\Symptom;
use Illuminate\Support\Collection;

/**
 * The health knowledge base as one organization sees it (global items, its own items,
 * and its customised copies in place of the global ones), keyed by root id, plus the
 * symptom checker.
 */
class KnowledgeBase
{
    /** Results the symptom checker returns at most. */
    public const MAX_RESULTS = 8;

    /** A missing symptom with at least this weight is listed as "check for". */
    public const KEY_SYMPTOM_WEIGHT = 4;

    /** @var array<string, mixed> */
    private array $cache = [];

    /**
     * Active symptoms keyed by root id.
     *
     * @return Collection<string, Symptom>
     */
    public function symptoms(?string $organizationId, bool $withInactive = false): Collection
    {
        $key = 'symptoms|'.$organizationId.'|'.(int) $withInactive;

        return $this->cache[$key] ??= Symptom::query()->visibleCatalogue($organizationId)
            ->when(! $withInactive, fn ($q) => $q->where('symptoms.is_active', true))
            ->orderBy('sort')->get()
            ->keyBy(fn (Symptom $s) => $s->rootId());
    }

    /**
     * Symptom names keyed by root id, grouped by plant part for pickers.
     *
     * @return array<string, array<string, string>> part label => [root id => name]
     */
    public function symptomOptionsByPart(?string $organizationId, ?string $cropId = null): array
    {
        $symptoms = $this->symptoms($organizationId);
        if ($cropId !== null) {
            $relevant = $this->linksFor($organizationId, $cropId)->pluck('symptom_id')->unique()->flip();
            // Symptoms of the crop's conditions first; a crop with no conditions shows every symptom.
            if ($relevant->isNotEmpty()) {
                $symptoms = $symptoms->filter(fn (Symptom $s, string $id) => $relevant->has($id));
            }
        }

        $groups = [];
        foreach ($symptoms->sortBy(fn (Symptom $s) => [$s->affected_part->value, $s->sort, $s->name]) as $id => $symptom) {
            $groups[$symptom->affected_part->getLabel()][$id] = $symptom->name;
        }

        return $groups;
    }

    /**
     * Active conditions keyed by root id, optionally only those affecting a crop
     * (conditions without crops apply to every crop).
     *
     * @return Collection<string, HealthCondition>
     */
    public function conditions(?string $organizationId, ?string $cropId = null): Collection
    {
        $key = 'conditions|'.$organizationId;
        /** @var Collection<string, HealthCondition> $all */
        $all = $this->cache[$key] ??= HealthCondition::query()->visibleCatalogue($organizationId)
            ->where('health_conditions.is_active', true)
            ->orderBy('sort')->get()
            ->keyBy(fn (HealthCondition $c) => $c->rootId());

        if ($cropId === null) {
            return $all;
        }

        $crops = HealthConditionCrop::query()->whereIn('health_condition_id', $all->pluck('id'))->get()
            ->groupBy('health_condition_id');

        return $all->filter(function (HealthCondition $c) use ($crops, $cropId): bool {
            $linked = $crops->get($c->id);

            return $linked === null || $linked->contains('crop_id', $cropId);
        });
    }

    /**
     * Likely conditions for the symptoms seen, best first.
     *
     * Each condition scores between 0 and 100 from how much of its weighted symptom
     * picture was seen (recall) and how many of the seen symptoms it explains (precision),
     * combined as their harmonic mean. Missing symptoms with a high weight are listed so
     * the doctor knows what to look for next.
     *
     * @param  list<string>  $symptomIds  root ids
     * @return list<array{condition: HealthCondition, score: int, matched: list<string>, missing: list<string>}>
     */
    public function check(?string $organizationId, ?string $cropId, array $symptomIds): array
    {
        $seen = collect($symptomIds)->filter()->unique()->values();
        if ($seen->isEmpty()) {
            return [];
        }

        $conditions = $this->conditions($organizationId, $cropId);
        $links = HealthConditionSymptom::query()->whereIn('health_condition_id', $conditions->pluck('id'))->get()
            ->groupBy('health_condition_id');
        $symptoms = $this->symptoms($organizationId, withInactive: true);
        $name = fn (string $id) => $symptoms->get($id)?->name ?? '';

        $results = [];
        foreach ($conditions as $condition) {
            $conditionLinks = $links->get($condition->id, collect());
            $total = $conditionLinks->sum('weight');
            $matched = $conditionLinks->filter(fn (HealthConditionSymptom $l) => $seen->contains($l->symptom_id));
            if ($total === 0 || $matched->isEmpty()) {
                continue;
            }

            $recall = $matched->sum('weight') / $total;
            $precision = $matched->count() / $seen->count();
            $score = (int) round(100 * 2 * $recall * $precision / ($recall + $precision));

            $results[] = [
                'condition' => $condition,
                'score' => $score,
                'matched' => $matched->sortByDesc('weight')->map(fn ($l) => $name($l->symptom_id))->values()->all(),
                'missing' => $conditionLinks
                    ->filter(fn (HealthConditionSymptom $l) => $l->weight >= self::KEY_SYMPTOM_WEIGHT && ! $seen->contains($l->symptom_id))
                    ->sortByDesc('weight')->map(fn ($l) => $name($l->symptom_id))->filter()->values()->all(),
            ];
        }

        usort($results, fn ($a, $b) => [$b['score'], $a['condition']->sort] <=> [$a['score'], $b['condition']->sort]);

        return array_slice($results, 0, self::MAX_RESULTS);
    }

    /** Name of a condition by root id, including hidden ones (the organization's copy wins). */
    public function conditionName(string $rootId, ?string $organizationId): string
    {
        $row = HealthCondition::query()->withoutGlobalScopes()->withTrashed()
            ->where(fn ($q) => $q->where('id', $rootId)->orWhere(fn ($q) => $q->where('base_id', $rootId)->where('organization_id', $organizationId)))
            ->orderByRaw('base_id IS NULL')->first();

        return $row?->name ?? '—';
    }

    /** @return Collection<int, HealthConditionSymptom> */
    private function linksFor(?string $organizationId, string $cropId): Collection
    {
        return HealthConditionSymptom::query()
            ->whereIn('health_condition_id', $this->conditions($organizationId, $cropId)->pluck('id'))
            ->get();
    }

    public function flush(): void
    {
        $this->cache = [];
    }
}
