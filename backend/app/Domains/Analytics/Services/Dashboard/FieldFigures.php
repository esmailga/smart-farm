<?php

namespace App\Domains\Analytics\Services\Dashboard;

use App\Domains\Analytics\Services\SeasonFacts;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Reference\Services\UnitConverter;
use App\Domains\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Plants, fruit, satellite greenness and stock as they stand now. */
class FieldFigures
{
    public function __construct(
        private readonly SeasonFacts $facts,
        private readonly CropCatalogue $catalogue,
        private readonly UnitConverter $units,
    ) {}

    /**
     * @param  Collection<int, Farm>  $farms
     * @return array{living: int, healthy: int, under_treatment: int}
     */
    public function plants(Collection $farms): array
    {
        $count = DB::table('plants')->whereIn('farm_id', $farms->modelKeys())->whereNull('deleted_at')->whereNotIn('status', ['dead', 'removed'])
            ->groupBy('status')->selectRaw('status, COUNT(*) AS plants')->pluck('plants', 'status');
        $sick = (int) ($count['under_treatment'] ?? 0);

        // Replanted ones are alive and not under treatment.
        return ['living' => (int) $count->sum(), 'healthy' => (int) $count->sum() - $sick, 'under_treatment' => $sick];
    }

    /**
     * Greenness (NDVI) of each farm in its newest clear image. Every area is counted once: a block
     * inside a field that was measured too is part of the field. Earlier images are compared only
     * when they show all the same areas, each counting as much as in the newest one.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array{rows: list<array<string, mixed>>}
     */
    public function satellite(Collection $farms): array
    {
        return ['rows' => $farms->map(function (Farm $farm): array {
            $paths = self::paths($farm);
            $scenes = DB::table('imagery_stats as s')->join('imagery_scenes as i', 'i.id', '=', 's.imagery_scene_id')
                ->where('s.farm_id', $farm->id)->where('s.index', 'ndvi')->where('i.usable', true)->where('s.pixels', '>', 0)
                ->where('i.acquired_on', '>=', now()->subYear()->toDateString())->whereIn('s.land_unit_id', array_keys($paths))
                ->orderByDesc('i.acquired_at')->get(['i.id', 'i.acquired_on', 'i.weak_spots_checked', 's.land_unit_id', 's.mean', 's.pixels'])->groupBy('id');
            $row = ['farm' => $farm->name, 'url' => route('farms.imagery', $farm), 'on' => null, 'value' => null, 'before' => null, 'before_on' => null, 'weak' => null, 'weak_m2' => null, 'history' => []];
            if ($scenes->isEmpty()) {
                return $row;
            }
            $newest = $scenes->first()->keyBy('land_unit_id');
            $areas = $newest->reject(fn (object $s, string $id) => array_intersect(array_slice($paths[$id], 1), $newest->keys()->all()) !== []);
            $pixels = $areas->sum('pixels');
            $history = [];
            foreach ($scenes as $scene) {
                $stats = $scene->keyBy('land_unit_id');
                if ($areas->keys()->diff($stats->keys())->isEmpty()) {
                    // Two passes on one day: the later one, which comes first here.
                    $history[substr($scene[0]->acquired_on, 0, 10)] ??= $areas->sum(fn (object $a, string $id) => (float) $stats[$id]->mean * $a->pixels) / $pixels;
                }
            }
            $dates = array_keys($history);
            $weak = $newest->first()->weak_spots_checked ? DB::table('imagery_weak_spots')->where('imagery_scene_id', $newest->first()->id)->where('index', 'ndvi')
                ->whereIn('land_unit_id', $areas->keys())->selectRaw('COUNT(*) AS spots, COALESCE(SUM(area_m2), 0) AS m2')->first() : null;

            return [
                ...$row, 'on' => $dates[0], 'value' => round($history[$dates[0]], 3),
                'before' => isset($dates[1]) ? round($history[$dates[1]], 3) : null, 'before_on' => $dates[1] ?? null,
                'weak' => $weak === null ? null : (int) $weak->spots, 'weak_m2' => $weak === null ? null : (int) $weak->m2,
                'history' => array_reverse(array_map(fn (string $on) => ['on' => $on, 'value' => round($history[$on], 3)], $dates)),
            ];
        })->all()];
    }

