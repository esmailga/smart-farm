<?php

namespace App\Http\Controllers\Farms;

use App\Domains\Farms\Enums\StemRemovalReason;
use App\Domains\Farms\Enums\StemRole;
use App\Domains\Farms\Enums\StemStage;
use App\Domains\Farms\Enums\SuckerType;
use App\Domains\Farms\Models\Desuckering;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Farms\Services\PlantPlacement;
use App\Domains\Farms\Services\PlantStems;
use App\Domains\Tasks\Enums\TaskKind;
use App\Domains\Tasks\Models\Task;
use App\Domains\Tasks\Services\TaskBoard;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Stems of banana mats (add a sucker, bunch, take off) and desuckering rounds. */
class PlantStemController extends Controller
{
    public function __construct(private readonly PlantStems $stems) {}

    public function store(Request $request, Farm $farm, Plant $plant): JsonResponse
    {
        Gate::authorize('record', [PlantStem::class, $farm]);
        abort_unless($plant->farm_id === $farm->id, 404);

        $data = $request->validate([
            ...$this->rules(),
            'role' => ['nullable', Rule::enum(StemRole::class)],
        ]);
        $this->stems->add($plant, $data, $request->user());

        return response()->json(['stems' => self::data($farm, $plant)], 201);
    }

    public function update(Request $request, Farm $farm, PlantStem $stem): JsonResponse
    {
        Gate::authorize('record', [PlantStem::class, $farm]);
        abort_unless($stem->farm_id === $farm->id, 404);

        $data = $request->validate([
            ...$this->rules(),
            'role' => ['sometimes', 'nullable', Rule::enum(StemRole::class)],
        ]);
        $this->stems->update($stem, $data);

        return response()->json(['stems' => self::data($farm, Plant::query()->findOrFail($stem->plant_id))]);
    }

