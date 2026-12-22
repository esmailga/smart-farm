<?php

namespace App\Domains\Analytics\Services;

use App\Domains\Analytics\Models\AnalyticsReport;
use App\Domains\Analytics\Notifications\ReportReady;
use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Emails saved reports on Sundays (weekly) or the first of the month (monthly). */
class ScheduledReports
{
    public function __construct(private readonly AnalyticsAccess $access) {}

    /** @return int reports sent */
    public function send(): int
    {
        $sent = 0;
        foreach (AnalyticsReport::query()->withoutGlobalScopes()->whereNotNull('schedule')->get() as $report) {
            $farm = Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('is_active', true)->find($report->farm_id);
            if ($farm === null || ! $this->due($report, $farm) || ! $this->access->advanced($farm)) {
                continue;
            }
            $people = $this->people($farm)->only($report->recipients);
            $people->each(fn (User $user) => $user->notify(new ReportReady($report->id)));
            // Marked even when nobody is left to send to, so it isn't tried again every day.
            $report->forceFill(['last_sent_at' => now()])->saveQuietly();
            $sent += (int) $people->isNotEmpty();
        }

        return $sent;
    }

    /** @return Collection<string, User> members who may open the farm's reports, by id */
    public function people(Farm $farm): Collection
    {
        $ids = DB::table('organization_user')->where('organization_id', $farm->organization_id)->where('status', 'active')->pluck('user_id');

        return Organization::query()->findOrFail($farm->organization_id)->run(fn () => User::query()->whereIn('id', $ids)->orderBy('name')->get()
            ->filter(fn (User $user) => in_array('reports', $this->access->tabs($user, $farm), true))->keyBy('id'));
    }

    /** Whether a sending day has come since the report was last sent, or since it was made. */
    private function due(AnalyticsReport $report, Farm $farm): bool
    {
        $timezone = $farm->timezone ?: config('app.timezone');
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $day = $report->schedule === 'monthly' ? $today->startOfMonth() : $today->startOfWeek(CarbonImmutable::SUNDAY);
        $since = CarbonImmutable::parse($report->last_sent_at ?? $report->created_at)->timezone($timezone);

        return $since->lt($day);
    }
}
