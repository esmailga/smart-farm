<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Enums\Level;
use App\Domains\Analysis\Enums\SuggestionStatus;
use App\Domains\Analysis\Models\LabTest;
use App\Domains\Analysis\Models\LabTestResult;
use App\Domains\Analysis\Models\LabTestSuggestion;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns a reviewed soil or leaf test into suggested fertilizer amounts. The percentages come
 * from the platform's ranges; without one nothing is suggested. A person accepts or leaves
 * each amount, and only the farm's own plan changes, never the blueprint.
 */
class AmountSuggestions
{
    public function __construct(
        private readonly MeasurementRanges $ranges,
        private readonly IrrigationSchedule $areas,
        private readonly Entitlements $entitlements,
    ) {}

    /** Part of the Engineer and Doctor add-ons. */
    public function available(Farm $farm): bool
    {
        return $this->entitlements->enabled($farm, FeatureCode::AgriEngineer) || $this->entitlements->enabled($farm, FeatureCode::AgriDoctor);
    }

    /** Called when the test is reviewed. What was already decided stays. */
    public function refresh(LabTest $test): void
    {
        $this->clear($test);
        $farm = Farm::query()->withoutGlobalScopes()->find($test->farm_id);
        if ($farm === null || $test->kind === AnalysisKind::Water || ! $this->available($farm)) {
            return;
        }
        $changes = $this->changes($test);
        if ($changes === []) {
            return;
        }

        $units = $test->land_unit_id === null ? null : $this->areas->below([$test->land_unit_id]);
        $plans = FertilizationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farm->id)->where('is_active', true)
            ->when($test->crop_id, fn (Builder $q) => $q->where('crop_id', $test->crop_id))->with(['lines.item', 'lines.amounts'])->get();
        foreach ($plans as $plan) {
            foreach ($plan->lines as $line) {
                $reasons = $this->reasons($changes, $line->item);
                if ($reasons === []) {
                    continue;
                }
                // Only amounts for the tested area or areas inside it: a sample says nothing about the rest.
                foreach ($line->amounts as $amount) {
                    if ($units === null || in_array($amount->land_unit_id, $units, true)) {
                        $this->suggest($test, $line, $amount, $reasons);
                    }
                }
            }
        }
    }

    /** Drops what nobody decided yet, for example when the numbers changed after the review. */
    public function clear(LabTest $test): void
    {
        LabTestSuggestion::query()->where('lab_test_id', $test->id)->where('status', SuggestionStatus::Pending)->delete();
    }

    /**
     * @param  array<string, string>  $decisions  suggestion id => accepted | left
     * @return array{accepted: int, left: int, skipped: int}
     */
    public function decide(LabTest $test, User $user, array $decisions): array
    {
        $done = ['accepted' => 0, 'left' => 0, 'skipped' => 0];

        DB::transaction(function () use ($test, $user, $decisions, &$done): void {
            $suggestions = LabTestSuggestion::query()->where('lab_test_id', $test->id)->whereKey(array_keys($decisions))
                ->where('status', SuggestionStatus::Pending)->with('amount')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($decisions as $id => $decision) {
                $suggestion = $suggestions->get($id);
                $status = SuggestionStatus::tryFrom($decision);
                $after = $suggestion?->suggested();
                if ($suggestion === null || $suggestion->amount === null || ! in_array($status, [SuggestionStatus::Accepted, SuggestionStatus::Left], true)
                    || ($status === SuggestionStatus::Accepted && ($after === null || $after <= 0))) {
                    $done['skipped']++;

                    continue;
                }
                $before = $suggestion->amount->quantity;
                if ($status === SuggestionStatus::Accepted) {
                    $suggestion->amount->update(['quantity' => $after]);
                }
                $suggestion->update(['status' => $status, 'quantity_before' => $before, 'unit' => $suggestion->amount->unit,
                    'quantity_after' => $status === SuggestionStatus::Accepted ? $after : null, 'decided_by' => $user->id, 'decided_at' => now()]);
                $done[$status->value]++;
            }
        });

        return $done;
    }

    /** @return Collection<int, LabTestSuggestion> suggestions of the test, except those whose amount was removed before anyone decided */
    public function of(LabTest $test): Collection
    {
        return LabTestSuggestion::query()->where('lab_test_id', $test->id)
            ->where(fn (Builder $q) => $q->where('status', '!=', SuggestionStatus::Pending)->orWhereNotNull('fertilization_plan_amount_id'))
            ->whereHas('line.plan', fn (Builder $q) => $q->withoutGlobalScopes()->whereNull('deleted_at'))
            ->with(['amount.landUnit', 'line.item', 'line.stage', 'line.plan' => fn ($q) => $q->withoutGlobalScopes(), 'decider'])
            ->orderBy('created_at')->orderBy('id')->get();
    }

    /** @return Collection<int, LabTest> tests with suggestions for this plan that nobody decided yet */
    public function waitingFor(FertilizationPlan $plan): Collection
    {
        return LabTest::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $plan->farm_id)
            ->whereIn('id', LabTestSuggestion::query()->select('lab_test_id')->where('status', SuggestionStatus::Pending)
                ->whereNotNull('fertilization_plan_amount_id')->whereIn('fertilization_plan_line_id', $plan->lines()->select('id')))
            ->with(['landUnit', 'source'])->orderByDesc('sampled_on')->get();
    }

    /**
     * Plan lines whose amount still is what someone accepted from a test, with that test.
     *
     * @param  list<string>  $lineIds
     * @return array<string, LabTest> by line id
     */
    public function acceptedIn(array $lineIds): array
    {
        return LabTestSuggestion::query()->whereIn('fertilization_plan_line_id', $lineIds)->where('status', SuggestionStatus::Accepted)
            ->whereNotNull('fertilization_plan_amount_id')->with(['amount', 'test.landUnit', 'test.source'])->orderBy('decided_at')->get()
            ->filter(fn (LabTestSuggestion $s) => (float) $s->amount?->quantity === (float) $s->quantity_after)
            ->mapWithKeys(fn (LabTestSuggestion $s) => [$s->fertilization_plan_line_id => $s->getRelation('test')])->all();
    }

    /**
     * The numbers that are low or high and have a percentage.
     *
     * @return list<array{result: LabTestResult, level: Level, percent: float}>
     */
    private function changes(LabTest $test): array
    {
        $changes = [];
        foreach ($test->results()->get() as $result) {
            $range = $this->ranges->forResult($test, $result);
            $level = $range?->levelOf((float) $result->value);
            $percent = match ($level) {
                Level::Low => (float) $range->raise_percent,
                Level::High => -(float) $range->reduce_percent,
                default => 0.0,
            };
            if ($level !== null && $percent !== 0.0 && $percent !== -0.0) {
                $changes[] = ['result' => $result, 'level' => $level, 'percent' => $percent];
            }
        }

        return $changes;
    }

    /**
     * @param  list<array{result: LabTestResult, level: Level, percent: float}>  $changes
     * @return list<array{measurement: string, level: string, percent: float}>
     */
    private function reasons(array $changes, ?InventoryItem $item): array
    {
        return array_values(array_map(fn (array $c) => ['measurement' => $c['result']->measurement->value, 'level' => $c['level']->value, 'percent' => $c['percent']],
            array_filter($changes, fn (array $c) => $item !== null && $item->contains($c['result']->measurement))));
    }

    /** @param  list<array{measurement: string, level: string, percent: float}>  $reasons */
    private function suggest(LabTest $test, FertilizationPlanLine $line, FertilizationPlanAmount $amount, array $reasons): void
    {
        $sameKind = fn (Builder $q, string $operator) => $q->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('kind', $test->kind)->whereKeyNot($test->id)->whereDate('sampled_on', $operator, $test->sampled_on);
        $others = fn () => LabTestSuggestion::query()->where('fertilization_plan_amount_id', $amount->id);

        $decided = $others()->where('lab_test_id', $test->id)->get();
        if ($decided->contains(fn (LabTestSuggestion $s) => $s->status === SuggestionStatus::Accepted || $s->reasons == $reasons)
            || $others()->whereHas('test', fn (Builder $q) => $sameKind($q, '>'))->exists()) {
            return; // already decided from this test, or a newer test has its say
        }
        $others()->where('status', SuggestionStatus::Pending)->whereHas('test', fn (Builder $q) => $sameKind($q, '<='))->delete();

        // One product can add a nutrient that is low and one that is high: then no amount is suggested.
        $percents = array_column($reasons, 'percent');
        $percent = match (true) {
            min($percents) > 0 => max($percents),
            max($percents) < 0 => min($percents),
            default => null,
        };
        LabTestSuggestion::query()->create(['lab_test_id' => $test->id, 'fertilization_plan_line_id' => $line->id,
            'fertilization_plan_amount_id' => $amount->id, 'reasons' => $reasons, 'percent' => $percent]);
    }
}
