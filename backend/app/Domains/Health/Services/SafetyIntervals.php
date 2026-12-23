<?php

namespace App\Domains\Health\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Fertilization\Models\FertilizerApplication;
use App\Domains\Health\Models\SprayRestriction;
use App\Domains\Inventory\Models\InventoryItem;
use App\Support\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pre-harvest (PHI) and re-entry (REI) intervals after a spray.
 *
 * A restriction covers the plants it lists, or a land unit and everything inside it,
 * or (with neither) the whole farm. Harvests are blocked until the PHI ends; the REI
 * is a warning shown on the map, the plant card and tasks.
 */
class SafetyIntervals
{
    /**
     * @param  list<string>  $plantIds
     * @param  list<string>  $productNames
     */
    public function record(Farm $farm, CarbonImmutable|Carbon $appliedAt, ?int $phiDays, ?int $reiHours, array $productNames,
        ?string $landUnitId = null, array $plantIds = [], array $source = []): ?SprayRestriction
    {
        $phiDays = $phiDays ?: null;
        $reiHours = $reiHours ?: null;
        if ($phiDays === null && $reiHours === null) {
            return null;
        }
        $appliedAt = CarbonImmutable::instance($appliedAt);

        $restriction = SprayRestriction::query()->create([
            'organization_id' => $farm->organization_id,
            'farm_id' => $farm->id,
            'land_unit_id' => $landUnitId,
            ...$source,
            'products' => mb_substr(implode(', ', array_unique($productNames)), 0, 255),
            'applied_at' => $appliedAt,
            // The PHI counts whole days from the day of application on the farm.
            'harvest_allowed_on' => $phiDays !== null ? $appliedAt->setTimezone($farm->timezone)->startOfDay()->addDays($phiDays)->toDateString() : null,
            'entry_allowed_at' => $reiHours !== null ? $appliedAt->addHours($reiHours) : null,
        ]);
        foreach (array_chunk(array_values(array_unique($plantIds)), 1000) as $chunk) {
            DB::table('spray_restriction_plants')->insert(array_map(
                fn (string $id) => ['spray_restriction_id' => $restriction->id, 'plant_id' => $id], $chunk,
            ));
        }

        return $restriction;
    }

    /** Fertilizers can carry a PHI / REI too (for example mixes with a pesticide). */
    public function forFertilizer(FertilizerApplication $application): void
    {
        $item = InventoryItem::query()->withoutGlobalScopes()->find($application->item_id);
        if ($item === null || (! $item->phi_days && ! $item->rei_hours)) {
            return;
        }
        $farm = Farm::query()->withoutGlobalScopes()->findOrFail($application->farm_id);
        $appliedAt = LocalDay::moment($application->applied_on->toDateString(), $farm->timezone);
        foreach ($application->areas()->get() as $area) {
            $this->record($farm, $appliedAt, $item->phi_days, $item->rei_hours, [$item->name], $area->land_unit_id,
                source: ['fertilizer_application_id' => $application->id]);
        }
    }

    /**
     * Restrictions that block a harvest of these plants (or this area) on the day.
     *
     * @param  list<string>  $plantIds
     * @return Collection<int, SprayRestriction>
     */
    public function harvestBlocks(Farm $farm, array $plantIds, ?LandUnit $unit, Carbon|CarbonImmutable|string $day): Collection
    {
        $active = SprayRestriction::query()->withoutGlobalScopes()->where('farm_id', $farm->id)
            ->blocksHarvestOn(Carbon::parse($day))->get();

        return $this->matching($farm, $active, $plantIds, $unit)->sortByDesc('harvest_allowed_on')->values();
    }

    /**
     * Re-entry intervals still running for these plants or this area.
     *
     * @param  list<string>  $plantIds
     * @return Collection<int, SprayRestriction>
     */
    public function noEntry(Farm $farm, array $plantIds = [], ?LandUnit $unit = null): Collection
    {
        $active = SprayRestriction::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->noEntryNow()->get();

        return $this->matching($farm, $active, $plantIds, $unit)->sortByDesc('entry_allowed_at')->values();
    }

    /**
     * Every running re-entry interval of the farm, for the map.
     *
     * @return list<array{land_unit_id: string|null, plant_ids: list<string>, until: string, products: string}>
     */
    public function noEntryOnFarm(Farm $farm): array
    {
        $active = SprayRestriction::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->noEntryNow()->get();
        if ($active->isEmpty()) {
            return [];
        }
        $plants = DB::table('spray_restriction_plants')->whereIn('spray_restriction_id', $active->pluck('id'))
            ->get()->groupBy('spray_restriction_id');

        return $active->map(fn (SprayRestriction $r) => [
            'land_unit_id' => $r->land_unit_id,
            'plant_ids' => $plants->get($r->id, collect())->pluck('plant_id')->all(),
            'until' => $r->entry_allowed_at->toIso8601String(),
            'products' => $r->products,
        ])->values()->all();
    }

    /** Short text for a warning: "No entry until 16 Dec 14:00 (Mancozeb)". */
    public function noEntryText(SprayRestriction $restriction, string $timezone): string
    {
        return __('messages.no_entry_until', [
            'time' => $restriction->entry_allowed_at->copy()->setTimezone($timezone)->translatedFormat('j M H:i'),
            'products' => $restriction->products,
        ]);
    }

    /**
     * @param  Collection<int, SprayRestriction>  $restrictions
     * @param  list<string>  $plantIds
     * @return Collection<int, SprayRestriction>
     */
    private function matching(Farm $farm, Collection $restrictions, array $plantIds, ?LandUnit $unit): Collection
    {
        if ($restrictions->isEmpty()) {
            return $restrictions;
        }
        $parents = LandUnit::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->pluck('parent_id', 'id');
        $ancestors = function (?string $id) use ($parents): array {
            $ids = [];
            while ($id !== null && ! in_array($id, $ids, true)) {
                $ids[] = $id;
                $id = $parents[$id] ?? null;
            }

            return $ids;
        };
        $restrictionPlants = DB::table('spray_restriction_plants')->whereIn('spray_restriction_id', $restrictions->pluck('id'))
            ->get()->groupBy('spray_restriction_id')->map(fn ($rows) => $rows->pluck('plant_id')->all());

        // Units the harvest touches (with what contains them) and units inside the harvested area.
        $plantUnits = $plantIds === [] ? collect() : Plant::query()->withoutGlobalScopes()->whereIn('id', $plantIds)->pluck('land_unit_id')->filter()->unique();
        $covering = $plantUnits->flatMap($ancestors)->merge($unit ? $ancestors($unit->id) : [])->unique()->flip();
        $inside = $unit ? collect($parents->keys())->filter(fn (string $id) => in_array($unit->id, $ancestors($id), true))->flip() : collect();
        $wanted = array_flip($plantIds);

        return $restrictions->filter(function (SprayRestriction $r) use ($restrictionPlants, $covering, $inside, $wanted, $unit): bool {
            $listed = $restrictionPlants->get($r->id, []);
            if ($listed !== []) {
                if (array_intersect_key(array_flip($listed), $wanted) !== []) {
                    return true;
                }
                if ($unit !== null) {
                    return Plant::query()->withoutGlobalScopes()->whereIn('id', $listed)->whereIn('land_unit_id', $inside->keys())->exists();
                }

                return false;
            }
            if ($r->land_unit_id === null) {
                return true; // whole farm
            }

            return $covering->has($r->land_unit_id) || $inside->has($r->land_unit_id);
        })->values();
    }
}
