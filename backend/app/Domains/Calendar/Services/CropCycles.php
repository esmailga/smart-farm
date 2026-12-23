<?php

namespace App\Domains\Calendar\Services;

use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\CropCalendarStage;
use App\Domains\Farms\Models\Farm;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where a crop's calendar starts counting on a farm: when its trees were planted, when a
 * section was sown (crops whose plants are not on the map one by one), or when it was last
 * cut (qat, whose stages start again after every cut).
 */
class CropCycles
{
    private const MAX_PLANTS = 5000;

    public function __construct(private readonly CropCalendars $calendars) {}

    /**
     * Planting dates of the trees on the map and of the sections sown without them.
     *
     * @param  list<string>|null  $units  only in these areas; null for the whole farm
     * @return Collection<int, string>
     */
    public function plantedDates(Farm $farm, string $cropId, ?string $varietyId = null, ?array $units = null): Collection
    {
        return $this->plants($farm, $cropId, $varietyId, $units)->whereNotNull('planted_at')->limit(self::MAX_PLANTS)->pluck('planted_at')
            ->concat($this->sown($farm, $cropId, $varietyId, $units)->pluck('planted_on'))
            ->map(fn (mixed $date) => substr((string) $date, 0, 10))->values();
    }

    /**
     * Sections with a planting date of their own for the crop and no dated tree of it on the map.
     *
     * @param  list<string>|null  $units
     * @return Collection<int, object{id: string, planted_on: string}>
     */
    public function sown(Farm $farm, string $cropId, ?string $varietyId = null, ?array $units = null): Collection
    {
        return DB::table('land_units as u')->where('u.farm_id', $farm->id)->whereNull('u.deleted_at')
            ->where('u.crop_id', $cropId)->whereNotNull('u.planted_on')
            ->when($varietyId, fn (Builder $q, string $id) => $q->where('u.crop_variety_id', $id))
            ->when($units !== null, fn (Builder $q) => $q->whereIn('u.id', $units))
            ->whereNotExists(fn (Builder $q) => $q->from('plants as p')->whereColumn('p.land_unit_id', 'u.id')->whereColumn('p.crop_id', 'u.crop_id')
                ->whereNotNull('p.planted_at')->whereNull('p.deleted_at'))
            ->orderBy('u.sort')->orderBy('u.name')->get(['u.id', 'u.planted_on']);
    }

    /**
     * Day 0 of a calendar for some trees or an area.
     *
     * @param  Collection<int, mixed>  $plantedDates
     * @param  list<string>  $units  the area (or the trees' areas) and the areas above it
     * @param  list<string>  $plantIds
     */
    public function reference(CropCalendar $calendar, Farm $farm, CarbonImmutable $on, Collection $plantedDates, array $units = [], array $plantIds = []): ?CarbonImmutable
    {
        if ($calendar->mode === CalendarMode::Days && $calendar->reference === CalendarReference::Cut) {
            $cut = $this->lastCut($farm, $calendar->crop_id, $units, $plantIds, $on);
            if ($cut !== null) {
                return $cut;
            }
        }

        // Never cut yet: the season start, as for other trees.
        return $this->calendars->referenceDate($calendar, $farm, $on, $plantedDates);
    }

    /** Day 0 for one area with trees planted around a date. */
    public function areaReference(CropCalendar $calendar, Farm $farm, CarbonImmutable $on, ?string $plantedOn, string $unitId): ?CarbonImmutable
    {
        if ($calendar->reference !== CalendarReference::Cut) {
            return $this->calendars->referenceDate($calendar, $farm, $on, collect([$plantedOn]));
        }

        return $this->reference($calendar, $farm, $on, collect([$plantedOn]), $this->withAncestors($unitId),
            $this->plants($farm, $calendar->crop_id, null, [$unitId])->limit(self::MAX_PLANTS)->pluck('id')->all());
    }

    /**
     * The last cut of an area (or an area above it) or of the trees. Cutting a few trees is
     * not a cut of their section: at least half of its trees have to be in it.
     *
     * @param  list<string>  $units
     * @param  list<string>  $plantIds
     */
    public function lastCut(Farm $farm, string $cropId, array $units, array $plantIds, CarbonImmutable $on): ?CarbonImmutable
    {
        if ($units === [] && $plantIds === []) {
            return null;
        }
        $cuts = fn () => DB::table('harvests as h')->where('h.farm_id', $farm->id)->where('h.crop_id', $cropId)
            ->whereNull('h.deleted_at')->whereNull('h.cancelled_at')->whereDate('h.harvested_on', '<=', $on->toDateString());
        $dates = [];
        if ($units !== []) {
            $dates[] = $cuts()->whereIn('h.land_unit_id', $units)
                ->whereNotExists(fn (Builder $q) => $q->from('harvest_plants as hp')->whereColumn('hp.harvest_id', 'h.id'))->max('h.harvested_on');
        }
        if ($plantIds !== []) {
            $dates[] = $cuts()->whereExists(fn (Builder $q) => $q->from('harvest_plants as hp')->whereColumn('hp.harvest_id', 'h.id')->whereIn('hp.plant_id', $plantIds))
                ->when(count($plantIds) > 1, fn (Builder $q) => $q->whereRaw(
                    '(SELECT count(*) FROM harvest_plants hp WHERE hp.harvest_id = h.id AND hp.plant_id = ANY(?::uuid[])) * 2 >= ?',
                    ['{'.implode(',', $plantIds).'}', count($plantIds)],
                ))->max('h.harvested_on');
        }
        $last = max(array_filter($dates) ?: [null]);

        return $last === null ? null : CarbonImmutable::parse($last);
    }

