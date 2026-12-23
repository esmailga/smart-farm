<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Enums\CostCategory;
use App\Domains\Farms\Models\Farm;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Everything a farm spent: what people entered, and what other records already hold
 * (fertilizer, sprays and supplies at their stock cost, services and repairs of machines).
 */
class FarmCosts
{
    /** Stock taken out for general use, by the kind of item. */
    private const SUPPLIES = [
        'fuel' => CostCategory::Fuel, 'packing_material' => CostCategory::Packing, 'seed_seedling' => CostCategory::Seeds,
    ];

    /**
     * @return list<array{category: string, amount: float, from: string, to: string, land_unit_id: string|null, crop_id: string|null}>
     */
    public function entries(Farm $farm): array
    {
        $entries = [];
        $add = function (string $category, mixed $amount, string $from, ?string $to = null, ?string $unit = null, ?string $crop = null) use (&$entries): void {
            if ((float) $amount !== 0.0) {
                $from = substr($from, 0, 10);
                $entries[] = [
                    'category' => $category, 'amount' => (float) $amount, 'from' => $from, 'to' => $to !== null ? substr($to, 0, 10) : $from,
                    'land_unit_id' => $unit, 'crop_id' => $crop,
                ];
            }
        };

        foreach (DB::table('farm_costs')->where('farm_id', $farm->id)->whereNull('deleted_at')->get() as $c) {
            $add($c->category, $c->amount, $c->spent_on, $c->covers_until, $c->land_unit_id);
        }

        $fertilizers = DB::table('fertilizer_application_areas as a')->join('fertilizer_applications as f', 'f.id', '=', 'a.fertilizer_application_id')
            ->join('stock_movements as m', 'm.id', '=', 'a.stock_movement_id')
            ->leftJoin('fertilization_plans as p', 'p.id', '=', 'f.fertilization_plan_id')
            ->where('f.farm_id', $farm->id)->whereNull('f.deleted_at')->get(['f.applied_on', 'a.land_unit_id', 'm.total_cost', 'p.crop_id']);
        foreach ($fertilizers as $f) {
            $add(CostCategory::Fertilizer->value, $f->total_cost, $f->applied_on, null, $f->land_unit_id, $f->crop_id);
        }

        foreach ($this->treatments($farm) as $t) {
            $add(CostCategory::Treatment->value, (float) $t->total_cost * (float) $t->part, $t->applied_at, null, $t->land_unit_id, $t->crop_id);
        }

        // Machines and stock shared by the organization's farms: each farm carries its part.
        $supplies = $this->supplies($farm)->get(['m.farm_id', 'm.occurred_at', 'm.total_cost', 'i.type']);
        $services = DB::table('maintenance_logs as l')->join('equipment as e', 'e.id', '=', 'l.equipment_id')
            ->where('l.organization_id', $farm->organization_id)->where(fn ($q) => $q->where('e.farm_id', $farm->id)->orWhereNull('e.farm_id'))
            ->get(['l.performed_on', 'l.total_cost', 'e.farm_id']);
        $part = $supplies->concat($services)->contains(fn ($r) => $r->farm_id === null) ? $this->partOfOrganization($farm) : 1.0;
        foreach ($supplies as $s) {
            $add((self::SUPPLIES[$s->type] ?? CostCategory::Supplies)->value, (float) $s->total_cost * ($s->farm_id === null ? $part : 1.0), $s->occurred_at);
        }
        foreach ($services as $s) {
            $add(CostCategory::Machinery->value, (float) $s->total_cost * ($s->farm_id === null ? $part : 1.0), $s->performed_on);
        }

        return $entries;
    }

    /**
     * Things used on the farm whose purchase price was never entered, so their cost is missing.
     *
     * @return list<string>
     */
    public function withoutPrice(Farm $farm): array
    {
        return DB::table('stock_movements as m')->join('inventory_items as i', 'i.id', '=', 'm.item_id')
            ->where('m.organization_id', $farm->organization_id)->where(fn ($q) => $q->where('m.farm_id', $farm->id)->orWhereNull('m.farm_id'))
            ->where('m.type', 'usage')->whereNull('m.total_cost')->where('i.type', '!=', 'harvested_crop')
            ->distinct()->orderBy('i.name')->pluck('i.name')->all();
    }

    /** Products used in treatments, divided between the areas of the case's plants. */
    private function treatments(Farm $farm): array
    {
        return DB::select(<<<'SQL'
            WITH used AS (
                SELECT c.id AS case_id, c.land_unit_id, c.crop_id, a.applied_at, m.total_cost
                FROM prescription_application_items i
                JOIN prescription_applications a ON a.id = i.prescription_application_id
                JOIN prescriptions p ON p.id = a.prescription_id
                JOIN health_cases c ON c.id = p.health_case_id
                JOIN stock_movements m ON m.id = i.stock_movement_id
                WHERE c.farm_id = :farm AND a.applied_at IS NOT NULL AND m.total_cost IS NOT NULL
            ), places AS (
                SELECT cp.health_case_id AS case_id, p.land_unit_id, p.crop_id, COUNT(*)::float / SUM(COUNT(*)) OVER (PARTITION BY cp.health_case_id) AS part
                FROM health_case_plants cp JOIN plants p ON p.id = cp.plant_id
                WHERE p.farm_id = :farm2 AND p.land_unit_id IS NOT NULL GROUP BY cp.health_case_id, p.land_unit_id, p.crop_id
            )
            SELECT u.applied_at, u.total_cost, COALESCE(x.land_unit_id, u.land_unit_id) AS land_unit_id, COALESCE(x.crop_id, u.crop_id) AS crop_id, COALESCE(x.part, 1) AS part
            FROM used u LEFT JOIN places x ON x.case_id = u.case_id
            SQL, ['farm' => $farm->id, 'farm2' => $farm->id]);
    }

    /** Stock used on the farm that isn't a fertilizer application, a treatment or a machine part. */
    private function supplies(Farm $farm): Builder
    {
        return DB::table('stock_movements as m')->join('inventory_items as i', 'i.id', '=', 'm.item_id')
            ->where('m.organization_id', $farm->organization_id)->where(fn ($q) => $q->where('m.farm_id', $farm->id)->orWhereNull('m.farm_id'))
            ->where('m.type', 'usage')->where('i.type', '!=', 'harvested_crop')
            ->whereNotExists(fn ($q) => $q->from('fertilizer_application_areas as x')->whereColumn('x.stock_movement_id', 'm.id'))
            ->whereNotExists(fn ($q) => $q->from('prescription_application_items as x')->whereColumn('x.stock_movement_id', 'm.id'))
            ->whereNotExists(fn ($q) => $q->from('maintenance_parts as x')->whereColumn('x.stock_movement_id', 'm.id'));
    }

    /** The farm's part of something shared by the organization: by size, or equally when a size is missing. */
    private function partOfOrganization(Farm $farm): float
    {
        $areas = DB::table('farms')->where('organization_id', $farm->organization_id)->whereNull('deleted_at')->where('is_active', true)->pluck('area_m2', 'id');
        if (! $areas->has($farm->id)) {
            return 0.0;
        }

        return $areas->contains(fn ($a) => (float) $a <= 0) ? 1 / $areas->count() : (float) $areas[$farm->id] / (float) $areas->sum();
    }
}