    public function remove(Request $request, Farm $farm, PlantStem $stem): JsonResponse
    {
        Gate::authorize('record', [PlantStem::class, $farm]);
        abort_unless($stem->farm_id === $farm->id, 404);

        $data = $request->validate([
            'reason' => ['required', Rule::enum(StemRemovalReason::class)->except([StemRemovalReason::Harvested])],
            'removed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today($farm)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $this->stems->remove($stem, StemRemovalReason::from($data['reason']), $data['removed_on'], $data['notes'] ?? null);

        return response()->json(['stems' => self::data($farm, Plant::query()->findOrFail($stem->plant_id))]);
    }

    public function restore(Farm $farm, PlantStem $stem): JsonResponse
    {
        Gate::authorize('record', [PlantStem::class, $farm]);
        abort_unless($stem->farm_id === $farm->id, 404);
        $this->stems->restore($stem);

        return response()->json(['stems' => self::data($farm, Plant::query()->findOrFail($stem->plant_id))]);
    }

    public function undoMoveUp(Farm $farm, Plant $plant): JsonResponse
    {
        Gate::authorize('record', [PlantStem::class, $farm]);
        abort_unless($plant->farm_id === $farm->id, 404);
        $this->stems->undoMoveUp($plant);

        return response()->json(['stems' => self::data($farm, $plant)]);
    }

    /** A desuckering round on one mat or on many mats picked on the map, with an optional next round as a task. */
    public function desucker(Request $request, Farm $farm, TaskBoard $board): JsonResponse
    {
        Gate::authorize('record', [PlantStem::class, $farm]);

        $data = $request->validate([
            'plant_ids' => ['required', 'array', 'min:1', 'max:'.PlantPlacement::MAX_BATCH],
            'plant_ids.*' => ['uuid'],
            'done_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today($farm)],
            'removed_count' => ['nullable', 'integer', 'min:0', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'next_in_days' => ['nullable', 'integer', 'min:7', 'max:180'],
            'land_unit_id' => ['nullable', 'uuid'],
            'assignees' => ['nullable', 'array', 'max:200'],
            'assignees.*' => ['uuid'],
        ]);
        if (! empty($data['next_in_days'])) {
            Gate::authorize('manageFarm', [Task::class, $farm]);
        }

        $records = $this->stems->desucker($farm, array_values(array_unique($data['plant_ids'])), $data, $request->user());

        $task = null;
        if (! empty($data['next_in_days'])) {
            $task = $board->create($farm, $farm->organization_id, [
                'kind' => TaskKind::Desuckering,
                'title' => __('messages.desucker_task_title'),
                'description' => __('messages.desucker_task_description', ['count' => $records->count()]),
                'land_unit_id' => $data['land_unit_id'] ?? null,
                'due_on' => now(self::timezone($farm))->addDays((int) $data['next_in_days'])->toDateString(),
                'repeat_every_days' => (int) $data['next_in_days'],
            ], $data['assignees'] ?? [], $request->user());
        }

        return response()->json([
            'recorded' => $records->count(),
            'task' => $task ? ['id' => $task->id, 'due_on' => $task->due_on?->toDateString()] : null,
        ], 201);
    }

    /**
     * Stems of a mat for the plant card and the map panel. Null for crops that do not grow in mats.
     *
     * @return array<string, mixed>|null
     */
    public static function data(Farm $farm, Plant $plant): ?array
    {
        $service = app(PlantStems::class);
        $max = $service->maxStems($plant);
        if ($max === null) {
            return null;
        }

        // A crop switched to growing in mats after the plant was placed: start it with a mother stem.
        if (! PlantStem::query()->withTrashed()->where('plant_id', $plant->id)->exists()) {
            $service->seedMothers($farm, [$plant->id]);
        }

        $stems = PlantStem::query()->where('plant_id', $plant->id)->with('harvest')
            ->orderByRaw('removed_on IS NOT NULL')->orderByDesc('removed_on')->orderBy('number')->get();
        $standing = $stems->filter(fn (PlantStem $s) => $s->isStanding())
            ->sortBy(fn (PlantStem $s) => [$s->role?->rank() ?? 99, $s->number])->values();
        $gone = $stems->reject(fn (PlantStem $s) => $s->isStanding())->take(10)->values();
        $last = Desuckering::query()->where('plant_id', $plant->id)->orderByDesc('done_on')->orderByDesc('created_at')->first();

        return [
            'max' => $max,
            'standing' => $standing->map(fn (PlantStem $s) => self::row($farm, $s))->all(),
            'removed' => $gone->map(fn (PlantStem $s) => self::row($farm, $s))->all(),
            'can_undo' => $standing->contains(fn (PlantStem $s) => $s->previous_role !== null),
            'last_desuckering' => $last ? ['done_on' => $last->done_on->toDateString(), 'removed_count' => $last->removed_count] : null,
            'options' => [
                'roles' => collect(StemRole::cases())->map(fn (StemRole $r) => ['value' => $r->value, 'label' => $r->getLabel()])->all(),
                'stages' => collect(StemStage::cases())->reject(fn (StemStage $s) => $s === StemStage::Harvested)
                    ->map(fn (StemStage $s) => ['value' => $s->value, 'label' => $s->getLabel()])->values()->all(),
                'sucker_types' => collect(SuckerType::cases())->map(fn (SuckerType $t) => ['value' => $t->value, 'label' => $t->getLabel()])->all(),
                'removal_reasons' => collect(StemRemovalReason::cases())->reject(fn (StemRemovalReason $r) => $r === StemRemovalReason::Harvested)
                    ->map(fn (StemRemovalReason $r) => ['value' => $r->value, 'label' => $r->getLabel()])->values()->all(),
            ],
            'urls' => [
                'add' => route('farms.plants.stems.store', ['farm' => $farm, 'plant' => $plant->id]),
                'undo' => route('farms.plants.stems.undo', ['farm' => $farm, 'plant' => $plant->id]),
                'desucker' => route('farms.desuckerings.store', ['farm' => $farm]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function row(Farm $farm, PlantStem $s): array
    {
        return [
            'id' => $s->id,
            'number' => $s->number,
            'label' => $s->label(),
            'role' => $s->role?->value,
            'role_label' => $s->role?->getLabel(),
            'previous_role_label' => $s->previous_role?->getLabel(),
            'sucker_type' => $s->sucker_type?->value,
            'sucker_type_label' => $s->sucker_type?->getLabel(),
            'appeared_on' => $s->appeared_on?->toDateString(),
            'stage' => $s->stage->value,
            'stage_label' => $s->stage->getLabel(),
            'bunch_emerged_on' => $s->bunch_emerged_on?->toDateString(),
            'hands' => $s->hands,
            'fingers' => $s->fingers,
            'harvested_on' => $s->harvested_on?->toDateString(),
            'bunch_weight_kg' => $s->bunch_weight_kg !== null ? (float) $s->bunch_weight_kg : null,
            'harvest_cancelled' => $s->harvest?->cancelled_at !== null,
            'removed_on' => $s->removed_on?->toDateString(),
            'removal_reason' => $s->removal_reason?->value,
            'removal_reason_label' => $s->removal_reason?->getLabel(),
            'notes' => $s->notes,
            'urls' => [
                'update' => route('farms.stems.update', ['farm' => $farm, 'stem' => $s->id]),
                'remove' => route('farms.stems.remove', ['farm' => $farm, 'stem' => $s->id]),
                'restore' => route('farms.stems.restore', ['farm' => $farm, 'stem' => $s->id]),
            ],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        $today = self::today(request()->route('farm'));

        return [
            'sucker_type' => ['sometimes', 'nullable', Rule::enum(SuckerType::class)],
            'appeared_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'stage' => ['sometimes', 'required', Rule::enum(StemStage::class)->except([StemStage::Harvested])],
            'bunch_emerged_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'hands' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:30'],
            'fingers' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    private static function timezone(Farm $farm): string
    {
        return $farm->timezone ?: (string) config('app.timezone');
    }

    private static function today(Farm $farm): string
    {
        return now(self::timezone($farm))->toDateString();
    }
}