    /**
     * Fruit on the trees at the last count of the season. The newest count of a place stands for the
     * places inside it; trees counted one by one are added where their area was not counted.
     *
     * @param  Collection<int, Farm>  $farms
     * @return array{rows: list<array{id: string, name: string, fruit: int, trees: int, from: string, to: string}>}
     */
    public function fruit(Organization $organization, Collection $farms): array
    {
        $rows = [];
        foreach ($farms as $farm) {
            $paths = self::paths($farm);
            $today = now($farm->timezone)->toDateString();
            $from = $this->facts->periodFor($farm, $today)['from'];
            $counts = DB::table('fruit_counts as c')->leftJoin('plants as p', 'p.id', '=', 'c.plant_id')
                ->where('c.farm_id', $farm->id)->whereNull('c.deleted_at')->where('c.stage', '!=', 'flower')->whereBetween('c.counted_on', [$from, $today])
                ->where(fn ($q) => $q->whereNull('c.plant_id')->orWhere(fn ($q) => $q->whereNull('p.deleted_at')->whereNotIn('p.status', ['dead', 'removed'])))
                ->orderByDesc('c.counted_on')->orderByDesc('c.created_at')
                ->selectRaw('c.plant_id, c.plant_stem_id, COALESCE(p.land_unit_id, c.land_unit_id) AS unit, COALESCE(c.crop_id, p.crop_id) AS crop, c.counted_on, c.estimated_total, c.plants_total')->get();

            $used = [];
            $add = function (object $c, int $trees) use (&$rows): void {
                $on = substr($c->counted_on, 0, 10);
                $row = $rows[$c->crop] ?? ['fruit' => 0, 'trees' => 0, 'from' => $on, 'to' => $on];
                $rows[$c->crop] = ['fruit' => $row['fruit'] + (int) $c->estimated_total, 'trees' => $row['trees'] + $trees, 'from' => min($row['from'], $on), 'to' => max($row['to'], $on)];
            };
            foreach ($counts->whereNull('plant_id')->whereNotNull('crop') as $c) {
                $path = $paths[$c->unit] ?? null;
                $overlaps = $path === null || collect($used[$c->crop] ?? [])->contains(fn (string $u) => in_array($u, $path, true) || in_array($c->unit, $paths[$u], true));
                if (! $overlaps) {
                    $used[$c->crop][] = $c->unit;
                    $add($c, (int) $c->plants_total);
                }
            }
            foreach ($counts->whereNotNull('plant_id')->whereNotNull('crop')->groupBy('plant_id') as $tree) {
                if (array_intersect($paths[$tree[0]->unit] ?? [], $used[$tree[0]->crop] ?? []) !== []) {
                    continue;
                }
                // The last day the tree was counted; a banana mat has one count for each stem.
                $last = $tree->where('counted_on', $tree[0]->counted_on)->unique(fn (object $c) => $c->plant_stem_id ?? '');
                foreach ($last->values() as $i => $c) {
                    $add($c, $i === 0 ? 1 : 0);
                }
            }
        }
        $names = $this->catalogue->byId($organization->id);

        return ['rows' => collect($rows)->map(fn (array $r, string $id) => ['id' => $id, 'name' => $names->get($id)['name'] ?? '—', ...$r])->sortByDesc('fruit')->values()->all()];
    }

    /**
     * Items at or below the level the organization set for ordering more, by the same rule as the stock list.
     *
     * @return array{count: int, watched: int, items: list<array{name: string, left: float, unit: string}>}
     */
    public function lowStock(Organization $organization): array
    {
        $items = InventoryItem::query()->where('organization_id', $organization->id)->whereNotNull('reorder_level')->where('is_active', true)
            ->withSum('balances', 'quantity_base')->orderBy('name')->get();
        $low = $items->filter(fn (InventoryItem $i) => (float) $i->balances_sum_quantity_base <= (float) $i->reorder_level);

        return [
            'count' => $low->count(), 'watched' => $items->count(),
            'items' => $low->take(5)->map(fn (InventoryItem $i) => ['name' => $i->name, 'left' => round((float) $i->balances_sum_quantity_base, 2), 'unit' => $this->units->unit($i->baseUnit())->symbol])->values()->all(),
        ];
    }

    /** @return array<string, list<string>> area => the area and everything above it */
    private static function paths(Farm $farm): array
    {
        $parents = DB::table('land_units')->where('farm_id', $farm->id)->whereNull('deleted_at')->pluck('parent_id', 'id');
        $paths = [];
        foreach ($parents->keys() as $id) {
            $paths[$id] = [];
            for ($at = $id; $at !== null && $parents->has($at) && ! in_array($at, $paths[$id], true); $at = $parents[$at]) {
                $paths[$id][] = $at;
            }
        }

        return $paths;
    }
}
