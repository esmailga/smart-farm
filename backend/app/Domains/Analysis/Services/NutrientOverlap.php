<?php

namespace App\Domains\Analysis\Services;

use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Fertilization\Models\FertilizationPlanAmount;
use App\Domains\Fertilization\Models\FertilizationPlanLine;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionLine;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Irrigation\Services\IrrigationSchedule;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the same nutrient given twice to the same area: once by the doctor's prescription and
 * once by the season's fertilization plan. It only warns; a person decides.
 */
class NutrientOverlap
{
    /** A finished prescription still counts for this many days. */
    public const RECENT_DAYS = 60;

    public function __construct(private readonly IrrigationSchedule $areas) {}

    /**
     * Active fertilization plans that already give what this prescription adds.
     *
     * @return list<string>
     */
    public function forPrescription(Prescription $prescription): array
    {
        $case = HealthCase::query()->withoutGlobalScopes()->find($prescription->health_case_id);
        $lines = $prescription->lines()->with('item')->get();
        if ($case === null || $lines->every(fn (PrescriptionLine $l) => $l->item === null || $l->item->nutrients() === [])) {
            return [];
        }
        $units = $this->caseUnits($case);
        $warnings = [];
        foreach ($this->plans($case->farm_id, $case->crop_id)->get() as $plan) {
            foreach ($plan->lines as $planned) {
                if (! $this->covers($planned, $units)) {
                    continue;
                }
                foreach ($lines as $line) {
                    if ($shared = $this->shared($line->item, $planned->item)) {
                        $warnings[] = __('messages.nutrient_in_plan', ['nutrients' => $shared, 'product' => self::isolate($line->name),
                            'plan' => self::isolate($plan->name), 'fertilizer' => self::isolate((string) $planned->item?->name)]);
                    }
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Prescriptions being applied, or finished lately, that already give what this plan adds.
     *
     * @return list<string>
     */
    public function forPlan(FertilizationPlan $plan): array
    {
        $planned = $plan->lines()->with(['item', 'amounts'])->get();
        if ($planned->every(fn (FertilizationPlanLine $l) => $l->item === null || $l->item->nutrients() === [])) {
            return [];
        }
        $prescriptions = Prescription::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $plan->farm_id)
            ->where(fn (Builder $q) => $q->where('status', PrescriptionStatus::Signed)
                ->orWhere(fn (Builder $q) => $q->where('status', PrescriptionStatus::Completed)
                    ->whereHas('applicationRuns', fn (Builder $q) => $q->where('applied_at', '>=', now()->subDays(self::RECENT_DAYS)))))
            ->with(['lines.item', 'healthCase' => fn ($q) => $q->withoutGlobalScopes()])->orderByDesc('signed_at')->get();
        $warnings = [];
        foreach ($prescriptions as $prescription) {
            $case = $prescription->healthCase;
            if ($case === null || ($case->crop_id !== null && $case->crop_id !== $plan->crop_id)) {
                continue;
            }
            $units = $this->caseUnits($case);
            foreach ($prescription->lines as $line) {
                foreach ($planned as $mine) {
                    if ($this->covers($mine, $units) && $shared = $this->shared($line->item, $mine->item)) {
                        $warnings[] = __('messages.nutrient_in_prescription', ['nutrients' => $shared, 'fertilizer' => self::isolate((string) $mine->item?->name),
                            'product' => self::isolate($line->name), 'date' => $prescription->signed_at?->translatedFormat('j F Y') ?? '']);
                    }
                }
            }
        }

        return array_values(array_unique($warnings));
    }

    /** @return Builder<FertilizationPlan> */
    private function plans(string $farmId, ?string $cropId): Builder
    {
        return FertilizationPlan::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farmId)->where('is_active', true)
            ->when($cropId, fn (Builder $q) => $q->where('crop_id', $cropId))->with(['lines.item', 'lines.amounts'])->orderBy('name');
    }

    /** @return list<string> the case's areas with those above and inside them; empty means the whole farm */
    private function caseUnits(HealthCase $case): array
    {
        $own = $case->land_unit_id !== null ? [$case->land_unit_id]
            : $case->plants()->withoutGlobalScopes()->whereNotNull('plants.land_unit_id')->distinct()->pluck('plants.land_unit_id')->all();

        return array_values(array_unique([...$this->areas->path($own), ...$this->areas->below($own)]));
    }

    /** @param  list<string>  $units */
    private function covers(FertilizationPlanLine $line, array $units): bool
    {
        return $line->amounts->contains(fn (FertilizationPlanAmount $a) => $units === [] || $a->land_unit_id === null || in_array($a->land_unit_id, $units, true));
    }

    /** The nutrients both products add, as text. */
    private function shared(?InventoryItem $one, ?InventoryItem $other): ?string
    {
        $shared = array_intersect($one?->nutrients() ?? [], $other?->nutrients() ?? []);

        return $shared === [] ? null : implode(app()->getLocale() === 'ar' ? '، ' : ', ', array_map(fn (string $column) => __("enums.nutrient.{$column}"), $shared));
    }

    /** Names can be in either language: keep their direction apart from the sentence. */
    private static function isolate(string $name): string
    {
        return "\u{2068}{$name}\u{2069}";
    }
}
