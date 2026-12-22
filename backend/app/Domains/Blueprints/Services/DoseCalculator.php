<?php

namespace App\Domains\Blueprints\Services;

use App\Domains\Blueprints\Enums\DoseBasis;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Fertilization\Models\FertilizationPlan;
use Illuminate\Database\Eloquent\Builder;

/** Turns a dose per tree or per hectare into the amount for each section of a client's farm. */
class DoseCalculator
{
    private const SQUARE_METRES_PER_HECTARE = 10000;

    /** Grams and millilitres add up to kilograms and litres on a whole section. */
    private const LARGER_UNITS = ['g' => 'kg', 'ml' => 'l'];

    public function __construct(private readonly LandUnitHierarchy $hierarchy) {}

    /**
     * Sections whose trees or area are not known get no amount: a person has to enter it.
     *
     * @param  list<string|null>  $sections  land unit ids, or null for the whole farm
     * @return list<array{land_unit_id: string|null, quantity: float, unit: string}>
     */
    public function amounts(FertilizationPlan $plan, array $sections, float $quantity, string $unit, DoseBasis $basis): array
    {
        $amounts = [];
        foreach ($sections as $section) {
            $size = $basis === DoseBasis::PerTree
                ? $this->trees($plan, $section, $sections)
                : $this->squareMetres($plan->farm_id, $section) / self::SQUARE_METRES_PER_HECTARE;
            $total = round($quantity * $size, 6);
            if ($total <= 0) {
                continue;
            }
            $larger = self::LARGER_UNITS[$unit] ?? null;
            $amounts[] = $larger !== null && $total >= 1000
                ? ['land_unit_id' => $section, 'quantity' => round($total / 1000, 3), 'unit' => $larger]
                : ['land_unit_id' => $section, 'quantity' => round($total, 3), 'unit' => $unit];
        }

        return $amounts;
    }

    /**
     * Sections where the crop grows; the whole farm when it has no sections. Empty when the
     * farm has sections but none has trees of this crop, so a person has to choose.
     *
     * @return list<string|null>
     */
    public function defaultSections(string $farmId, string $cropId, ?string $varietyId = null): array
    {
        $sections = $this->plants($farmId, $cropId, $varietyId)->whereNotNull('land_unit_id')->distinct()->pluck('land_unit_id')->all();
        if ($sections !== []) {
            return array_values($sections);
        }

        return LandUnit::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farmId)->exists() ? [] : [null];
    }

    /**
     * Trees of the section and of the areas inside it, except areas that have their own amount.
     *
     * @param  list<string|null>  $sections
     */
    private function trees(FertilizationPlan $plan, ?string $section, array $sections): int
    {
        $plants = $this->plants($plan->farm_id, $plan->crop_id, $plan->crop_variety_id);
        if ($section === null) {
            return $plants->count();
        }
        $unit = LandUnit::query()->withoutGlobalScopes()->find($section);
        $ids = $unit ? $this->hierarchy->descendantIds($unit) : [];
        $inside = LandUnit::query()->withoutGlobalScopes()->whereKey(array_diff(array_intersect($ids, array_filter($sections)), [$section]))->get();
        foreach ($inside as $other) {
            $ids = array_diff($ids, $this->hierarchy->descendantIds($other));
        }

        return $plants->whereIn('land_unit_id', $ids)->count();
    }

    private function squareMetres(string $farmId, ?string $section): float
    {
        return (float) ($section === null
            ? Farm::query()->withoutGlobalScopes()->whereKey($farmId)->value('area_m2')
            : LandUnit::query()->withoutGlobalScopes()->whereKey($section)->value('area_m2'));
    }

    /** @return Builder<Plant> living trees of the crop */
    private function plants(string $farmId, string $cropId, ?string $varietyId): Builder
    {
        return Plant::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farmId)->where('crop_id', $cropId)
            ->when($varietyId, fn (Builder $q) => $q->where('crop_variety_id', $varietyId))
            ->whereNotIn('status', [PlantStatus::Dead, PlantStatus::Removed]);
    }
}
