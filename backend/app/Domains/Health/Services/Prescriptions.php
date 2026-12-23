<?php

namespace App\Domains\Health\Services;

use App\Domains\Farms\Enums\PlantStatus;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Health\Enums\ApplicationStatus;
use App\Domains\Health\Enums\CaseStatus;
use App\Domains\Health\Enums\PrescriptionStatus;
use App\Domains\Health\Models\HealthCase;
use App\Domains\Health\Models\Prescription;
use App\Domains\Health\Models\PrescriptionApplication;
use App\Domains\Health\Models\PrescriptionLine;
use App\Domains\Inventory\Enums\MovementType;
use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Inventory\Services\InventoryLedger;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Enums\TaskSource;
use App\Domains\Tasks\Enums\TaskStatus;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Domains\Weather\Services\WeatherSnapshot;
use App\Models\User;
use App\Support\LocalDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The life of a prescription: a draft is signed (name and time), which creates one task
 * per application and a follow-up task; recording an application takes the products out
 * of stock and starts the PHI / REI; a new version replaces a signed one.
 */
class Prescriptions
{
    public const MAX_APPLICATIONS = 12;

    public function __construct(
        private readonly TaskBoard $tasks,
        private readonly InventoryLedger $ledger,
        private readonly SafetyIntervals $safety,
        private readonly HealthCases $cases,
    ) {}

    /** A new draft for the case, or the draft it already has. */
    public function draft(HealthCase $case, User $by, ?string $diagnosisId = null): Prescription
    {
        $existing = Prescription::query()->where('health_case_id', $case->id)->where('status', PrescriptionStatus::Draft->value)->first();
        if ($existing) {
            return $existing;
        }

        return Prescription::query()->create([
            'organization_id' => $case->organization_id,
            'farm_id' => $case->farm_id,
            'health_case_id' => $case->id,
            'diagnosis_id' => $diagnosisId ?? $case->diagnoses()->where('status', '!=', 'ruled_out')
                ->orderByRaw("CASE WHEN status = 'confirmed' THEN 0 ELSE 1 END")->value('id'),
            'version' => (int) Prescription::query()->withTrashed()->where('health_case_id', $case->id)->max('version') + 1,
            'status' => PrescriptionStatus::Draft,
            'starts_on' => $this->farm($case->farm_id)->today()->toDateString(),
            'created_by' => $by->id,
        ]);
    }

    /** A draft copy of a signed prescription, to change it. */
    public function newVersion(Prescription $signed, User $by): Prescription
    {
        if ($signed->status !== PrescriptionStatus::Signed) {
            throw ValidationException::withMessages(['prescription' => __('messages.prescription_not_signed')]);
        }
        if (Prescription::query()->where('health_case_id', $signed->health_case_id)->where('status', PrescriptionStatus::Draft->value)->exists()) {
            throw ValidationException::withMessages(['prescription' => __('messages.prescription_draft_exists')]);
        }

        return DB::transaction(function () use ($signed, $by): Prescription {
            $copy = $signed->replicate(['signed_by', 'signed_name', 'signed_at', 'sync_version']);
            $copy->fill([
                'version' => (int) Prescription::query()->withTrashed()->where('health_case_id', $signed->health_case_id)->max('version') + 1,
                'supersedes_id' => $signed->id,
                'status' => PrescriptionStatus::Draft,
                'created_by' => $by->id,
                'starts_on' => max($this->farm($signed->farm_id)->today()->toDateString(), $signed->starts_on->toDateString()),
            ])->save();
            foreach ($signed->lines()->get() as $line) {
                $copy->lines()->create($line->only(['item_id', 'name', 'active_ingredient', 'dose', 'dose_unit', 'method', 'phi_days', 'rei_hours', 'notes', 'sort']));
            }

            return $copy;
        });
    }

