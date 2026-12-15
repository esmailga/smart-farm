<?php

namespace App\Filament\Doctor\Widgets;

use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Filament\Org\Resources\HealthCaseResource;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Counts the doctor acts on: new cases, own cases, follow-ups due and overdue treatments. */
class WorkSummary extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $farms = array_keys(HealthCaseResource::visibleFarms());
        $cases = fn () => HealthCase::query()->whereIn('farm_id', $farms)->active();
        $userId = auth()->id();
        $prescriptions = Prescription::query()->whereIn('farm_id', $farms)->where('status', 'signed')->pluck('id');

        return [
            Stat::make(__('app.doctor_stats.new_cases'), $cases()->where('status', CaseStatus::Open->value)->whereNull('assigned_to')->count())
                ->color('danger')->url(HealthCaseResource::getUrl('index')),
            Stat::make(__('app.doctor_stats.my_cases'), $cases()->where('assigned_to', $userId)->count())->color('primary'),
            Stat::make(__('app.doctor_stats.follow_ups_due'), Task::query()->whereIn('farm_id', $farms)->where('kind', TaskKind::FollowUp->value)
                ->where('status', TaskStatus::Open->value)->where('due_on', '<=', now()->addDays(7)->toDateString())
                ->whereHas('assignees', fn ($q) => $q->where('user_id', $userId))->count())->color('warning'),
            Stat::make(__('app.doctor_stats.late_treatments'), PrescriptionApplication::query()->whereIn('prescription_id', $prescriptions)
                ->where('status', ApplicationStatus::Pending->value)->where('due_on', '<', now()->toDateString())->count())->color('danger'),
        ];
    }
}
