<?php

namespace App\Domains\Weather\Services;

use App\Domains\Access\Enums\Permission;
use App\Domains\Access\Services\AccessManager;
use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Tenancy\Models\Organization;
use App\Domains\Weather\Enums\WeatherAlertKind;
use App\Domains\Weather\Models\WeatherAlert;
use App\Domains\Weather\Models\WeatherHour;
use App\Domains\Weather\Notifications\WeatherAlertsRaised;
use App\Domains\Weather\Support\Agro;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Looks through the next hours of a farm's forecast for frost, heat, strong wind,
 * heavy rain and long wet spells (fungal disease risk), using each planted crop's
 * limits. New risks are saved once per farm, kind, crop and day and sent in one
 * notification to the farm's managers; disease-risk alerts also go to its doctors.
 */
class WeatherAlerts
{
    public function __construct(
        private readonly FarmWeatherSettings $settings,
        private readonly AccessManager $access,
    ) {}

    /**
     * Finds the risks in the forecast and notifies about the new ones.
     *
     * @return Collection<int, WeatherAlert> the alerts that are new
     */
    public function evaluate(Farm $farm): Collection
    {
        if (! $farm->weather_location_id) {
            return collect();
        }
        $now = CarbonImmutable::now()->startOfHour();
        $hours = WeatherHour::query()->where('weather_location_id', $farm->weather_location_id)
            ->where('time', '>=', $now)->where('time', '<', $now->addHours((int) config('weather.alert_hours', 72)))
            ->orderBy('time')->get();
        if ($hours->isEmpty()) {
            return collect();
        }

        $crops = $this->settings->forFarm($farm);
        $targets = $crops->isEmpty() ? collect(['' => ['values' => $this->settings->values($farm, null)]]) : $crops;
        $tz = $farm->timezone ?: 'Asia/Aden';

        $found = [];
        foreach ($targets as $cropId => $crop) {
            foreach ($this->risks($hours, $crop['values'], $tz) as $risk) {
                $found[] = ['crop_id' => $cropId === '' ? null : (string) $cropId, ...$risk];
            }
        }

        $new = collect();
        foreach ($found as $risk) {
            $inserted = DB::table('weather_alerts')->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'organization_id' => $farm->organization_id,
                'farm_id' => $farm->id,
                'crop_id' => $risk['crop_id'],
                'kind' => $risk['kind']->value,
                'local_date' => $risk['local_date'],
                'starts_at' => $risk['starts_at'],
                'ends_at' => $risk['ends_at'],
                'value' => $risk['value'],
                'threshold' => $risk['threshold'],
                'sync_version' => WeatherAlert::nextSyncVersion(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($inserted) {
                $new->push(WeatherAlert::query()->withoutGlobalScopes()->where('farm_id', $farm->id)->where('kind', $risk['kind']->value)
                    ->where('local_date', $risk['local_date'])->where(fn ($q) => $risk['crop_id'] ? $q->where('crop_id', $risk['crop_id']) : $q->whereNull('crop_id'))
                    ->first());
            }
        }
        $new = $new->filter()->values();
        if ($new->isNotEmpty()) {
            $this->notify($farm, $new);
        }

        return $new;
    }

    /**
     * The risks in a run of forecast hours for one set of limits.
     *
     * @param  Collection<int, WeatherHour>  $hours
     * @param  array<string, float>  $limits
     * @return list<array{kind: WeatherAlertKind, local_date: string, starts_at: string, ends_at: string, value: float, threshold: float}>
     */
    public function risks(Collection $hours, array $limits, string $tz): array
    {
        $risks = [];
        $byDay = $hours->groupBy(fn (WeatherHour $h) => $h->time->setTimezone($tz)->toDateString());

        foreach ($byDay as $date => $dayHours) {
            $span = fn (Collection $hs) => [
                'starts_at' => $hs->first()->time->toDateTimeString(),
                'ends_at' => $hs->last()->time->copy()->addHours($hs->last()->period_hours)->toDateTimeString(),
            ];

            $cold = $dayHours->filter(fn (WeatherHour $h) => $h->temp_c !== null && $h->temp_c <= $limits['frost_c']);
            if ($cold->isNotEmpty()) {
                $risks[] = ['kind' => WeatherAlertKind::Frost, 'local_date' => $date, ...$span($cold), 'value' => (float) $cold->min('temp_c'), 'threshold' => $limits['frost_c']];
            }
            $hot = $dayHours->filter(fn (WeatherHour $h) => $h->temp_c !== null && $h->temp_c >= $limits['heat_c']);
            if ($hot->isNotEmpty()) {
                $risks[] = ['kind' => WeatherAlertKind::Heat, 'local_date' => $date, ...$span($hot), 'value' => (float) $hot->max('temp_c'), 'threshold' => $limits['heat_c']];
            }
            $windy = $dayHours->filter(fn (WeatherHour $h) => ($h->gust_ms ?? $h->wind_ms) !== null && ($h->gust_ms ?? $h->wind_ms) >= $limits['wind_ms']);
            if ($windy->isNotEmpty()) {
                $risks[] = ['kind' => WeatherAlertKind::Wind, 'local_date' => $date, ...$span($windy),
                    'value' => (float) $windy->max(fn (WeatherHour $h) => $h->gust_ms ?? $h->wind_ms), 'threshold' => $limits['wind_ms']];
            }
            $rain = (float) $dayHours->sum('precip_mm');
            if ($rain >= $limits['rain_mm']) {
                $wet = $dayHours->filter(fn (WeatherHour $h) => ($h->precip_mm ?? 0) > 0);
                $risks[] = ['kind' => WeatherAlertKind::HeavyRain, 'local_date' => $date, ...$span($wet->isEmpty() ? $dayHours : $wet), 'value' => round($rain, 1), 'threshold' => $limits['rain_mm']];
            }
        }

        // Wet spells can run past midnight: count hours in a row across the whole forecast.
        $run = collect();
        $flush = function () use (&$run, &$risks, $limits, $tz): void {
            if ($run->count() >= $limits['humid_hours']) {
                $risks[] = [
                    'kind' => WeatherAlertKind::DiseaseRisk,
                    'local_date' => $run->first()->time->setTimezone($tz)->toDateString(),
                    'starts_at' => $run->first()->time->toDateTimeString(),
                    'ends_at' => $run->last()->time->copy()->addHour()->toDateTimeString(),
                    'value' => (float) $run->count(),
                    'threshold' => $limits['humid_hours'],
                ];
            }
            $run = collect();
        };
        $previous = null;
        foreach ($hours->where('period_hours', 1) as $hour) {
            $continues = $previous !== null && $previous->time->diffInHours($hour->time) == 1;
            if (! $continues) {
                $flush();
            }
            if (Agro::leafWet($hour->temp_c, $hour->humidity, $hour->precip_mm)) {
                $run->push($hour);
            } else {
                $flush();
            }
            $previous = $hour;
        }
        $flush();

        // One disease-risk alert per day: keep the longest spell.
        $risks = collect($risks)->groupBy(fn ($r) => $r['kind']->value.'|'.$r['local_date'])
            ->map(fn (Collection $g) => $g->sortByDesc('value')->first())->values()->all();

        return $risks;
    }

    /** @param  Collection<int, WeatherAlert>  $alerts */
    private function notify(Farm $farm, Collection $alerts): void
    {
        $managers = $this->managers($farm);
        if ($managers->isNotEmpty()) {
            Notification::send($managers, new WeatherAlertsRaised($farm->id, $alerts->pluck('id')->all()));
        }
        $disease = $alerts->filter(fn (WeatherAlert $a) => $a->kind->forDoctors());
        $doctors = app(HealthCases::class)->doctors($farm)->reject(fn (User $u) => $managers->contains('id', $u->id));
        if ($disease->isNotEmpty() && $doctors->isNotEmpty()) {
            Notification::send($doctors, new WeatherAlertsRaised($farm->id, $disease->pluck('id')->all()));
        }
        WeatherAlert::query()->withoutGlobalScopes()->whereIn('id', $alerts->pluck('id'))->update(['notified_at' => now()]);
    }

    /**
     * Owners and farm managers who can open the farm.
     *
     * @return Collection<int, User>
     */
    public function managers(Farm $farm): Collection
    {
        /** @var Organization $organization */
        $organization = Organization::query()->findOrFail($farm->organization_id);

        return $organization->users()->where('users.is_active', true)->get()
            ->filter(fn (User $user) => $this->access->can($user, $organization, Permission::FarmsManage) && $this->access->canAccessFarm($user, $farm))
            ->values();
    }
}