    /**
     * The crop on a farm (or in some areas), split where the calendar counts from a different
     * day: each section sown or cut on its own, then everything else together.
     *
     * @param  list<string>|null  $units
     * @return list<CropCycle>
     */
    public function on(Farm $farm, CropCalendar $calendar, string $cropId, ?string $varietyId, CarbonImmutable $on, ?array $units = null): array
    {
        $own = [];
        if ($calendar->mode === CalendarMode::Days && $calendar->reference === CalendarReference::Planting) {
            foreach ($this->sown($farm, $cropId, $varietyId, $units) as $section) {
                $dates = collect([substr((string) $section->planted_on, 0, 10)]);
                $own[$section->id] = new CropCycle($section->id, $this->calendars->referenceDate($calendar, $farm, $on, $dates), $dates);
            }
        }
        if ($calendar->mode === CalendarMode::Days && $calendar->reference === CalendarReference::Cut) {
            foreach ($this->sections($farm, $cropId, $varietyId, $units) as $section) {
                $trees = $this->plants($farm, $cropId, $varietyId, [$section])->pluck('id')->all();
                $cut = $this->lastCut($farm, $cropId, $this->withAncestors($section), $trees, $on);
                if ($cut !== null) {
                    $own[$section] = new CropCycle($section, $cut, $this->plantedDates($farm, $cropId, $varietyId, [$section]));
                }
            }
        }

        $rest = $this->plants($farm, $cropId, $varietyId, $units)
            ->when($own !== [], fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull('land_unit_id')->orWhereNotIn('land_unit_id', array_keys($own))));
        $cycles = array_values($own);
        if ($own === [] || (clone $rest)->exists()) {
            $dates = $rest->whereNotNull('planted_at')->limit(self::MAX_PLANTS)->pluck('planted_at')->map(fn (mixed $d) => substr((string) $d, 0, 10));
            if ($calendar->reference !== CalendarReference::Planting) {
                $dates = $dates->concat($this->sown($farm, $cropId, $varietyId, $units)->reject(fn (object $s) => isset($own[$s->id]))->pluck('planted_on'));
            }
            $cycles[] = new CropCycle(null, $this->calendars->referenceDate($calendar, $farm, $on, $dates), $dates->values(), array_keys($own));
        }

        return $cycles;
    }

    /** @return Collection<int, CropCalendarStage> */
    public function expected(CropCalendar $calendar, CropCycle $cycle, CarbonImmutable $on): Collection
    {
        return $this->calendars->expectedOn($calendar, $on, $cycle->reference);
    }

    /**
     * Sections where the crop grows: with trees of it on the map, or sown with it.
     *
     * @param  list<string>|null  $units
     * @return list<string>
     */
    public function sections(Farm $farm, string $cropId, ?string $varietyId = null, ?array $units = null): array
    {
        return $this->plants($farm, $cropId, $varietyId, $units)->whereNotNull('land_unit_id')->distinct()->pluck('land_unit_id')
            ->concat(DB::table('land_units')->where('farm_id', $farm->id)->whereNull('deleted_at')->where('crop_id', $cropId)
                ->when($varietyId, fn (Builder $q, string $id) => $q->where('crop_variety_id', $id))
                ->when($units !== null, fn (Builder $q) => $q->whereIn('id', $units))->orderBy('sort')->orderBy('name')->pluck('id'))
            ->unique()->values()->all();
    }

    /**
     * The areas on a farm with a crop: from the trees on the map, else from the crop chosen for
     * the section. One row per area and crop.
     *
     * @return Collection<int, object{id: string, name: string, area_m2: string|null, crop_id: string, plants: int, planted_at: string|null}>
     */
    public function cropAreas(Farm $farm): Collection
    {
        $planted = DB::table('plants as p')->join('land_units as u', 'u.id', '=', 'p.land_unit_id')
            ->where('p.farm_id', $farm->id)->whereNull('p.deleted_at')->whereNotIn('p.status', ['dead', 'removed'])->whereNull('u.deleted_at')->whereNotNull('p.crop_id')
            ->groupBy('u.id', 'u.name', 'u.area_m2', 'u.crop_id', 'u.planted_on', 'p.crop_id')
            ->selectRaw('u.id, u.name, u.area_m2, p.crop_id, COUNT(*) AS plants, COALESCE(percentile_disc(0.5) WITHIN GROUP (ORDER BY p.planted_at), CASE WHEN u.crop_id = p.crop_id THEN u.planted_on END) AS planted_at')
            ->get();
        $sown = DB::table('land_units as u')->where('u.farm_id', $farm->id)->whereNull('u.deleted_at')->whereNotNull('u.crop_id')
            ->whereNotIn('u.id', $planted->pluck('id')->unique()->all())
            ->selectRaw('u.id, u.name, u.area_m2, u.crop_id, 0 AS plants, u.planted_on AS planted_at')->get();

        return $planted->concat($sown);
    }

    /** @return list<string> the area and every area above it */
    public function withAncestors(string $unitId): array
    {
        return array_column(DB::select(<<<'SQL'
            WITH RECURSIVE up AS (
                SELECT id, parent_id FROM land_units WHERE id = ?
                UNION SELECT u.id, u.parent_id FROM land_units u JOIN up ON u.id = up.parent_id
            ) SELECT id FROM up
            SQL, [$unitId]), 'id');
    }

    /** @param list<string>|null $units  living trees of the crop */
    private function plants(Farm $farm, string $cropId, ?string $varietyId, ?array $units): Builder
    {
        return DB::table('plants')->where('farm_id', $farm->id)->where('crop_id', $cropId)->whereNull('deleted_at')
            ->whereNotIn('status', ['dead', 'removed'])
            ->when($varietyId, fn (Builder $q, string $id) => $q->where('crop_variety_id', $id))
            ->when($units !== null, fn (Builder $q) => $q->whereIn('land_unit_id', $units));
    }
}
