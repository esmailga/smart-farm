<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Support\SeasonFact;
use App\Domains\Calendar\Services\CropCycles;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Imagery\Models\ImageryStat;
use App\Domains\Weather\Models\WeatherDay;
use App\Domains\Weather\Services\FarmWeatherSettings;
use App\Domains\Weather\Support\Agro;
use App\Domains\Weather\Support\CropWeatherDefaults;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The table every analysis reads: one row per season, area and crop, worked out from the
 * farm's own records each time, so it is never out of date.
 *
 * Areas ("plots") are where harvests are recorded. When harvests of one place were recorded
 * at different levels (a block, and sections inside it), the level with more kg is used:
 * smaller records are added up into it, larger ones are shared out. Anything recorded above
 * the plots (fertilizer for a whole field, a cost of the whole farm) is shared by their size,
 * by their trees when a size is missing, or equally when both are.
 */
class SeasonFacts
{
    /** Samples that start this deep say little about the soil the crop is fed from. */
    private const DEEP_CM = 30;

    /** @var array<string, Collection<int, SeasonFact>> */
    private array $facts = [];

    private Farm $farm;

    private bool $finest;

    /** @var array<string, object{id: string, name: string, parent_id: string|null, area_m2: string|null}> */
    private array $units = [];

    /** @var array<string, list<string>> unit id => the unit and everything above it */
    private array $paths = [];

    /** @var list<array{id: string, name: string, from: string, to: string}> */
    private array $seasons = [];

    /** @var array<string, array<string, int>> plot => crop => living trees now (0 for a sown section) */
    private array $growing = [];

    /** @var array<string, array<string, true>> plot => crops ever harvested there */
    private array $harvested = [];

    /** @var array<string, SeasonFact> */
    private array $rows = [];

    /** @var array<string, array<string, float>> farm => period => costs of places where nothing grows or was picked */
    private array $unplaced = [];

    public function __construct(
        private readonly CropCycles $cycles,
        private readonly CropCatalogue $catalogue,
        private readonly FarmWeatherSettings $weatherSettings,
        private readonly FarmCosts $costs,
    ) {}

    /**
     * @param  bool  $finest  always use the smallest areas harvests were recorded for (rows)
     * @return Collection<int, SeasonFact> oldest season first
     */
    public function for(Farm $farm, bool $finest = false): Collection
    {
        $key = $farm->id.($finest ? '|rows' : '');
        if (isset($this->facts[$key])) {
            return $this->facts[$key];
        }
        $this->load($farm, $finest);
        $this->addHarvests();
        $this->addSales();
        $this->addWater();
        $this->addCosts();
        $this->addCases();
        $this->addFruit();
        $this->addImagery();
        $this->addWeather();
        $this->addTests();

        return $this->facts[$key] = collect($this->rows)
            ->sortBy(fn (SeasonFact $f) => [$f->from, $f->plot, $f->cropId])->values();
    }

    public function flush(): void
    {
        $this->facts = $this->unplaced = [];
    }

    /** Costs of a season that belong to no crop, so they are in none of its rows. */
    public function unplacedCost(Farm $farm, string $periodId): float
    {
        $this->for($farm);

        return $this->unplaced[$farm->id][$periodId] ?? 0.0;
    }

