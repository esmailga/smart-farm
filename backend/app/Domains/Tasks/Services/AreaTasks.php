<?php

namespace App\Domains\Tasks\Services;

use App\Domains\Farms\Models\LandUnit;
use App\Domains\Harvest\Enums\HarvestPlanStatus;
use App\Domains\Harvest\Models\HarvestPlan;
use App\Domains\Health\Enums\CaseTarget;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Health\Services\Prescriptions;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use Illuminate\Database\Eloquent\Builder;

/** What happens to the open tasks of an area when the area is deleted. */
class AreaTasks
{
    /** How many open tasks deleting the area cancels. */
    public function count(LandUnit $unit): int
    {
        return $this->ofArea($unit)->count();
    }

    /**
     * Cancels the area's open tasks, with the treatments and harvest plans they belong to. Work on
     * chosen plants goes on: the plants move up to the area above, and their tasks with them.
     */
    public function areaDeleted(LandUnit $unit): void
    {
        $tasks = $this->ofArea($unit)->get();
        $prescriptionIds = PrescriptionApplication::query()->whereIn('task_id', $tasks->modelKeys())->pluck('prescription_id')->unique();
        Prescription::query()->withoutGlobalScopes()->whereIn('id', $prescriptionIds)->where('status', PrescriptionStatus::Signed->value)->get()
            ->each(fn (Prescription $prescription) => app(Prescriptions::class)->cancel($prescription));
        HarvestPlan::query()->withoutGlobalScopes()->whereIn('task_id', $tasks->modelKeys())->where('status', HarvestPlanStatus::Planned->value)->get()
            ->each(fn (HarvestPlan $plan) => $plan->update(['status' => HarvestPlanStatus::Cancelled]));
        $this->ofArea($unit)->get()->each(fn (Task $task) => $task->update(['status' => TaskStatus::Cancelled]));

        $this->open($unit)->get()->each(fn (Task $task) => $task->update(['land_unit_id' => $unit->parent_id]));
    }

    /** @return Builder<Task> */
    private function ofArea(LandUnit $unit): Builder
    {
        $onPlants = HealthCase::query()->withoutGlobalScopes()->where('farm_id', $unit->farm_id)->where('target', CaseTarget::Plants->value)->select('id');

        return $this->open($unit)->where(fn (Builder $q) => $q->whereNull('health_case_id')->orWhereNotIn('health_case_id', $onPlants));
    }

    /** @return Builder<Task> */
    private function open(LandUnit $unit): Builder
    {
        return Task::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('organization_id', $unit->organization_id)
            ->where('land_unit_id', $unit->id)->where('status', TaskStatus::Open->value);
    }
}
