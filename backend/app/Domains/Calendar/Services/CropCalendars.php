<?php

namespace App\Domains\Calendar\Services;

use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\CropCalendarStage;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Season;
use App\Domains\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Finds the calendar that applies and works out when each stage is expected. */
class CropCalendars
{
    /** Default number of days a recorded stage may be off the calendar before an alert. */
    public const DEFAULT_ALERT_DAYS = 14;

    /**
     * The most specific calendar: farm and variety, farm and crop, organization and variety,
     * organization and crop, platform variety, platform crop.
     */
    public function for(Farm $farm, string $cropId, ?string $varietyId): ?CropCalendar
    {
        $candidates = CropCalendar::query()->withoutGlobalScopes()->with('stages.stage')
            ->where('crop_id', $cropId)
            ->where(fn ($q) => $q->whereNull('crop_variety_id')->when($varietyId, fn ($q) => $q->orWhere('crop_variety_id', $varietyId)))
            ->where(fn ($q) => $q->whereNull('organization_id')->orWhere('organization_id', $farm->organization_id))
            ->where(fn ($q) => $q->whereNull('farm_id')->orWhere('farm_id', $farm->id))
            ->get();

        return $candidates->sortByDesc(fn (CropCalendar $c) => ($c->farm_id ? 4 : 0) + ($c->organization_id ? 2 : 0) + ($c->crop_variety_id ? 1 : 0))
            ->first(fn (CropCalendar $c) => $c->stages->isNotEmpty());
    }

    /**
     * Day 0 of a days calendar: the planting date (median of the plants) or the start of the
     * farm's season on $on. Null when it can't be known.
     *
     * @param  Collection<int, Carbon|null>  $plantedDates
     */
    public function referenceDate(CropCalendar $calendar, Farm $farm, CarbonImmutable $on, Collection $plantedDates): ?CarbonImmutable
    {
        if ($calendar->mode === CalendarMode::Months) {
            return null;
        }
        if ($calendar->reference === CalendarReference::Planting) {
            $dates = $plantedDates->filter()->map(fn ($d) => CarbonImmutable::parse($d))->sort()->values();

            return $dates->isEmpty() ? null : $dates[intdiv($dates->count() - 1, 2)];
        }
        $season = Season::forFarmOn($farm, $on);

        return $season ? CarbonImmutable::parse($season->starts_on) : null;
    }

    /**
     * Dates a stage is expected around $on. Months calendars use the stage's months nearest
     * to $on (a window may cross the new year).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function window(CropCalendar $calendar, CropCalendarStage $stage, CarbonImmutable $on, ?CarbonImmutable $reference): ?array
    {
        if ($calendar->mode === CalendarMode::Days) {
            return $reference ? [$reference->addDays($stage->starts_at), $reference->addDays($stage->ends_at)] : null;
        }

        $best = null;
        foreach ([$on->year - 1, $on->year, $on->year + 1] as $year) {
            $from = CarbonImmutable::create($year, $stage->starts_at, 1);
            $endYear = $stage->ends_at < $stage->starts_at ? $year + 1 : $year;
            $to = CarbonImmutable::create($endYear, $stage->ends_at, 1)->endOfMonth()->startOfDay();
            $distance = abs($this->deviation($on, $from, $to));
            if ($best === null || $distance < $best[2]) {
                $best = [$from, $to, $distance];
            }
        }

        return [$best[0], $best[1]];
    }

    /** Days before (negative) or after (positive) the window; 0 inside it. */
    public function deviation(CarbonImmutable $on, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return match (true) {
            $on->lt($from) => -(int) $on->diffInDays($from),
            $on->gt($to) => (int) $to->diffInDays($on),
            default => 0,
        };
    }

    /**
     * The stages the calendar expects on $on.
     *
     * @return Collection<int, CropCalendarStage>
     */
    public function expectedOn(CropCalendar $calendar, CarbonImmutable $on, ?CarbonImmutable $reference): Collection
    {
        return $calendar->stages->filter(function (CropCalendarStage $stage) use ($calendar, $on, $reference) {
            $window = $this->window($calendar, $stage, $on, $reference);

            return $window !== null && $this->deviation($on, $window[0], $window[1]) === 0;
        })->values();
    }

    public function alertDays(string $organizationId): int
    {
        $organization = Organization::query()->find($organizationId);
        $days = $organization?->getAttribute('stage_alert_days');

        return is_numeric($days) ? (int) $days : self::DEFAULT_ALERT_DAYS;
    }
}
