<?php

namespace App\Domains\Harvest\Services;

use App\Domains\Catalogue\Enums\HarvestPart;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Harvest\Enums\CountMethod;
use App\Domains\Harvest\Enums\FruitStage;
use App\Domains\Harvest\Models\FruitCount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records fruit counts. A count on one plant is kept as it is. A sampled count of an
 * area averages the sample plants and multiplies by every plant of that crop in the
 * area, which gives the area's estimate. Leaf crops (qat) are harvested by cuts, not
 * counted, so they are refused here.
 */
class FruitCounter
{
    public function __construct(private readonly LandUnitHierarchy $hierarchy) {}

    /**
     * @param  array{stage: string, method?: string|null, counted_on: string, count: int, notes?: string|null}  $data
     */
    public function countPlant(Farm $farm, Plant $plant, array $data): FruitCount
    {
        abort_unless($plant->farm_id === $farm->id, 404);
        $this->assertCountable($plant->crop_id, 'count');
        $method = CountMethod::tryFrom((string) ($data['method'] ?? '')) ?? CountMethod::Full;
        if ($method === CountMethod::Sampled) {
            $method = CountMethod::Full;
        }
        $day = Carbon::parse($data['counted_on']);
        // Banana mats: the count can be of one stem's bunch.
        $stemId = $data['plant_stem_id'] ?? null;
        if ($stemId !== null && ! PlantStem::query()->where('plant_id', $plant->id)->whereKey($stemId)->exists()) {
            throw ValidationException::withMessages(['plant_stem_id' => __('messages.stem_not_on_plants')]);
        }

        return FruitCount::query()->create([
            'farm_id' => $farm->id,
            'plant_id' => $plant->id,
            'plant_stem_id' => $stemId,
            'land_unit_id' => $plant->land_unit_id,
            'season_id' => Season::forFarmOn($farm, $day)?->id,
            'crop_id' => $plant->crop_id,
            'crop_variety_id' => $plant->crop_variety_id,
            'stage' => FruitStage::from($data['stage']),
            'method' => $method,
            'counted_on' => $day->toDateString(),
            'count' => (int) $data['count'],
            'estimated_total' => (int) $data['count'],
            'notes' => $data['notes'] ?? null,
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Counts on sample plants of an area, scaled up to all its plants of the same crop.
     * With method "estimated" the person gives the area total directly.
     *
     * @param  array{stage: string, method: string, counted_on: string, crop_id?: string|null,
     *     samples?: list<array{plant_id: string, count: int}>, estimated_total?: int|null, notes?: string|null}  $data
     */
    public function countArea(Farm $farm, LandUnit $unit, array $data): FruitCount
    {
        abort_unless($unit->farm_id === $farm->id, 404);
        $method = CountMethod::from($data['method']);
        $areaIds = $this->hierarchy->descendantIds($unit);
        $day = Carbon::parse($data['counted_on']);

        $samples = collect($data['samples'] ?? [])->keyBy('plant_id');
        $plants = $samples->isEmpty() ? collect() : Plant::query()->where('farm_id', $farm->id)
            ->whereIn('land_unit_id', $areaIds)->whereIn('id', $samples->keys())->get(['id', 'crop_id', 'crop_variety_id']);
        if ($plants->count() !== $samples->count()) {
            throw ValidationException::withMessages(['samples' => __('messages.fruit_samples_not_in_area')]);
        }

        [$cropId, $varietyId] = $this->cropFor($data['crop_id'] ?? null, $plants, $areaIds);
        $this->assertCountable($cropId, 'crop_id');
        $total = Plant::query()->whereIn('land_unit_id', $areaIds)->where('crop_id', $cropId)->count();

        if ($method === CountMethod::Sampled) {
            if ($samples->isEmpty()) {
                throw ValidationException::withMessages(['samples' => __('messages.fruit_samples_needed')]);
            }
            $sum = (int) $samples->sum('count');
            $estimate = (int) round($sum / $samples->count() * max($total, $samples->count()));
        } else {
            if (! isset($data['estimated_total'])) {
                throw ValidationException::withMessages(['estimated_total' => __('messages.fruit_estimate_needed')]);
            }
            $sum = $samples->isEmpty() ? (int) $data['estimated_total'] : (int) $samples->sum('count');
            $estimate = (int) $data['estimated_total'];
        }

        return DB::transaction(function () use ($farm, $unit, $data, $method, $day, $cropId, $varietyId, $samples, $sum, $total, $estimate): FruitCount {
            $count = FruitCount::query()->create([
                'farm_id' => $farm->id,
                'land_unit_id' => $unit->id,
                'season_id' => Season::forFarmOn($farm, $day)?->id,
                'crop_id' => $cropId,
                'crop_variety_id' => $varietyId,
                'stage' => FruitStage::from($data['stage']),
                'method' => $method,
                'counted_on' => $day->toDateString(),
                'count' => $sum,
                'sample_size' => $samples->isEmpty() ? null : $samples->count(),
                'plants_total' => $total,
                'estimated_total' => $estimate,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            DB::table('fruit_count_samples')->insert($samples->map(fn (array $s) => [
                'fruit_count_id' => $count->id, 'plant_id' => $s['plant_id'], 'count' => (int) $s['count'],
            ])->values()->all());

            return $count;
        });
    }

    /**
     * The latest estimate for each area of the farm (direct area counts first, else the
     * sum of single-plant counts in it), for one crop when given.
     *
     * @return Collection<string, array{land_unit_id: string, crop_id: string|null, stage: FruitStage, counted_on: string, estimated_total: int, method: CountMethod}>
     */
    public function latestByArea(Farm $farm, ?string $cropId = null, ?string $from = null, ?string $to = null): Collection
    {
        $counts = FruitCount::query()->where('farm_id', $farm->id)->whereNull('plant_id')->whereNotNull('land_unit_id')
            ->when($cropId, fn ($q) => $q->where('crop_id', $cropId))
            ->when($from, fn ($q) => $q->where('counted_on', '>=', $from))
            ->when($to, fn ($q) => $q->where('counted_on', '<=', $to))
            ->orderByDesc('counted_on')->orderByDesc('created_at')->get();

        return $counts->unique(fn (FruitCount $c) => $c->land_unit_id.'|'.$c->crop_id)
            ->mapWithKeys(fn (FruitCount $c) => [$c->land_unit_id.'|'.$c->crop_id => [
                'land_unit_id' => $c->land_unit_id,
                'crop_id' => $c->crop_id,
                'stage' => $c->stage,
                'counted_on' => $c->counted_on->toDateString(),
                'estimated_total' => $c->estimated_total,
                'method' => $c->method,
            ]]);
    }

    /** Latest estimate of fruit in an area for a crop, if anyone counted. */
    public function estimateFor(LandUnit $unit, string $cropId): ?FruitCount
    {
        $ids = $this->hierarchy->descendantIds($unit);

        $direct = FruitCount::query()->whereNull('plant_id')->whereIn('land_unit_id', $ids)->where('crop_id', $cropId)
            ->orderByDesc('counted_on')->orderByDesc('created_at')->first();
        if ($direct && $direct->land_unit_id === $unit->id) {
            return $direct;
        }

        // Otherwise sum the latest count of each sub-area.
        $latest = FruitCount::query()->whereNull('plant_id')->whereIn('land_unit_id', $ids)->where('crop_id', $cropId)
            ->orderByDesc('counted_on')->orderByDesc('created_at')->get()->unique('land_unit_id');
        if ($latest->isEmpty()) {
            return null;
        }
        $first = $latest->first();

        return new FruitCount([
            'land_unit_id' => $unit->id, 'crop_id' => $cropId, 'stage' => $first->stage, 'method' => CountMethod::Sampled,
            'counted_on' => $latest->min('counted_on'), 'count' => (int) $latest->sum('count'),
            'estimated_total' => (int) $latest->sum('estimated_total'),
        ]);
    }

    /** Whether the crop is counted (every crop except leaf crops such as qat). */
    public static function countable(?string $cropId): bool
    {
        if ($cropId === null) {
            return false;
        }
        $part = Crop::query()->withoutGlobalScopes()->whereKey($cropId)->value('harvest_part');

        return $part !== null && $part !== HarvestPart::Leaf->value && $part !== HarvestPart::Leaf;
    }

    private function assertCountable(?string $cropId, string $field): void
    {
        if ($cropId === null) {
            throw ValidationException::withMessages([$field => __('messages.fruit_needs_crop')]);
        }
        if (! self::countable($cropId)) {
            throw ValidationException::withMessages([$field => __('messages.fruit_leaf_crop')]);
        }
    }

    /**
     * @param  Collection<int, Plant>  $samples
     * @param  list<string>  $areaIds
     * @return array{0: string|null, 1: string|null}
     */
    private function cropFor(?string $cropId, Collection $samples, array $areaIds): array
    {
        if ($cropId) {
            return [$cropId, null];
        }
        $pairs = $samples->isNotEmpty()
            ? $samples->map(fn (Plant $p) => ['crop_id' => $p->crop_id, 'crop_variety_id' => $p->crop_variety_id])
            : Plant::query()->whereIn('land_unit_id', $areaIds)->whereNotNull('crop_id')->distinct()->get(['crop_id', 'crop_variety_id'])->toBase();
        $crops = $pairs->pluck('crop_id')->filter()->unique();
        if ($crops->count() !== 1) {
            throw ValidationException::withMessages(['crop_id' => __('messages.harvest_choose_crop')]);
        }
        $varieties = $pairs->pluck('crop_variety_id')->unique();

        return [$crops->first(), $varieties->count() === 1 ? $varieties->first() : null];
    }
}