    /**
     * Fertilizer given to each plot, newest first. The crop is the plan's, if it came from one.
     *
     * @return Collection<int, array{plot: string, crop: string|null, item: string, on: string, quantity: float, unit: string}>
     */
    public function fertilizers(Farm $farm, bool $finest = false): Collection
    {
        $this->load($farm, $finest);
        $this->addHarvests();
        $rows = DB::table('fertilizer_application_areas as a')
            ->join('fertilizer_applications as f', 'f.id', '=', 'a.fertilizer_application_id')
            ->join('stock_movements as m', 'm.id', '=', 'a.stock_movement_id')
            ->join('inventory_items as i', 'i.id', '=', 'f.item_id')
            ->leftJoin('fertilization_plans as p', 'p.id', '=', 'f.fertilization_plan_id')
            ->where('f.farm_id', $farm->id)->whereNull('f.deleted_at')->orderByDesc('f.applied_on')
            ->get(['a.land_unit_id', 'f.item_id', 'f.applied_on', 'p.crop_id', 'i.dimension', DB::raw('ABS(m.quantity_base) AS quantity')]);

        $given = [];
        foreach ($rows as $r) {
            $on = substr((string) $r->applied_on, 0, 10);
            $parts = [];
            foreach ($this->share($r->land_unit_id, $this->periodOf($on)['id'], $r->crop_id) as [$plot, , $part]) {
                $parts[$plot] = ($parts[$plot] ?? 0.0) + $part;
            }
            foreach ($parts as $plot => $part) {
                $given[] = [
                    'plot' => $plot, 'crop' => $r->crop_id, 'item' => $r->item_id, 'on' => $on,
                    'quantity' => (float) $r->quantity * $part, 'unit' => $r->dimension === 'volume' ? 'l' : 'kg',
                ];
            }
        }

        return collect($given);
    }

    /** @return array{id: string, name: string, from: string, to: string} the farm's season on a day, else the calendar year */
    public function periodFor(Farm $farm, string $date): array
    {
        $this->loadSeasons($farm);

        return $this->periodOf($date);
    }

    /** Kg of the crop picked in an area, or the areas inside it, from one day up to (not on) another. */
    public function pickedBetween(Farm $farm, string $unitId, string $cropId, string $from, string $before): float
    {
        $this->load($farm, false);

        return (float) $this->harvestPlaces()->filter(fn (object $h) => $h->crop_id === $cropId
            && in_array($unitId, $this->paths[$h->land_unit_id] ?? [], true)
            && substr((string) $h->harvested_on, 0, 10) >= $from && substr((string) $h->harvested_on, 0, 10) < $before)->sum('kg');
    }

    private function load(Farm $farm, bool $finest): void
    {
        $this->farm = $farm;
        $this->finest = $finest;
        $this->rows = $this->paths = $this->growing = $this->harvested = [];
        $this->loadSeasons($farm);
        $this->units = DB::table('land_units')->where('farm_id', $farm->id)->get(['id', 'name', 'parent_id', 'area_m2'])->keyBy('id')->all();
        foreach ($this->units as $id => $unit) {
            $path = [];
            for ($at = $id; $at !== null && isset($this->units[$at]) && ! in_array($at, $path, true); $at = $this->units[$at]->parent_id) {
                $path[] = $at;
            }
            $this->paths[$id] = $path;
        }

        $places = $this->harvestPlaces();
        $kg = $crops = [];
        foreach ($places as $p) {
            $kg[$p->land_unit_id] = ($kg[$p->land_unit_id] ?? 0.0) + (float) $p->kg;
            $crops[$p->land_unit_id][$p->crop_id] = true;
        }
        $plots = $this->plots($kg);
        $extra = [];
        foreach ($this->cycles->cropAreas($farm) as $area) {
            $plot = $this->plotAbove($area->id, $plots);
            if ($plot === null && ! $this->hasPlotBelow($area->id, $plots)) {
                // Growing but not harvested yet: an area of its own.
                $plot = $area->id;
                $extra[$plot] = true;
            }
            if ($plot !== null) {
                $this->growing[$plot][$area->crop_id] = ($this->growing[$plot][$area->crop_id] ?? 0) + (int) $area->plants;
            }
        }
        foreach (array_keys($plots + $extra) as $plot) {
            $this->growing[$plot] ??= [];
            $this->harvested[$plot] ??= [];
        }
        foreach ($crops as $unit => $list) {
            foreach ($this->plotsAt($unit) as $plot) {
                $this->harvested[$plot] += $list;
            }
        }
    }

