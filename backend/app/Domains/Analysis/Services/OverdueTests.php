<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\TestInterval;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Tests that should have been done by now: requested samples past their date, and places
 * whose last test is older than the platform allows for its kind and crop. A place never
 * tested is not listed, and nothing gets old until the platform sets a number of months.
 */
class OverdueTests
{
    /**
     * @param  list<string>  $farmIds
     * @return list<array{test: LabTest, reason: 'request'|'interval', due_on: CarbonImmutable}> the longest overdue first
     */
    public function on(array $farmIds): array
    {
        if ($farmIds === []) {
            return [];
        }
        $tests = LabTest::query()->whereIn('farm_id', $farmIds)->with(['farm', 'landUnit', 'source'])
            ->orderByDesc('sampled_on')->orderByDesc('created_at')->get();
        $parents = LandUnit::query()->whereIn('farm_id', $farmIds)->pluck('parent_id', 'id')->all();
        $growing = $this->growing($farmIds, $parents);
        $intervals = TestInterval::query()->get();
        [$requested, $sampled] = $tests->partition(fn (LabTest $t) => $t->sampled_on === null);

        $overdue = [];
        foreach ($requested as $test) {
            if ($test->due_on !== null && $test->due_on->toDateString() < $this->today($test)) {
                $overdue[] = ['test' => $test, 'reason' => 'request', 'due_on' => CarbonImmutable::parse($test->due_on)];
            }
        }
        foreach ($sampled->unique(fn (LabTest $t) => $this->key($t, $t->land_unit_id)) as $test) {
            $months = $this->months($intervals, $test, $growing);
            if ($months === null || $this->placeRemoved($test)) {
                continue;
            }
            $due = CarbonImmutable::parse($test->sampled_on)->addMonthsNoOverflow($months);
            if ($due->toDateString() < $this->today($test) && ! $this->covered($test, $sampled, $requested, $parents)) {
                $overdue[] = ['test' => $test, 'reason' => 'interval', 'due_on' => $due];
            }
        }
        usort($overdue, fn (array $a, array $b) => $a['due_on'] <=> $b['due_on']);

        return $overdue;
    }

    /**
     * Counted for what grows in the place now, else for the crop written on the test. Leaves
     * of a crop that made way for another need no new test. The shortest time wins when
     * several crops grow there.
     *
     * @param  Collection<int, TestInterval>  $intervals
     * @param  array<string, list<string>>  $growing
     */
    private function months(Collection $intervals, LabTest $test, array $growing): ?int
    {
        $now = $test->kind === AnalysisKind::Water ? [] : ($growing[$test->land_unit_id ?? $test->farm_id] ?? []);
        if ($test->kind === AnalysisKind::Leaf) {
            if ($now !== [] && ! in_array($test->crop_id, $now, true)) {
                return null;
            }
            $now = [$test->crop_id];
        }
        $kind = $intervals->where('kind', $test->kind);
        $every = $kind->firstWhere('crop_id', null)?->months;

        return collect($now ?: [$test->crop_id])
            ->map(fn (?string $crop) => ($crop !== null ? $kind->firstWhere('crop_id', $crop)?->months : null) ?? $every)->filter()->min();
    }

    /**
     * Crops growing in each area and farm: the trees on the map and the crops sown on sections.
     * An area with neither takes the crop sown on the closest area above it.
     *
     * @param  list<string>  $farmIds
     * @param  array<string, string|null>  $parents
     * @return array<string, list<string>> by area or farm id
     */
    private function growing(array $farmIds, array $parents): array
    {
        $sown = LandUnit::query()->whereIn('farm_id', $farmIds)->whereNotNull('crop_id')->get(['id', 'farm_id', 'crop_id']);
        $plants = Plant::query()->toBase()->whereIn('farm_id', $farmIds)->whereNotNull('crop_id')
            ->whereNotIn('status', [PlantStatus::Dead->value, PlantStatus::Removed->value])->distinct()->get(['land_unit_id', 'farm_id', 'crop_id']);
        $growing = [];
        foreach ([...$sown->map(fn (LandUnit $u) => [$u->id, $u->farm_id, $u->crop_id]), ...$plants->map(fn (object $p) => [$p->land_unit_id, $p->farm_id, $p->crop_id])] as [$unit, $farm, $crop]) {
            $growing[$farm][$crop] = $crop;
            for ($at = $unit, $steps = 0; $at !== null && $steps < 20; $at = $parents[$at] ?? null, $steps++) {
                $growing[$at][$crop] = $crop;
            }
        }
        $own = $sown->pluck('crop_id', 'id');
        foreach (array_keys($parents) as $unit) {
            for ($at = $unit, $steps = 0; ! isset($growing[$unit]) && $at !== null && $steps < 20; $at = $parents[$at] ?? null, $steps++) {
                if (isset($own[$at])) {
                    $growing[$unit] = [$own[$at]];
                }
            }
        }

        return array_map(array_values(...), $growing);
    }

    /**
     * Whether the place needs no reminder: a newer test of an area around it or of the whole
     * farm counts for it too, and so does a request that is still open.
     *
     * @param  Collection<int, LabTest>  $sampled
     * @param  Collection<int, LabTest>  $requested
     * @param  array<string, string|null>  $parents
     */
    private function covered(LabTest $test, Collection $sampled, Collection $requested, array $parents): bool
    {
        $keys = [$this->key($test, null) => true];
        for ($at = $test->land_unit_id, $steps = 0; $at !== null && $steps < 20; $at = $parents[$at] ?? null, $steps++) {
            $keys[$this->key($test, $at)] = true;
        }

        return $requested->contains(fn (LabTest $t) => isset($keys[$this->key($t, $t->land_unit_id)]))
            || $sampled->contains(fn (LabTest $t) => $t->sampled_on > $test->sampled_on && isset($keys[$this->key($t, $t->land_unit_id)]));
    }

    /** Tests with the same key renew each other. Leaves of different crops don't. */
    private function key(LabTest $test, ?string $unitId): string
    {
        return implode('|', [$test->farm_id, $test->kind->value, ...match ($test->kind) {
            AnalysisKind::Soil => [$unitId],
            AnalysisKind::Water => [$test->irrigation_asset_id],
            AnalysisKind::Leaf => [$unitId, $test->crop_id],
        }]);
    }

    private function placeRemoved(LabTest $test): bool
    {
        return $test->landUnit?->trashed() || $test->source?->trashed();
    }

    private function today(LabTest $test): string
    {
        return now($test->farm->timezone)->toDateString();
    }
}