    /**
     * Signs a draft: the version becomes final, earlier versions are replaced and their
     * open applications cancelled, and the tasks are created.
     *
     * @param  list<string>  $assigneeIds  who does the applications
     */
    public function sign(Prescription $prescription, User $by, array $assigneeIds = []): Prescription
    {
        if ($prescription->status !== PrescriptionStatus::Draft) {
            throw ValidationException::withMessages(['prescription' => __('messages.prescription_not_draft')]);
        }
        $lines = $prescription->lines()->get();
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages(['lines' => __('messages.prescription_needs_lines')]);
        }
        if ($prescription->applications < 1 || $prescription->applications > self::MAX_APPLICATIONS
            || ($prescription->applications > 1 && $prescription->interval_days < 1)) {
            throw ValidationException::withMessages(['applications' => __('messages.prescription_bad_schedule')]);
        }
        /** @var HealthCase $case */
        $case = HealthCase::query()->withoutGlobalScopes()->findOrFail($prescription->health_case_id);
        if (! $case->status->isActive()) {
            throw ValidationException::withMessages(['prescription' => __('messages.case_is_closed')]);
        }
        $farm = $this->farm($case->farm_id);
        $items = InventoryItem::query()->withoutGlobalScopes()->where('organization_id', $case->organization_id)
            ->whereIn('id', $lines->pluck('item_id')->filter())->get()->keyBy('id');

