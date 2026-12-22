<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\TestInterval;
use App\Domains\Farms\Models\LandUnit;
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
        $intervals = TestInterval::query()->get();
        [$requested, $sampled] = $tests->partition(fn (LabTest $t) => $t->sampled_on === null);

        $overdue = [];
        foreach ($requested as $test) {
            if ($test->due_on !== null && $test->due_on->toDateString() < $this->today($test)) {
                $overdue[] = ['test' => $test, 'reason' => 'request', 'due_on' => CarbonImmutable::parse($test->due_on)];
            }
        }
        foreach ($sampled->unique(fn (LabTest $t) => $this->key($t, $t->land_unit_id)) as $test) {
            $months = $this->months($intervals, $test);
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

    /** @param  Collection<int, TestInterval>  $intervals */
    private function months(Collection $intervals, LabTest $test): ?int
    {
        $kind = $intervals->where('kind', $test->kind);
        $own = $test->crop_id !== null ? $kind->firstWhere('crop_id', $test->crop_id) : null;

        return ($own ?? $kind->firstWhere('crop_id', null))?->months;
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
