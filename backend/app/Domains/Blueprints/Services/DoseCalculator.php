<?php

namespace App\Domains\Blueprints\Services;

use App\Domains\Blueprints\Enums\DoseBasis;
use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Farms\Support\TreeAge;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Irrigation\Models\IrrigationPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Turns a dose per tree or per hectare into the amount for each section of a client's farm. */
class DoseCalculator
{
    private const SQUARE_METRES_PER_HECTARE = 10000;

    /** Grams and millilitres add up to kilograms and litres on a whole section. */
    private const LARGER_UNITS = ['g' => 'kg', 'ml' => 'l'];

    public function __construct(private readonly LandUnitHierarchy $hierarchy) {}

    /**
     * Sections whose trees or area are not known get no amount: a person has to enter it. A
     * dose for trees of some ages counts only those trees, or their share of the area.
     *
     * @param  list<string|null>  $sections  land unit ids, or null for the whole farm
     * @return list<array{land_unit_id: string|null, quantity: float, unit: string}>
     */
    public function amounts(FertilizationPlan $plan, array $sections, float $quantity, string $unit, DoseBasis $basis, TreeAge $age = new TreeAge): array
    {
        $amounts = [];
        foreach ($sections as $section) {
            $size = $basis === DoseBasis::PerTree
                ? $this->trees($plan, $section, $sections, $age)
                : $this->squareMetres($plan->farm_id, $section) / self::SQUARE_METRES_PER_HECTARE * $this->share($plan, $section, $sections, $age);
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
     * Sections where the crop grows: with trees of it on the map, or with the crop chosen for
     * the section. The whole farm when it has no sections. Empty when the farm has sections
     * but none has this crop, so a person has to choose.
     *
     * @return list<string|null>
     */
    public function defaultSections(string $farmId, string $cropId, ?string $varietyId = null): array
    {
        $sections = $this->plants($farmId, $cropId, $varietyId)->whereNotNull('land_unit_id')->distinct()->pluck('land_unit_id')
            ->concat(LandUnit::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farmId)->where('crop_id', $cropId)
                ->when($varietyId, fn (Builder $q) => $q->where('crop_variety_id', $varietyId))->pluck('id'))
            ->unique()->all();
        if ($sections !== []) {
            return array_values($sections);
        }

        return LandUnit::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('farm_id', $farmId)->exists() ? [] : [null];
    }

    /** Living trees of the plan's crop without a planting date: no line for an age counts them. */
    public function withoutPlantingDate(FertilizationPlan|IrrigationPlan $plan): int
    {
        return $this->plants($plan->farm_id, $plan->crop_id, $plan->crop_variety_id)->whereNull('planted_at')->count();
    }

    /**
     * How much of the section has trees of the age: all of it for any age, else their share of
     * its trees. A section with no trees on the map goes by its own planting date.
     *
     * @param  list<string|null>  $sections
     */
    private function share(FertilizationPlan $plan, ?string $section, array $sections, TreeAge $age): float
    {
        if ($age->isAny()) {
            return 1;
        }
        $all = $this->trees($plan, $section, $sections, new TreeAge);
        if ($all > 0) {
            return $this->trees($plan, $section, $sections, $age) / $all;
        }
        $planted = $section === null ? null : LandUnit::query()->withoutGlobalScopes()->whereKey($section)->where('crop_id', $plan->crop_id)->value('planted_on');

        return $age->includes($planted === null ? null : CarbonImmutable::parse($planted)->toDateString(), Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id)->today()) ? 1 : 0;
    }

    /**
     * Trees of the section and of the areas inside it, except areas that have their own amount.
     *
     * @param  list<string|null>  $sections
     */
    private function trees(FertilizationPlan $plan, ?string $section, array $sections, TreeAge $age): int
    {
        $plants = $this->plants($plan->farm_id, $plan->crop_id, $plan->crop_variety_id);
        if (! $age->isAny()) {
            [$after, $until] = $age->plantedBetween(Farm::query()->withoutGlobalScopes()->findOrFail($plan->farm_id)->today());
            $plants->whereNotNull('planted_at')->when($after, fn (Builder $q) => $q->whereDate('planted_at', '>', $after))
                ->when($until, fn (Builder $q) => $q->whereDate('planted_at', '<=', $until));
        }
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
