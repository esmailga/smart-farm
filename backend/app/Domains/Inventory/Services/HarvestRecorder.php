<?php

namespace App\Domains\Inventory\Services;

use App\Domains\Catalogue\Enums\HarvestPart;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\Season;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Harvest\Services\HarvestPlanner;
use App\Domains\Health\Services\SafetyIntervals;
use App\Domains\Inventory\Enums\ItemType;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\Harvest;
use App\Domains\Inventory\Models\HarvestGrade;
use App\Domains\Inventory\Models\HarvestLot;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Reference\Enums\Dimension;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Logs a harvest from plants or an area. Each lot (a grade and a quantity) goes
 * into a warehouse as harvested-crop stock, and keeps its link back to the
 * harvest and from there to the plants and the area.
 */
class HarvestRecorder
{
    /** Lot codes avoid characters that are easy to misread (0/O, 1/I/L). */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly InventoryLedger $ledger,
        private readonly CropCatalogue $catalogue,
        private readonly LandUnitHierarchy $hierarchy,
        private readonly SafetyIntervals $safety,
        private readonly PlantStems $stems,
    ) {}

    /**
     * @param  array{harvested_on: string, crop_id?: string|null, crop_variety_id?: string|null, land_unit_id?: string|null,
     *     plant_ids?: list<string>, notes?: string|null, phi_override_reason?: string|null, harvest_plan_id?: string|null,
     *     flush_trigger?: string|null, bunch_stems?: bool|null, stems?: list<array{id: string, bunch_weight_kg?: float|string|null}>,
     *     lots: list<array{harvest_grade_id?: string|null, quantity: string|int|float, unit: string, warehouse_id: string,
     *         sold_to?: string|null, sale_price?: string|int|float|null}>}  $data
     */
    public function record(Farm $farm, array $data): Harvest
    {
        $plantIds = array_values(array_unique($data['plant_ids'] ?? []));
        $unit = ! empty($data['land_unit_id']) ? LandUnit::query()->where('farm_id', $farm->id)->findOrFail($data['land_unit_id']) : null;

        if ($plantIds !== []) {
            $found = Plant::query()->where('farm_id', $farm->id)->whereIn('id', $plantIds)->count();
            if ($found !== count($plantIds)) {
                throw ValidationException::withMessages(['plant_ids' => __('messages.harvest_plants_not_found')]);
            }
        } elseif ($unit === null) {
            throw ValidationException::withMessages(['land_unit_id' => __('messages.harvest_needs_source')]);
        }

        [$cropId, $varietyId] = $this->cropFor($farm, $data, $plantIds, $unit);
        $selection = $this->catalogue->resolveSelection($farm->organization_id, $cropId, $varietyId, null, allowHidden: true);

        $grades = HarvestGrade::query()->pluck('id')->all();
        $warehouses = Warehouse::query()->forFarm($farm->id)->where('is_active', true)->get()->keyBy('id');
        foreach ($data['lots'] as $i => $lot) {
            if (! $warehouses->has($lot['warehouse_id'])) {
                throw ValidationException::withMessages(["lots.{$i}.warehouse_id" => __('messages.harvest_warehouse_not_available')]);
            }
            if (! empty($lot['harvest_grade_id']) && ! in_array($lot['harvest_grade_id'], $grades, true)) {
                throw ValidationException::withMessages(["lots.{$i}.harvest_grade_id" => __('messages.harvest_grade_unknown')]);
            }
        }

        $harvestedOn = Carbon::parse($data['harvested_on']);
        $plan = null;
        if (! empty($data['harvest_plan_id'])) {
            $plan = HarvestPlan::query()->where('farm_id', $farm->id)->where('status', HarvestPlanStatus::Planned)->find($data['harvest_plan_id']);
            if ($plan === null) {
                throw ValidationException::withMessages(['harvest_plan_id' => __('messages.harvest_plan_not_open')]);
            }
        }
        // Banana mats: the stems whose bunches were cut, each with an optional bunch weight.
        $stems = match (true) {
            ! empty($data['stems']) => $this->stems->forHarvest($farm, $data['stems'], $plantIds),
            ! empty($data['bunch_stems']) && $plantIds !== [] => $this->stems->bunchStems($farm, $plantIds),
            default => [],
        };
        $override = $this->checkPreHarvestInterval($farm, $plantIds, $unit, $harvestedOn, $data['phi_override_reason'] ?? null);

        return DB::transaction(function () use ($farm, $data, $plantIds, $unit, $selection, $warehouses, $harvestedOn, $override, $plan, $stems): Harvest {
            $landUnitId = $unit?->id ?? $this->commonUnit($plantIds);
            $leaf = Crop::query()->withoutGlobalScopes()->whereKey($selection['crop_id'])->value('harvest_part') === HarvestPart::Leaf;
            $harvest = Harvest::query()->create([
                'farm_id' => $farm->id,
                'land_unit_id' => $landUnitId,
                'season_id' => Season::forFarmOn($farm, $harvestedOn)?->id,
                'harvest_plan_id' => $plan?->id,
                'cut_number' => $leaf ? $this->nextCut($farm, $landUnitId, $selection['crop_id'], $harvestedOn) : null,
                'flush_trigger' => $leaf ? ($data['flush_trigger'] ?? null) : null,
                'crop_id' => $selection['crop_id'],
                'crop_variety_id' => $selection['crop_variety_id'],
                'harvested_on' => $harvestedOn->toDateString(),
                'plant_count' => $plantIds !== [] ? count($plantIds) : $this->plantsIn($unit, $selection['crop_id']),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
                'phi_override_reason' => $override,
                'phi_override_by' => $override !== null ? auth()->id() : null,
            ]);

            foreach (array_chunk($plantIds, 1000) as $chunk) {
                DB::table('harvest_plants')->insert(array_map(fn (string $id) => ['harvest_id' => $harvest->id, 'plant_id' => $id], $chunk));
            }
            if ($stems !== []) {
                $this->stems->harvested($harvest, $stems);
            }

            foreach ($data['lots'] as $i => $lotData) {
                $item = $this->itemFor($farm->organization_id, $selection['crop_id'], $selection['crop_variety_id'], $lotData['harvest_grade_id'] ?? null);
                $warehouse = $warehouses[$lotData['warehouse_id']];

                $lot = HarvestLot::query()->create([
                    'harvest_id' => $harvest->id,
                    'harvest_grade_id' => $lotData['harvest_grade_id'] ?? null,
                    'code' => $this->lotCode($farm->organization_id, $harvestedOn),
                    'quantity' => (string) $lotData['quantity'],
                    'unit' => $lotData['unit'],
                    'quantity_base' => (string) $this->ledger->toBase($item, (string) $lotData['quantity'], $lotData['unit'], $farm->id, "lots.{$i}.quantity"),
                    'warehouse_id' => $warehouse->id,
                    'item_id' => $item->id,
                ]);

                $movement = $this->ledger->record($warehouse, $item, MovementType::Harvest, [
                    'quantity' => $lotData['quantity'],
                    'unit' => $lotData['unit'],
                    'occurred_at' => $harvestedOn->copy()->setTimeFrom(now()),
                    'farm_id' => $farm->id,
                    'reference' => $lot->code,
                    'harvest_lot_id' => $lot->id,
                ], "lots.{$i}.quantity");

                $lot->update(['stock_movement_id' => $movement->id]);

                // Sold straight from the field (qat goes to the trader the same morning).
                if (! empty($lotData['sold_to'])) {
                    $this->ledger->record($warehouse, $item, MovementType::Sale, [
                        'quantity' => $lotData['quantity'],
                        'unit' => $lotData['unit'],
                        'occurred_at' => $harvestedOn->copy()->setTimeFrom(now()),
                        'farm_id' => $farm->id,
                        'counterparty' => mb_substr((string) $lotData['sold_to'], 0, 255),
                        'total_price' => $lotData['sale_price'] ?? null,
                        'reference' => $lot->code,
                        'harvest_lot_id' => $lot->id,
                    ], "lots.{$i}.quantity");
                }
            }

            if ($plan !== null) {
                app(HarvestPlanner::class)->fulfil($plan, $harvest, auth()->user());
            }

            return $harvest->load('lots');
        });
    }

    /**
     * No harvest while a spray's pre-harvest interval runs. Someone allowed to override
     * (the owner) can go ahead with a reason, which is kept on the harvest.
     *
     * @param  list<string>  $plantIds
     */
    private function checkPreHarvestInterval(Farm $farm, array $plantIds, ?LandUnit $unit, Carbon $day, ?string $reason): ?string
    {
        $blocks = $this->safety->harvestBlocks($farm, $plantIds, $unit, $day);
        if ($blocks->isEmpty()) {
            return null;
        }
        $reason = trim((string) $reason);
        $user = auth()->user();
        $canOverride = $user !== null && Gate::forUser($user)->allows('overridePhi', [Harvest::class, $farm]);
        if ($reason !== '' && $canOverride) {
            return mb_substr($reason, 0, 2000);
        }
        $first = $blocks->first();

        throw ValidationException::withMessages(['phi' => __('messages.harvest_blocked_by_phi', [
            'date' => $first->harvest_allowed_on->translatedFormat('j M Y'),
            'products' => $blocks->pluck('products')->unique()->implode(', '),
        ])])->status(422);
    }

    /**
     * The stock item for a crop, variety and grade, created on first use. Named in the
     * organization's language; the name can be changed later in the panel.
     */
    public function itemFor(string $organizationId, string $cropId, ?string $varietyId, ?string $gradeId): InventoryItem
    {
        $existing = InventoryItem::query()->withoutGlobalScopes()
            ->where('organization_id', $organizationId)->where('type', ItemType::HarvestedCrop)->whereNull('deleted_at')
            ->where('crop_id', $cropId)
            ->when($varietyId, fn ($q) => $q->where('crop_variety_id', $varietyId), fn ($q) => $q->whereNull('crop_variety_id'))
            ->when($gradeId, fn ($q) => $q->where('harvest_grade_id', $gradeId), fn ($q) => $q->whereNull('harvest_grade_id'))
            ->first();
        if ($existing) {
            return $existing;
        }

        $locale = Organization::query()->whereKey($organizationId)->value('default_locale') ?: 'ar';
        $crops = $this->withLocale($locale, fn () => $this->catalogue->byId($organizationId));
        $crop = $crops->get($cropId);
        $variety = $varietyId ? collect($crop['varieties'] ?? [])->firstWhere('id', $varietyId) : null;
        $grade = $gradeId ? HarvestGrade::query()->withoutGlobalScopes()->find($gradeId) : null;

        return InventoryItem::query()->create([
            'organization_id' => $organizationId,
            'type' => ItemType::HarvestedCrop,
            'name' => implode(' · ', array_filter([$crop['name'] ?? '', $variety['name'] ?? null, $grade?->name])),
            'dimension' => Dimension::Mass,
            'default_unit' => 'kg',
            'crop_id' => $cropId,
            'crop_variety_id' => $varietyId,
            'harvest_grade_id' => $gradeId,
        ]);
    }

    /**
     * Crop sent by the person, else the one crop the plants share.
     *
     * @param  list<string>  $plantIds
     * @return array{0: string, 1: string|null}
     */
    private function cropFor(Farm $farm, array $data, array $plantIds, ?LandUnit $unit): array
    {
        if (! empty($data['crop_id'])) {
            return [$data['crop_id'], $data['crop_variety_id'] ?? null];
        }

        $query = Plant::query()->where('farm_id', $farm->id)->whereNotNull('crop_id');
        $plantIds !== []
            ? $query->whereIn('id', $plantIds)
            : $query->whereIn('land_unit_id', $this->hierarchy->descendantIds($unit));
        $pairs = $query->distinct()->get(['crop_id', 'crop_variety_id']);

        if ($pairs->isEmpty() && $unit?->crop_id) {
            return [$unit->crop_id, $unit->crop_variety_id];
        }
        if ($pairs->pluck('crop_id')->unique()->count() !== 1) {
            throw ValidationException::withMessages(['crop_id' => __('messages.harvest_choose_crop')]);
        }
        $varieties = $pairs->pluck('crop_variety_id')->unique();

        return [$pairs->first()->crop_id, $varieties->count() === 1 ? $varieties->first() : null];
    }

    /** @param list<string> $plantIds */
    private function commonUnit(array $plantIds): ?string
    {
        $units = Plant::query()->whereIn('id', $plantIds)->distinct()->pluck('land_unit_id');

        return $units->count() === 1 ? $units->first() : null;
    }

    private function plantsIn(?LandUnit $unit, string $cropId): int
    {
        return $unit ? Plant::query()->whereIn('land_unit_id', $this->hierarchy->descendantIds($unit))->where('crop_id', $cropId)->count() : 0;
    }

    /** Leaf crops (qat): which cut of the year this is for the area. */
    private function nextCut(Farm $farm, ?string $landUnitId, string $cropId, Carbon $day): int
    {
        return Harvest::query()->where('farm_id', $farm->id)->whereNull('cancelled_at')->where('crop_id', $cropId)
            ->when($landUnitId, fn ($q) => $q->where('land_unit_id', $landUnitId), fn ($q) => $q->whereNull('land_unit_id'))
            ->whereYear('harvested_on', $day->year)->where('harvested_on', '<=', $day->toDateString())->count() + 1;
    }

    private function lotCode(string $organizationId, Carbon $date): string
    {
        do {
            $suffix = '';
            for ($i = 0; $i < 4; $i++) {
                $suffix .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
            $code = 'L'.$date->format('ymd').'-'.$suffix;
        } while (HarvestLot::query()->withoutGlobalScopes()->where('organization_id', $organizationId)->where('code', $code)->exists());

        return $code;
    }

    private function withLocale(string $locale, callable $callback): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);
        try {
            return $callback();
        } finally {
            app()->setLocale($previous);
        }
    }
}