        return DB::transaction(function () use ($prescription, $by, $assigneeIds, $lines, $items, $case, $farm): Prescription {
            foreach ($lines as $line) {
                $item = $line->item_id ? $items->get($line->item_id) : null;
                if ($line->item_id && $item === null) {
                    throw ValidationException::withMessages(['lines' => __('messages.prescription_item_missing', ['name' => $line->name])]);
                }
                // The label's intervals apply unless the doctor set longer ones.
                $line->fill([
                    'phi_days' => $this->longest($line->phi_days, $item?->phi_days),
                    'rei_hours' => $this->longest($line->rei_hours, $item?->rei_hours),
                    'active_ingredient' => $line->active_ingredient ?: $item?->active_ingredient,
                ])->save();
            }

            $prescription->fill([
                'status' => PrescriptionStatus::Signed,
                'signed_by' => $by->id,
                'signed_name' => $by->name,
                'signed_at' => now(),
            ])->save();

            $replaced = Prescription::query()->where('health_case_id', $case->id)->where('id', '!=', $prescription->id)
                ->where('status', PrescriptionStatus::Signed->value)->get();
            foreach ($replaced as $old) {
                $old->update(['status' => PrescriptionStatus::Superseded]);
                $this->cancelPending($old);
            }

            $dates = $prescription->schedule();
            foreach ($dates as $i => $date) {
                $task = $this->tasks->create($farm, $case->organization_id, [
                    'text' => fn (): array => [
                        'title' => __('messages.task_treatment_title', ['case' => $case->reference(), 'n' => $i + 1, 'of' => count($dates)]),
                        'description' => $lines->map(fn (PrescriptionLine $l) => trim($l->name.' '.($l->doseLabel() ?? '')))->implode(' · '),
                    ],
                    'kind' => TaskKind::Treatment,
                    'land_unit_id' => $case->land_unit_id,
                    'due_on' => $date->toDateString(),
                    'health_case_id' => $case->id,
                ], $assigneeIds, $by, TaskSource::Prescription, "prescription:{$prescription->id}:".($i + 1));
                $prescription->applicationRuns()->create([
                    'sequence' => $i + 1, 'due_on' => $date->toDateString(), 'status' => ApplicationStatus::Pending, 'task_id' => $task->id,
                ]);
            }
            $this->followUp($prescription, $case, $farm, end($dates)->copy()->addDays($prescription->follow_up_days)->toDateString());

            $this->cases->advance($case, CaseStatus::Treating);
            $case->save();
            Plant::query()->withoutGlobalScopes()->whereIn('id', $case->plants()->pluck('plants.id'))
                ->where('status', PlantStatus::Healthy->value)->update(['status' => PlantStatus::UnderTreatment->value]);

            return $prescription;
        });
    }

    /**
     * Stops a signed prescription: open applications and their tasks are cancelled. When nothing
     * was applied yet there is nothing to follow up either, and the case and its plants go back to
     * how they were. Otherwise the doctor's follow-up stays.
     */
    public function cancel(Prescription $prescription): void
    {
        if (! in_array($prescription->status, [PrescriptionStatus::Signed, PrescriptionStatus::Draft], true)) {
            throw ValidationException::withMessages(['prescription' => __('messages.prescription_not_signed')]);
        }
        DB::transaction(function () use ($prescription): void {
            $signed = $prescription->status === PrescriptionStatus::Signed;
            $prescription->update(['status' => PrescriptionStatus::Cancelled]);
            $this->cancelPending($prescription);
            if (! $signed || $this->anythingApplied($prescription->health_case_id)) {
                return;
            }
            Task::query()->withoutGlobalScopes()->where('organization_id', $prescription->organization_id)
                ->where('source_key', "prescription_follow_up:{$prescription->health_case_id}")->where('status', TaskStatus::Open->value)
                ->update(['status' => TaskStatus::Cancelled]);
            $this->cases->treatmentCalledOff(HealthCase::query()->withoutGlobalScopes()->findOrFail($prescription->health_case_id));
        });
    }

    /**
     * Records an application: what was used comes out of one warehouse, the task is done
     * and the PHI / REI start.
     *
     * @param  array{applied_on: string, warehouse_id?: string|null, notes?: string|null, items?: array<string, array{quantity: numeric|string|null, unit: string}>}  $data
     */
    public function record(PrescriptionApplication $application, User $by, array $data): PrescriptionApplication
    {
        /** @var Prescription $prescription */
        $prescription = Prescription::query()->withoutGlobalScopes()->findOrFail($application->prescription_id);
        if ($application->status !== ApplicationStatus::Pending || $prescription->status !== PrescriptionStatus::Signed) {
            throw ValidationException::withMessages(['application' => __('messages.application_not_open')]);
        }
        /** @var HealthCase $case */
        $case = HealthCase::query()->withoutGlobalScopes()->findOrFail($prescription->health_case_id);
        $farm = $this->farm($case->farm_id);

        $appliedOn = CarbonImmutable::parse($data['applied_on'])->toDateString();
        $today = $farm->today()->toDateString();
        if ($appliedOn > $today) {
            throw ValidationException::withMessages(['applied_on' => __('messages.date_in_future')]);
        }
        // Nobody treats plants with a prescription that is not signed yet, and the safety waits count from this day.
        $signedOn = $prescription->signedOn($farm);
        if ($signedOn !== null && $appliedOn < $signedOn) {
            throw ValidationException::withMessages(['applied_on' => __('messages.application_before_signing', ['date' => CarbonImmutable::parse($signedOn)->translatedFormat('j F Y')])]);
        }
        $appliedAt = LocalDay::moment($appliedOn, $farm->timezone);

        $lines = $prescription->lines()->with('item')->get();
        $stocked = $lines->filter(fn (PrescriptionLine $l) => $l->item_id !== null);
        $warehouse = null;
        if ($stocked->isNotEmpty()) {
            $warehouse = Warehouse::query()->withoutGlobalScopes()->where('organization_id', $farm->organization_id)
                ->forFarm($farm->id)->where('is_active', true)->find($data['warehouse_id'] ?? null)
                ?? throw ValidationException::withMessages(['warehouse_id' => __('messages.warehouse_not_available')]);
        }

        return DB::transaction(function () use ($application, $by, $data, $prescription, $case, $farm, $appliedAt, $appliedOn, $today, $lines, $stocked, $warehouse): PrescriptionApplication {
            foreach ($stocked as $line) {
                $used = $data['items'][$line->id] ?? null;
                $quantity = $used['quantity'] ?? null;
                if ($quantity === null || $quantity === '' || ! is_numeric($quantity) || (float) $quantity <= 0) {
                    throw ValidationException::withMessages(["items.{$line->id}.quantity" => __('messages.application_needs_quantity', ['name' => $line->name])]);
                }
                $movement = $this->ledger->record($warehouse, $line->item, MovementType::Usage, [
                    'quantity' => $quantity,
                    'unit' => $used['unit'] ?? $line->item->default_unit,
                    'farm_id' => $farm->id,
                    'occurred_at' => $appliedAt,
                    'reference' => $prescription->reference($case),
                    'notes' => $farm->name,
                ], "items.{$line->id}.quantity");
                $application->items()->create([
                    'prescription_line_id' => $line->id, 'quantity' => $movement->quantity, 'unit' => $movement->unit, 'stock_movement_id' => $movement->id,
                ]);
            }

            $application->fill([
                'status' => ApplicationStatus::Done,
                'applied_at' => $appliedAt,
                'warehouse_id' => $warehouse?->id,
                'recorded_by' => $by->id,
                'notes' => $data['notes'] ?? null,
                'weather' => app(WeatherSnapshot::class)->at($farm, $appliedAt, $appliedOn !== $today),
            ])->save();

            $this->safety->record($farm, $appliedAt, $lines->max('phi_days'), $lines->max('rei_hours'),
                $lines->pluck('name')->all(), $case->land_unit_id, $case->plants()->pluck('plants.id')->all(),
                ['prescription_application_id' => $application->id]);

            $this->finishTask($application, $by);

            $open = $prescription->applicationRuns()->where('status', ApplicationStatus::Pending->value)->exists();
            if (! $open) {
                $prescription->update(['status' => PrescriptionStatus::Completed]);
                $this->cases->advance($case, CaseStatus::Monitoring);
                $case->save();
                Task::query()->withoutGlobalScopes()->where('organization_id', $case->organization_id)
                    ->where('source_key', "prescription_follow_up:{$case->id}")->where('status', TaskStatus::Open->value)
                    ->update(['due_on' => CarbonImmutable::parse($appliedOn)->addDays($prescription->follow_up_days)->toDateString()]);
            }

            return $application;
        });
    }

    /** One follow-up task per case for the doctor who signed, moved with each new version. */
    private function followUp(Prescription $prescription, HealthCase $case, Farm $farm, string $dueOn): void
    {
        $key = "prescription_follow_up:{$case->id}";
        $task = Task::query()->withoutGlobalScopes()->where('organization_id', $case->organization_id)->where('source_key', $key)->first();
        if ($task) {
            $task->update(['due_on' => $dueOn, 'status' => TaskStatus::Open, 'completed_at' => null]);
            $task->assignees()->update(['completed_at' => null]);
        } else {
            $task = $this->tasks->create($farm, $case->organization_id, [
                'text' => fn (): array => ['title' => __('messages.task_follow_up_title', ['case' => $case->reference()]), 'description' => null],
                'kind' => TaskKind::FollowUp,
                'land_unit_id' => $case->land_unit_id,
                'due_on' => $dueOn,
                'health_case_id' => $case->id,
            ], [], null, TaskSource::Prescription, $key);
        }
        $doctor = $prescription->signed_by;
        if ($doctor && ! $task->assignees()->where('user_id', $doctor)->exists()) {
            $task->assignees()->create(['user_id' => $doctor]);
        }
    }

    private function finishTask(PrescriptionApplication $application, User $by): void
    {
        $task = $application->task_id ? Task::query()->withoutGlobalScopes()->find($application->task_id) : null;
        if (! $task || $task->status !== TaskStatus::Open) {
            return;
        }
        $assignees = $task->assignees()->get();
        if ($assignees->isEmpty() || $assignees->contains('user_id', $by->id)) {
            $this->tasks->complete($task, $by);
            // One person records the whole application for the team.
            $task->assignees()->whereNull('completed_at')->update(['completed_at' => now()]);
        } else {
            $task->assignees()->whereNull('completed_at')->update(['completed_at' => now()]);
        }
        $this->tasks->refreshStatus($task);
    }

    /** Whether any version of the case's prescription was applied. */
    private function anythingApplied(string $caseId): bool
    {
        return PrescriptionApplication::query()->where('status', ApplicationStatus::Done->value)
            ->whereIn('prescription_id', Prescription::query()->withoutGlobalScopes()->where('health_case_id', $caseId)->select('id'))->exists();
    }

    private function cancelPending(Prescription $prescription): void
    {
        $pending = $prescription->applicationRuns()->where('status', ApplicationStatus::Pending->value)->get();
        foreach ($pending as $application) {
            $application->update(['status' => ApplicationStatus::Cancelled]);
            if ($application->task_id) {
                Task::query()->withoutGlobalScopes()->whereKey($application->task_id)->where('status', TaskStatus::Open->value)
                    ->update(['status' => TaskStatus::Cancelled]);
            }
        }
    }

    private function farm(string $id): Farm
    {
        return Farm::query()->withoutGlobalScopes()->findOrFail($id);
    }

    private function longest(?int $a, ?int $b): ?int
    {
        $max = max((int) $a, (int) $b);

        return $max > 0 ? $max : null;
    }
}
