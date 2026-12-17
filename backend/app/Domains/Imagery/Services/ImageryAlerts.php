<?php

namespace App\Domains\Imagery\Services;

use App\Domains\Farms\Models\Farm;
use App\Domains\Health\Services\HealthCases;
use App\Domains\Imagery\Models\ImageryAlert;
use App\Domains\Imagery\Models\ImageryStat;
use App\Domains\Imagery\Notifications\ImageryAlertsRaised;
use App\Domains\Weather\Services\WeatherAlerts;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Raises an alert when an area's NDVI in a new clear scene is more than 15 % below
 * the average of its clear scenes in the previous 60 days. Owners and managers are
 * told, and so are the farm's doctors, who can open a health case for the area.
 */
class ImageryAlerts
{
    /** @return Collection<int, ImageryAlert> alerts raised now */
    public function evaluate(Farm $farm): Collection
    {
        $config = config('imagery.alert');
        $today = CarbonImmutable::now($farm->timezone ?: 'Asia/Aden')->startOfDay();
        $recent = ImageryStat::query()->withoutGlobalScopes()
            ->where('farm_id', $farm->id)->where('index', $config['index'])
            ->where('acquired_on', '>=', $today->subDays((int) $config['recent_days'])->toDateString())
            ->whereNotExists(fn ($q) => $q->from('imagery_alerts')
                ->whereColumn('imagery_alerts.land_unit_id', 'imagery_stats.land_unit_id')
                ->whereColumn('imagery_alerts.imagery_scene_id', 'imagery_stats.imagery_scene_id')
                ->whereColumn('imagery_alerts.index', 'imagery_stats.index'))
            ->orderBy('acquired_on')->get();

        $raised = collect();
        foreach ($recent as $stat) {
            $earlier = ImageryStat::query()->withoutGlobalScopes()
                ->where('land_unit_id', $stat->land_unit_id)->where('index', $stat->index)
                ->where('acquired_on', '<', $stat->acquired_on->toDateString())
                ->where('acquired_on', '>=', $stat->acquired_on->copy()->subDays((int) $config['baseline_days'])->toDateString())
                ->pluck('mean');
            if ($earlier->count() < (int) $config['min_baseline_scenes']) {
                continue;
            }
            $baseline = (float) $earlier->avg();
            if ($baseline < (float) $config['min_baseline']) {
                continue;
            }
            $drop = ($baseline - $stat->mean) / $baseline * 100;
            if ($drop <= (float) $config['drop_pct']) {
                continue;
            }
            $raised->push(ImageryAlert::query()->withoutGlobalScopes()->create([
                'organization_id' => $farm->organization_id, 'farm_id' => $farm->id,
                'land_unit_id' => $stat->land_unit_id, 'imagery_scene_id' => $stat->imagery_scene_id,
                'acquired_on' => $stat->acquired_on, 'index' => $stat->index,
                'value' => $stat->mean, 'baseline' => round($baseline, 4), 'drop_pct' => round($drop, 2),
            ]));
        }

        if ($raised->isNotEmpty()) {
            $this->notify($farm, $raised);
        }

        return $raised;
    }

    /** @param  Collection<int, ImageryAlert>  $alerts */
    private function notify(Farm $farm, Collection $alerts): void
    {
        $ids = $alerts->pluck('id')->all();
        $managers = app(WeatherAlerts::class)->managers($farm);
        $doctors = app(HealthCases::class)->doctors($farm)->reject(fn (User $u) => $managers->contains('id', $u->id));
        $people = $managers->concat($doctors);
        if ($people->isNotEmpty()) {
            Notification::send($people, new ImageryAlertsRaised($farm->id, $ids));
        }
        ImageryAlert::query()->withoutGlobalScopes()->whereIn('id', $ids)->update(['notified_at' => now()]);
    }
}