    private function loadSeasons(Farm $farm): void
    {
        $this->seasons = DB::table('seasons')->where('organization_id', $farm->organization_id)->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('farm_id', $farm->id)->orWhereNull('farm_id'))
            ->orderByRaw('farm_id IS NULL')->orderByDesc('starts_on')->get()
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'from' => substr($s->starts_on, 0, 10), 'to' => substr($s->ends_on, 0, 10)])->all();
    }

    /** @return array{id: string, name: string, from: string, to: string} */
    private function periodOf(string $date): array
    {
        foreach ($this->seasons as $season) {
            if ($season['from'] <= $date && $date <= $season['to']) {
                return $season;
            }
        }
        $year = substr($date, 0, 4);

        return ['id' => "year:{$year}", 'name' => $year, 'from' => "{$year}-01-01", 'to' => "{$year}-12-31"];
    }

    /**
     * Harvested kg by the area it was recorded for. Harvests of trees from several areas are
     * divided between them by the number of trees.
     *
     * @return Collection<int, object>
     */
    private function harvestPlaces(): Collection
    {
        return collect(DB::select(<<<'SQL'
            WITH h AS (
                SELECT h.id, h.land_unit_id, h.crop_id, h.crop_variety_id, h.season_id, h.harvested_on,
                       (SELECT COALESCE(SUM(l.quantity_base), 0) FROM harvest_lots l WHERE l.harvest_id = h.id) AS kg
                FROM harvests h WHERE h.farm_id = ? AND h.deleted_at IS NULL AND h.cancelled_at IS NULL
            )
            SELECT h.* FROM h WHERE h.land_unit_id IS NOT NULL
            UNION ALL
            SELECT h.id, p.land_unit_id, h.crop_id, h.crop_variety_id, h.season_id, h.harvested_on,
                   h.kg * COUNT(*) / SUM(COUNT(*)) OVER (PARTITION BY h.id) AS kg
            FROM h JOIN harvest_plants hp ON hp.harvest_id = h.id JOIN plants p ON p.id = hp.plant_id
            WHERE h.land_unit_id IS NULL AND p.land_unit_id IS NOT NULL
            GROUP BY h.id, p.land_unit_id, h.crop_id, h.crop_variety_id, h.season_id, h.harvested_on, h.kg
            SQL, [$this->farm->id]));
    }

    /**
     * Which of the harvested areas to analyse.
     *
     * @param  array<string, float>  $kg  area => kg recorded for it
     * @return array<string, true>
     */
    private function plots(array $kg): array
    {
        $below = [];
        foreach (array_keys($kg) as $unit) {
            foreach (array_slice($this->paths[$unit] ?? [], 1) as $above) {
                if (isset($kg[$above])) {
                    $below[$above] = ($below[$above] ?? 0.0) + $kg[$unit];
                }
            }
        }
        $plots = [];
        // From the largest area down: one that keeps its own harvests takes in everything inside it.
        $units = array_keys($kg);
        usort($units, fn (string $a, string $b) => count($this->paths[$a] ?? []) <=> count($this->paths[$b] ?? []));
        foreach ($units as $unit) {
            $splits = isset($below[$unit]) && ($this->finest || $below[$unit] > $kg[$unit]);
            if (! $splits && $this->plotAbove($unit, $plots) === null) {
                $plots[$unit] = true;
            }
        }

        return $plots;
    }

    /** @param array<string, mixed> $plots */
    private function plotAbove(string $unit, array $plots): ?string
    {
        foreach ($this->paths[$unit] ?? [] as $id) {
            if (isset($plots[$id])) {
                return $id;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $plots */
    private function hasPlotBelow(string $unit, array $plots): bool
    {
        foreach (array_keys($plots) as $plot) {
            if (in_array($unit, $this->paths[$plot] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the plot an area belongs to, or the plots inside it; every plot for the whole farm (null) */
    private function plotsAt(?string $unit): array
    {
        if ($unit === null) {
            return array_keys($this->growing);
        }
        $plot = $this->plotAbove($unit, $this->growing);

        return $plot !== null ? [$plot]
            : array_values(array_filter(array_keys($this->growing), fn (string $p) => in_array($unit, $this->paths[$p] ?? [], true)));
    }

    /**
     * How something recorded for an area is divided between plots and their crops.
     *
     * @return list<array{0: string, 1: string, 2: float}> plot, crop, part of the whole
     */
    private function share(?string $unit, string $period, ?string $crop = null): array
    {
        $targets = [];
        foreach ($this->plotsAt($unit) as $plot) {
            foreach ($this->cropsOf($plot, $period) as $c) {
                $targets[] = [$plot, $c];
            }
        }
        $ofCrop = $crop === null ? [] : array_values(array_filter($targets, fn (array $t) => $t[1] === $crop));
        $targets = $ofCrop ?: $targets;
        if ($targets === []) {
            return [];
        }
        $sizes = array_map(fn (array $t) => $this->areaOf($t[0], $t[1]), $targets);
        if (in_array(null, $sizes, true) || array_sum($sizes) <= 0) {
            $sizes = array_map(fn (array $t) => $this->growing[$t[0]][$t[1]] ?? 0, $targets);
            if (in_array(0, $sizes, true)) {
                $sizes = array_fill(0, count($targets), 1);
            }
        }
        $total = array_sum($sizes);

        return array_map(fn (array $t, float|int $size) => [$t[0], $t[1], $size / $total], $targets, $sizes);
    }

    /** @return list<string> crops harvested on the plot in the season, else what grows or was grown there */
    private function cropsOf(string $plot, string $period): array
    {
        $inSeason = [];
        foreach ($this->rows as $row) {
            if ($row->plotId === $plot && $row->periodId === $period && $row->harvests > 0) {
                $inSeason[] = $row->cropId;
            }
        }

        return $inSeason ?: (array_keys($this->growing[$plot]) ?: array_keys($this->harvested[$plot]));
    }

    /** The plot's area, or this crop's part of it (by trees) when several crops share it. */
    private function areaOf(string $plot, string $crop): ?float
    {
        $area = $this->units[$plot]->area_m2 !== null ? (float) $this->units[$plot]->area_m2 : null;
        $trees = $this->growing[$plot][$crop] ?? 0;
        $all = array_sum($this->growing[$plot] ?? []);

        return $area !== null && $trees > 0 && $all > $trees ? $area * $trees / $all : $area;
    }

    /** @param array{id: string, name: string, from: string, to: string} $period */
    private function row(array $period, string $plot, string $crop): SeasonFact
    {
        return $this->rows["{$period['id']}|{$plot}|{$crop}"] ??= new SeasonFact(
            $period['id'], $period['name'], $period['from'], $period['to'],
            $plot, $this->units[$plot]->name, $crop, $this->areaOf($plot, $crop), $this->growing[$plot][$crop] ?? 0,
        );
    }

    private function addHarvests(): void
    {
        $seasons = array_column($this->seasons, null, 'id');
        $counted = [];
        foreach ($this->harvestPlaces() as $h) {
            $on = substr((string) $h->harvested_on, 0, 10);
            $period = $seasons[$h->season_id] ?? $this->periodOf($on);
            $plots = $this->plotsAt($h->land_unit_id);
            $sizes = array_map(fn (string $p) => $this->areaOf($p, $h->crop_id) ?? 0.0, $plots);
            $total = array_sum($sizes);
            foreach ($plots as $i => $plot) {
                $row = $this->row($period, $plot, $h->crop_id);
                $kg = (float) $h->kg * (in_array(0.0, $sizes, true) ? 1 / count($plots) : $sizes[$i] / $total);
                $row->kg += $kg;
                $row->varieties[$h->crop_variety_id ?? ''] = ($row->varieties[$h->crop_variety_id ?? ''] ?? 0.0) + $kg;
                if (! isset($counted[$h->id][$plot])) {
                    $row->harvests++;
                    $counted[$h->id][$plot] = true;
                }
                $row->firstHarvest = min($row->firstHarvest ?? $on, $on);
                $row->lastHarvest = max($row->lastHarvest ?? $on, $on);
            }
        }
    }

    /** Sales of harvested lots go to the harvest they came from; other sales of a crop are divided by kg. */
    private function addSales(): void
    {
        $places = $this->harvestPlaces()->groupBy('id');
        $seasons = array_column($this->seasons, null, 'id');
        $sales = DB::table('stock_movements as m')->join('inventory_items as i', 'i.id', '=', 'm.item_id')
            ->leftJoin('harvest_lots as l', 'l.id', '=', 'm.harvest_lot_id')->leftJoin('harvests as h', 'h.id', '=', 'l.harvest_id')
            // A lot's sale from a shared warehouse carries no farm, but its harvest does.
            ->whereRaw('COALESCE(h.farm_id, m.farm_id) = ?', [$this->farm->id])->where('m.type', 'sale')->where('i.type', 'harvested_crop')
            ->get(['l.harvest_id', 'i.crop_id', 'm.quantity_base', 'm.total_price', 'm.occurred_at']);
        foreach ($sales as $s) {
            $parts = [];
            foreach ($places->get($s->harvest_id, collect()) as $h) {
                $period = $seasons[$h->season_id] ?? $this->periodOf(substr((string) $h->harvested_on, 0, 10));
                $plots = $this->plotsAt($h->land_unit_id);
                foreach ($plots as $plot) {
                    $row = $this->row($period, $plot, $h->crop_id);
                    $parts[] = [$row, (float) $h->kg / count($plots)];
                }
            }
            if ($parts === []) {
                $period = $this->periodOf(substr((string) $s->occurred_at, 0, 10));
                foreach ($this->rows as $row) {
                    if ($row->cropId === $s->crop_id && $row->periodId === $period['id'] && $row->kg > 0) {
                        $parts[] = [$row, $row->kg];
                    }
                }
            }
            $total = array_sum(array_column($parts, 1));
            foreach ($parts as [$row, $kg]) {
                $part = $total > 0 ? $kg / $total : 1 / count($parts);
                $sold = abs((float) $s->quantity_base) * $part;
                $row->soldKg += $sold;
                $s->total_price === null ? $row->unpricedKg += $sold : $row->revenue += (float) $s->total_price * $part;
            }
        }
    }

    private function addWater(): void
    {
        $waterings = DB::select(<<<'SQL'
            SELECT w.watered_on, w.litres, w.land_unit_id, p.crop_id, 1.0 AS part
            FROM waterings w LEFT JOIN irrigation_plans p ON p.id = w.irrigation_plan_id
            WHERE w.farm_id = :farm AND w.deleted_at IS NULL
              AND (w.land_unit_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM watering_plants x WHERE x.watering_id = w.id))
            UNION ALL
            SELECT w.watered_on, w.litres, p.land_unit_id, p.crop_id, COUNT(*)::float / SUM(COUNT(*)) OVER (PARTITION BY w.id)
            FROM waterings w JOIN watering_plants wp ON wp.watering_id = w.id JOIN plants p ON p.id = wp.plant_id
            WHERE w.farm_id = :farm2 AND w.deleted_at IS NULL AND w.land_unit_id IS NULL AND p.land_unit_id IS NOT NULL
            GROUP BY w.id, w.watered_on, w.litres, p.land_unit_id, p.crop_id
            SQL, ['farm' => $this->farm->id, 'farm2' => $this->farm->id]);
        foreach ($waterings as $w) {
            $period = $this->periodOf(substr((string) $w->watered_on, 0, 10));
            foreach ($this->share($w->land_unit_id, $period['id'], $w->crop_id) as [$plot, $crop, $part]) {
                $row = $this->row($period, $plot, $crop);
                $row->waterings++;
                $w->litres === null ? $row->unmeasuredWaterings++ : $row->waterL += (float) $w->litres * $w->part * $part;
            }
        }
    }

    private function addCosts(): void
    {
        $this->unplaced[$this->farm->id] = [];
        foreach ($this->costs->entries($this->farm) as $cost) {
            // A cost that covers a longer time (a year's rent) counts in each season for its days there.
            foreach ($this->periodsBetween($cost['from'], $cost['to']) as [$period, $time]) {
                $shares = $this->share($cost['land_unit_id'], $period['id'], $cost['crop_id']);
                if ($shares === []) {
                    $this->unplaced[$this->farm->id][$period['id']] = ($this->unplaced[$this->farm->id][$period['id']] ?? 0.0) + $cost['amount'] * $time;
                }
                foreach ($shares as [$plot, $crop, $part]) {
                    $row = $this->row($period, $plot, $crop);
                    $row->costs[$cost['category']] = ($row->costs[$cost['category']] ?? 0.0) + $cost['amount'] * $time * $part;
                }
            }
        }
    }

    /** @return list<array{0: array{id: string, name: string, from: string, to: string}, 1: float}> period and its part of the days */
    private function periodsBetween(string $from, string $to): array
    {
        if ($from >= $to) {
            return [[$this->periodOf($from), 1.0]];
        }
        $start = CarbonImmutable::parse($from);
        $days = (int) $start->diffInDays(CarbonImmutable::parse($to)) + 1;
        $found = $count = [];
        for ($i = 0; $i < $days; $i++) {
            $period = $this->periodOf($start->addDays($i)->toDateString());
            $found[$period['id']] = $period;
            $count[$period['id']] = ($count[$period['id']] ?? 0) + 1;
        }

        return array_values(array_map(fn (array $p) => [$p, $count[$p['id']] / $days], $found));
    }

    private function addCases(): void
    {
        $cases = DB::select(<<<'SQL'
            SELECT c.id, c.opened_at, c.crop_id, c.land_unit_id, 0 AS plants FROM health_cases c
            WHERE c.farm_id = :farm AND c.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM health_case_plants x WHERE x.health_case_id = c.id)
            UNION ALL
            SELECT c.id, c.opened_at, p.crop_id, p.land_unit_id, COUNT(*) FROM health_cases c
            JOIN health_case_plants cp ON cp.health_case_id = c.id JOIN plants p ON p.id = cp.plant_id
            WHERE c.farm_id = :farm2 AND c.deleted_at IS NULL AND p.land_unit_id IS NOT NULL
            GROUP BY c.id, c.opened_at, p.crop_id, p.land_unit_id
            SQL, ['farm' => $this->farm->id, 'farm2' => $this->farm->id]);
        $counted = [];
        foreach ($cases as $c) {
            $period = $this->periodOf(substr((string) $c->opened_at, 0, 10));
            foreach ($this->share($c->land_unit_id, $period['id'], $c->crop_id) as [$plot, $crop]) {
                $row = $this->row($period, $plot, $crop);
                if (! isset($counted[$c->id][$plot])) {
                    $row->cases++;
                    $counted[$c->id][$plot] = true;
                }
                // A case for a whole area affects all of its plants.
                $row->casePlants = min($row->plants, $row->casePlants + ((int) $c->plants ?: $row->plants));
            }
        }
    }

    /** Fruit on each tree at the last count of the season. */
    private function addFruit(): void
    {
        $counts = DB::table('fruit_counts as c')->leftJoin('plants as p', 'p.id', '=', 'c.plant_id')
            ->where('c.farm_id', $this->farm->id)->whereNull('c.deleted_at')->where('c.stage', '!=', 'flower')->orderByDesc('c.counted_on')
            ->selectRaw('COALESCE(c.land_unit_id, p.land_unit_id) AS unit, COALESCE(c.crop_id, p.crop_id) AS crop, c.counted_on, c.estimated_total, CASE WHEN c.plant_id IS NULL THEN c.plants_total ELSE 1 END AS trees')->get();
        $latest = [];
        foreach ($counts as $c) {
            $plot = $c->unit !== null ? $this->plotAbove($c->unit, $this->growing) : null;
            if ($plot === null || $c->crop === null) {
                continue;
            }
            $on = substr((string) $c->counted_on, 0, 10);
            $period = $this->periodOf($on);
            $key = "{$period['id']}|{$plot}|{$c->crop}";
            $trees = (int) ($c->trees ?? $this->growing[$plot][$c->crop] ?? 0);
            if ($trees > 0 && ($latest[$key]['on'] ?? $on) === $on) {
                $latest[$key] ??= ['on' => $on, 'fruit' => 0, 'trees' => 0, 'period' => $period, 'plot' => $plot, 'crop' => $c->crop];
                $latest[$key]['fruit'] += (int) $c->estimated_total;
                $latest[$key]['trees'] += $trees;
            }
        }
        foreach ($latest as $l) {
            $this->row($l['period'], $l['plot'], $l['crop'])->fruitPerTree = $l['fruit'] / $l['trees'];
        }
    }

    private function addImagery(): void
    {
        $stats = ImageryStat::query()->withoutGlobalScopes()->where('farm_id', $this->farm->id)->where('index', 'ndvi')
            ->get(['land_unit_id', 'acquired_on', 'mean'])->groupBy('land_unit_id');
        foreach ($this->rows as $row) {
            $values = $stats->get($row->plotId, collect())
                ->filter(fn (ImageryStat $s) => $s->acquired_on->toDateString() >= $row->from && $s->acquired_on->toDateString() <= ($row->lastHarvest ?? $row->to));
            $row->ndvi = $values->isEmpty() ? null : (float) $values->avg('mean');
        }
    }

    /**
     * The soil and leaf numbers that speak for each harvest: the newest sample taken in the year
     * up to the crop's last harvest. An area without its own sample takes the average of the
     * samples inside it, else the one of the closest area above it or of the whole farm.
     *
     * Numbers from different lab methods can't be compared, so only the method used most on the
     * farm counts for each measurement. Samples from deep in the ground are left out.
     */
    private function addTests(): void
    {
        $results = DB::table('lab_test_results as r')->join('lab_tests as t', 't.id', '=', 'r.lab_test_id')
            ->where('t.farm_id', $this->farm->id)->whereNull('t.deleted_at')->whereNotNull('t.sampled_on')->whereIn('t.kind', ['soil', 'leaf'])
            ->where(fn ($q) => $q->whereNull('t.depth_from_cm')->orWhere('t.depth_from_cm', '<', self::DEEP_CM))
            ->orderByDesc('t.sampled_on')->orderByRaw('t.depth_from_cm ASC NULLS FIRST')->orderByDesc('t.created_at')
            ->get(['t.id', 't.kind', 't.land_unit_id', 't.crop_id', 't.sampled_on', 'r.measurement', 'r.method', 'r.value']);
        foreach ($results->groupBy(fn (object $r) => "{$r->kind}.{$r->measurement}") as $key => $all) {
            $method = (string) $all->countBy(fn (object $r) => $r->method ?? '')->sortDesc()->keys()->first();
            $all = $all->filter(fn (object $r) => ($r->method ?? '') === $method);
            foreach ($this->rows as $row) {
                $until = $row->lastHarvest ?? min($row->to, now()->toDateString());
                $since = CarbonImmutable::parse($until)->subYear()->toDateString();
                $found = $this->resultsFor($row->plotId, $all->filter(fn (object $r) => substr($r->sampled_on, 0, 10) > $since && substr($r->sampled_on, 0, 10) <= $until
                    && ($r->kind === 'soil' || $r->crop_id === $row->cropId)));
                if ($found->isNotEmpty()) {
                    $row->tests[$key] = ['value' => (float) $found->avg('value'), 'method' => $method ?: null, 'test' => $found->pluck('id')->sort()->implode(' ')];
                }
            }
        }
    }

    /**
     * @param  Collection<int, object>  $results  of one measurement, newest first
     * @return Collection<int, object>
     */
    private function resultsFor(string $plot, Collection $results): Collection
    {
        $own = $results->firstWhere('land_unit_id', $plot);
        if ($own !== null) {
            return collect([$own]);
        }
        $inside = $results->filter(fn (object $r) => $r->land_unit_id !== null && in_array($plot, $this->paths[$r->land_unit_id] ?? [], true))->unique('land_unit_id');
        if ($inside->isNotEmpty()) {
            return $inside->values();
        }
        foreach ([...array_slice($this->paths[$plot], 1), null] as $place) {
            $above = $results->first(fn (object $r) => $r->land_unit_id === $place);
            if ($above !== null) {
                return collect([$above]);
            }
        }

        return collect();
    }

    /** Weather from the start of the season to the crop's last harvest (or today). */
    private function addWeather(): void
    {
        if (! $this->farm->weather_location_id || $this->rows === []) {
            return;
        }
        $days = WeatherDay::query()->where('weather_location_id', $this->farm->weather_location_id)
            ->where('date', '>=', min(array_map(fn (SeasonFact $f) => $f->from, $this->rows)))
            ->where('date', '<=', now()->toDateString())->orderBy('date')->toBase()
            ->get(['date', 'tmin_c', 'tmax_c', 'precip_mm', 'et0_mm']);
        $settings = $this->weatherSettings->forFarm($this->farm);
        $codes = $this->catalogue->byId($this->farm->organization_id);
        $done = [];
        foreach ($this->rows as $row) {
            $to = $row->lastHarvest ?? min($row->to, now()->toDateString());
            $values = $settings->get($row->cropId)['values'] ?? CropWeatherDefaults::for($codes->get($row->cropId)['code'] ?? null);
            $row->weather = $done["{$row->from}|{$to}|{$row->cropId}"] ??= self::weather(
                $days->filter(fn (object $d) => substr($d->date, 0, 10) >= $row->from && substr($d->date, 0, 10) <= $to), $values,
            );
        }
    }

    /**
     * @param  Collection<int, object>  $days
     * @param  array<string, float>  $values  the crop's limits
     * @return array{rain: float, gdd: float, heat_days: int, frost_nights: int, chill_hours: int, days: int, et0: float}|null
     */
    private static function weather(Collection $days, array $values): ?array
    {
        $days = $days->filter(fn (object $d) => $d->tmin_c !== null && $d->tmax_c !== null);
        if ($days->isEmpty()) {
            return null;
        }

        return [
            'rain' => round((float) $days->sum('precip_mm'), 1),
            'gdd' => round($days->sum(fn (object $d) => Agro::degreeDays((float) $d->tmin_c, (float) $d->tmax_c, $values['gdd_base_c']))),
            'heat_days' => $days->filter(fn (object $d) => (float) $d->tmax_c >= $values['heat_c'])->count(),
            'frost_nights' => $days->filter(fn (object $d) => (float) $d->tmin_c <= $values['frost_c'])->count(),
            // Hours below 7.2 °C, taking the temperature to move evenly between the day's low and high.
            'chill_hours' => (int) round($days->sum(fn (object $d) => 24 * max(0.0, min(1.0, (7.2 - (float) $d->tmin_c) / max(0.1, (float) $d->tmax_c - (float) $d->tmin_c))))),
            'days' => $days->count(),
            'et0' => round((float) $days->sum('et0_mm'), 1),
        ];
    }
}
