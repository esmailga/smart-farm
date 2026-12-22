<?php

namespace App\Domains\Calendar\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Calendar\Models\StageObservation;
use App\Domains\Calendar\Notifications\StageOffCalendar;
use App\Domains\Catalogue\Models\GrowthStage;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\LandUnit;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Services\LandUnitHierarchy;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Records the growth stage people see on plants or a whole area, compares it with the
 * crop calendar, and alerts owners and farm managers when it is further off than the
 * organization allows.
 */
class StageRecorder
{
    public function __construct(
        private readonly CropCalendars $calendars,
        private readonly CropCycles $cycles,
        private readonly CropCatalogue $catalogue,
        private readonly AccessManager $access,
    ) {}

    /**
     * @param array{
     *     plant_ids?: list<string>, land_unit_id?: string|null, crop_id?: string|null, crop_variety_id?: string|null,
     *     growth_stage_id: string, observed_on: string, notes?: string|null
     * } $data
     */
    public function record(Farm $farm, array $data): StageObservation
    {
        $observedOn = CarbonImmutable::parse($data['observed_on'])->startOfDay();
        if ($observedOn->isAfter(now()->endOfDay())) {
            throw ValidationException::withMessages(['observed_on' => __('messages.date_in_future')]);
        }

        $plants = $this->plants($farm, $data);
        $crop = $this->crop($plants, $data);
        $variety = $data['crop_variety_id'] ?? ($plants->isEmpty() ? $this->sownCrop($data['land_unit_id'] ?? null)?->crop_variety_id : null);
        if ($variety === null) {
            $varieties = $plants->where('crop_id', $crop)->pluck('crop_variety_id')->unique();
            $variety = $varieties->count() === 1 ? $varieties->first() : null;
        }
        $resolved = $this->catalogue->resolveSelection($farm->organization_id, $crop, $variety, null, allowHidden: true);
        [$crop, $variety] = [$resolved['crop_id'], $resolved['crop_variety_id']];
        if (empty($data['plant_ids'])) {
            $plants = $plants->where('crop_id', $crop)->values();
        }

        $stage = GrowthStage::query()->whereKey($data['growth_stage_id'])->where('crop_id', $crop)->first()
            ?? throw ValidationException::withMessages(['growth_stage_id' => __('messages.stage_not_of_crop')]);

        $calendar = $this->calendars->for($farm, $crop, $variety);
        $calendarStage = $calendar?->stages->firstWhere('growth_stage_id', $stage->id);
        $window = null;
        if ($calendar && $calendarStage) {
            $reference = $this->reference($calendar, $farm, $observedOn, $plants, $data['land_unit_id'] ?? null);
            $window = $this->calendars->window($calendar, $calendarStage, $observedOn, $reference);
        }
        $deviation = $window ? $this->calendars->deviation($observedOn, $window[0], $window[1]) : null;

        $observation = DB::transaction(function () use ($farm, $data, $crop, $variety, $stage, $observedOn, $plants, $calendar, $window, $deviation) {
            $observation = StageObservation::query()->create([
                'organization_id' => $farm->organization_id,
                'farm_id' => $farm->id,
                'land_unit_id' => $data['land_unit_id'] ?? null,
                'crop_id' => $crop,
                'crop_variety_id' => $variety,
                'growth_stage_id' => $stage->id,
                'observed_on' => $observedOn->toDateString(),
                'plant_count' => $plants->count(),
                'crop_calendar_id' => $window ? $calendar?->id : null,
                'expected_from' => $window[0] ?? null,
                'expected_to' => $window[1] ?? null,
                'deviation_days' => $deviation,
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            if ($plants->isNotEmpty()) {
                $observation->plants()->attach($plants->pluck('id')->all());
            }

            return $observation;
        });

        if ($deviation !== null && abs($deviation) > $this->calendars->alertDays($farm->organization_id)) {
            $recipients = $this->recipients($farm);
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new StageOffCalendar($observation->id));
            }
        }

        return $observation;
    }

    /** @return Collection<int, Plant> */
    private function plants(Farm $farm, array $data): Collection
    {
        if (! empty($data['plant_ids'])) {
            $plants = Plant::query()->where('farm_id', $farm->id)->whereIn('id', $data['plant_ids'])->get();
            if ($plants->count() !== count(array_unique($data['plant_ids']))) {
                throw ValidationException::withMessages(['plant_ids' => __('messages.harvest_plants_not_found')]);
            }

            return $plants;
        }
        if (! empty($data['land_unit_id'])) {
            $unit = LandUnit::query()->where('farm_id', $farm->id)->find($data['land_unit_id'])
                ?? throw ValidationException::withMessages(['land_unit_id' => __('messages.harvest_needs_source')]);
            $ids = DB::select(<<<'SQL'
                WITH RECURSIVE tree AS (
                    SELECT id FROM land_units WHERE id = ?
                    UNION ALL SELECT u.id FROM land_units u JOIN tree t ON u.parent_id = t.id WHERE u.deleted_at IS NULL
                ) SELECT id FROM tree
                SQL, [$unit->id]);

            return Plant::query()->where('farm_id', $farm->id)->whereIn('land_unit_id', array_column($ids, 'id'))->get();
        }

        throw ValidationException::withMessages(['plant_ids' => __('messages.harvest_needs_source')]);
    }

    /**
     * Day 0 for the plants, or for the area's own planting date when none are on the map.
     *
     * @param  Collection<int, Plant>  $plants
     */
    private function reference(CropCalendar $calendar, Farm $farm, CarbonImmutable $on, Collection $plants, ?string $unitId): ?CarbonImmutable
    {
        $dates = $plants->pluck('planted_at')->filter();
        if ($dates->isEmpty() && $unitId !== null) {
            $dates = $this->cycles->plantedDates($farm, $calendar->crop_id, null, app(LandUnitHierarchy::class)->descendantIds(LandUnit::query()->findOrFail($unitId)));
        }
        $units = $unitId !== null ? [$unitId] : $plants->pluck('land_unit_id')->unique()->values()->all();
        $path = count($units) === 1 && $units[0] !== null ? $this->cycles->withAncestors($units[0]) : [];

        return $this->cycles->reference($calendar, $farm, $on, $dates, $path, $plants->pluck('id')->all());
    }

    /** The crop chosen for an area whose plants are not on the map. */
    private function sownCrop(?string $unitId): ?LandUnit
    {
        return $unitId === null ? null : LandUnit::query()->whereKey($unitId)->whereNotNull('crop_id')->first();
    }

    /** The crop chosen, or the one the plants share. */
    private function crop(Collection $plants, array $data): string
    {
        $chosen = $data['crop_id'] ?? null;
        if ($chosen) {
            return $chosen;
        }
        $crops = $plants->pluck('crop_id')->filter()->unique();
        if ($crops->isEmpty() && ($sown = $this->sownCrop($data['land_unit_id'] ?? null)?->crop_id)) {
            return $sown;
        }
        if ($crops->count() !== 1) {
            throw ValidationException::withMessages(['crop_id' => __('messages.harvest_choose_crop')]);
        }

        return $crops->first();
    }

    /** @return Collection<int, User> */
    private function recipients(Farm $farm): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        return $organization->users()->where('users.is_active', true)->get()
            ->filter(fn (User $user) => $this->access->canOnFarm($user, $farm, Permission::FarmsManage))
            ->values();
    }
}
