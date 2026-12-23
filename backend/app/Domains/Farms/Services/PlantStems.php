<?php

namespace App\Domains\Farms\Services;

use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Services\CropCatalogue;
use App\Domains\Farms\Enums\StemRemovalReason;
use App\Domains\Farms\Enums\StemRole;
use App\Domains\Farms\Enums\StemStage;
use App\Domains\Farms\Models\Desuckering;
use App\Domains\Farms\Models\Farm;
use App\Domains\Farms\Models\Plant;
use App\Domains\Farms\Models\PlantStem;
use App\Domains\Inventory\Models\Harvest;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Banana mats: one mapped plant (the mat) carries up to N stems at different ages.
 * Each stem bears one bunch and is then cut; when the mother leaves the mat the
 * others move up one place (daughter becomes mother...). The move can be undone.
 */
class PlantStems
{
    public const MIN_STEMS = 2;

    public const MAX_STEMS = 4;

    public function __construct(private readonly CropCatalogue $catalogue) {}

    /** Stems kept per mat for the plant's crop, or null when the crop does not grow in mats. */
    public function maxStems(Plant $plant): ?int
    {
        return $plant->crop_id === null ? null : $this->maxStemsOf($plant->organization_id, $plant->crop_id);
    }

    /** The same for a crop (root id) as one organization sees it. */
    public function maxStemsOf(string $organizationId, string $cropId): ?int
    {
        $max = $this->catalogue->byId($organizationId)->get($cropId)['max_stems'] ?? null;

        return $max === null ? null : (int) $max;
    }

    /**
     * After a crop starts to grow in mats: its plants already on the maps get their mother
     * stem. Organizations with their own copy of the crop follow that copy.
     */
    public function seedForCrop(Crop $crop): void
    {
        $this->catalogue->flush();
        Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->when($crop->organization_id, fn ($q, $id) => $q->where('organization_id', $id))
            ->whereExists(fn ($q) => $q->from('plants')->whereColumn('plants.farm_id', 'farms.id')
                ->where('plants.crop_id', $crop->rootId())->whereNull('plants.deleted_at'))
            ->chunkById(100, function (Collection $farms): void {
                foreach ($farms as $farm) {
                    $this->seedMothers($farm);
                    $this->catalogue->flush();
                }
            });
    }

    public function isMat(Plant $plant): bool
    {
        return $this->maxStems($plant) !== null;
    }

    /**
     * Gives each mat that has no stems yet one mother stem dated from its planting.
     * Runs after plants are added or their crop changes.
     *
     * @param  list<string>|null  $plantIds  null: every plant of the farm (or of the batch)
     * @param  string|null  $batchId  only plants placed by this grid or file import
     */
    public function seedMothers(Farm $farm, ?array $plantIds = null, ?string $batchId = null): int
    {
        if ($plantIds === []) {
            return 0;
        }
        $matCrops = collect($this->catalogue->options($farm->organization_id))
            ->filter(fn (array $c) => $c['max_stems'] !== null)->pluck('id')->all();
        if ($matCrops === []) {
            return 0;
        }

        $bindings = [$farm->id, ...$matCrops];
        $ids = '';
        if ($plantIds !== null) {
            $ids = ' AND p.id IN ('.implode(',', array_fill(0, count($plantIds), '?')).')';
            $bindings = [...$bindings, ...$plantIds];
        }
        if ($batchId !== null) {
            $ids .= ' AND p.import_batch_id = ?';
            $bindings[] = $batchId;
        }
        $crops = implode(',', array_fill(0, count($matCrops), '?'));

        return DB::affectingStatement(<<<SQL
            INSERT INTO plant_stems (id, organization_id, farm_id, plant_id, number, role, appeared_on, stage, created_by, created_at, updated_at, sync_version)
            SELECT gen_random_uuid(), p.organization_id, p.farm_id, p.id, 1, 'mother', p.planted_at, 'growing', ?, now(), now(), nextval('sync_version_seq')
            FROM plants p
            WHERE p.farm_id = ? AND p.deleted_at IS NULL AND p.crop_id IN ({$crops}){$ids}
              AND NOT EXISTS (SELECT 1 FROM plant_stems s WHERE s.plant_id = p.id)
            SQL, [auth()->id(), ...$bindings]);
    }

    /**
     * A new sucker kept on the mat. It takes the first free place (after the mother,
     * daughter...) unless a role is given.
     *
     * @param  array<string, mixed>  $data
     */
    public function add(Plant $plant, array $data, ?User $by): PlantStem
    {
        $max = $this->assertMat($plant);

        return DB::transaction(function () use ($plant, $data, $by, $max): PlantStem {
            Plant::query()->whereKey($plant->id)->lockForUpdate()->first();
            $standing = $this->standing($plant);
            if ($standing->count() >= $max) {
                throw ValidationException::withMessages(['stem' => __('messages.stem_limit', ['max' => $max])]);
            }

            $role = isset($data['role']) ? StemRole::from($data['role']) : $this->firstFreeRole($standing);
            if ($role !== null && $standing->contains(fn (PlantStem $s) => $s->role === $role)) {
                throw ValidationException::withMessages(['role' => __('messages.stem_role_taken', ['role' => $role->getLabel()])]);
            }

            return PlantStem::query()->create([
                ...$this->fields($data),
                'organization_id' => $plant->organization_id,
                'farm_id' => $plant->farm_id,
                'plant_id' => $plant->id,
                'number' => (int) PlantStem::query()->withTrashed()->where('plant_id', $plant->id)->max('number') + 1,
                'role' => $role,
                'created_by' => $by?->id,
            ]);
        });
    }

    /**
     * Changes a stem: its stage, bunch, sucker type or notes. A new role swaps places
     * with the stem that holds it.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(PlantStem $stem, array $data): PlantStem
    {
        if (! $stem->isStanding()) {
            throw ValidationException::withMessages(['stem' => __('messages.stem_removed')]);
        }

        return DB::transaction(function () use ($stem, $data): PlantStem {
            $fields = $this->fields($data);
            if (($fields['stage'] ?? null) === StemStage::Harvested->value) {
                throw ValidationException::withMessages(['stage' => __('messages.stem_harvest_through_harvest')]);
            }
            if (($fields['stage'] ?? null) === StemStage::BunchEmerged->value && empty($fields['bunch_emerged_on']) && $stem->bunch_emerged_on === null) {
                $fields['bunch_emerged_on'] = Farm::query()->withoutGlobalScopes()->findOrFail($stem->farm_id)->today()->toDateString();
            }

            if (array_key_exists('role', $data)) {
                $this->swapRole($stem, $data['role'] ? StemRole::from($data['role']) : null);
            }
            $stem->update($fields);

            return $stem->fresh();
        });
    }

    /** Takes a stem off the mat (cut out, died, blown over). The others move up when it was the mother. */
    public function remove(PlantStem $stem, StemRemovalReason $reason, string $on, ?string $notes = null): PlantStem
    {
        if (! $stem->isStanding()) {
            throw ValidationException::withMessages(['stem' => __('messages.stem_removed')]);
        }
        if ($reason === StemRemovalReason::Harvested) {
            throw ValidationException::withMessages(['reason' => __('messages.stem_harvest_through_harvest')]);
        }

        return DB::transaction(function () use ($stem, $reason, $on, $notes): PlantStem {
            $wasMother = $stem->role === StemRole::Mother;
            $stem->update([
                'removed_on' => $on,
                'removal_reason' => $reason,
                'notes' => $notes !== null && $notes !== '' ? trim(($stem->notes ? $stem->notes."\n" : '').$notes) : $stem->notes,
            ]);
            if ($wasMother) {
                $this->moveUp($this->plantOf($stem));
            }

            return $stem->fresh();
        });
    }

    /** Puts a stem taken off by mistake back on the mat, in a free place. */
    public function restore(PlantStem $stem): PlantStem
    {
        if ($stem->isStanding() || $stem->removal_reason === StemRemovalReason::Harvested) {
            throw ValidationException::withMessages(['stem' => __('messages.stem_cannot_restore')]);
        }

        return DB::transaction(function () use ($stem): PlantStem {
            $this->reopen($stem);

            return $stem->fresh();
        });
    }

    /**
     * Stems whose bunches a harvest took: they leave the mat (the pseudostem is cut)
     * and the others move up.
     *
     * @param  array<string, float|string|null>  $weights  stem id => bunch weight in kg
     */
    public function harvested(Harvest $harvest, array $weights): void
    {
        $stems = PlantStem::query()->whereIn('id', array_keys($weights))->standing()->get();
        foreach ($stems as $stem) {
            $wasMother = $stem->role === StemRole::Mother;
            $stem->update([
                'stage' => StemStage::Harvested,
                'harvested_on' => $harvest->harvested_on,
                'harvest_id' => $harvest->id,
                'bunch_weight_kg' => $weights[$stem->id] ?? null,
                'removed_on' => $harvest->harvested_on,
                'removal_reason' => StemRemovalReason::Harvested,
            ]);
            if ($wasMother) {
                $this->moveUp($this->plantOf($stem));
            }
        }
    }

    /** A cancelled harvest puts its stems back on their mats, ready to pick. */
    public function harvestCancelled(Harvest $harvest): void
    {
        PlantStem::query()->where('harvest_id', $harvest->id)->get()->each(function (PlantStem $stem): void {
            $stem->update(['harvest_id' => null, 'harvested_on' => null, 'bunch_weight_kg' => null, 'stage' => StemStage::Ready]);
            // The mother comes back: the stems that moved up when she was cut go back to their places.
            if ($stem->role === StemRole::Mother && $this->standing($this->plantOf($stem))->contains(fn (PlantStem $s) => $s->previous_role !== null)) {
                $this->undoMoveUp($this->plantOf($stem));
            }
            $this->reopen($stem);
        });
    }

    /**
     * Checks stems chosen for a harvest: standing, on the harvested plants, of this farm.
     *
     * @param  list<array{id: string, bunch_weight_kg?: float|string|null}>  $stems
     * @param  list<string>  $plantIds
     * @return array<string, float|string|null> stem id => bunch weight
     */
    public function forHarvest(Farm $farm, array $stems, array $plantIds): array
    {
        $ids = array_column($stems, 'id');
        $found = PlantStem::query()->where('farm_id', $farm->id)->whereIn('id', $ids)->standing()->get()->keyBy('id');
        foreach ($stems as $i => $row) {
            $stem = $found->get($row['id']);
            if ($stem === null || ! in_array($stem->plant_id, $plantIds, true)) {
                throw ValidationException::withMessages(["stems.$i.id" => __('messages.stem_not_on_plants')]);
            }
        }

        return collect($stems)->mapWithKeys(fn (array $r) => [$r['id'] => $r['bunch_weight_kg'] ?? null])->all();
    }

    /**
     * For a harvest of many mats at once: on each mat, the stem carrying the bunch
     * (a ripe one first, then the oldest).
     *
     * @param  list<string>  $plantIds
     * @return array<string, null> stem id => no weight
     */
    public function bunchStems(Farm $farm, array $plantIds): array
    {
        $picked = [];
        foreach (array_chunk($plantIds, 1000) as $chunk) {
            PlantStem::query()->where('farm_id', $farm->id)->whereIn('plant_id', $chunk)->standing()
                ->whereIn('stage', [StemStage::Ready, StemStage::BunchEmerged])->get()
                ->groupBy('plant_id')
                ->each(function (Collection $stems) use (&$picked): void {
                    $stem = $stems->sortBy(fn (PlantStem $s) => [$s->stage === StemStage::Ready ? 0 : 1, $s->role?->rank() ?? 99, $s->number])->first();
                    $picked[$stem->id] = null;
                });
        }

        return $picked;
    }

    /**
     * Records a desuckering round on mats: one record per mat.
     *
     * @param  list<string>  $plantIds
     * @param  array{done_on: string, removed_count?: int|null, notes?: string|null}  $data
     * @return Collection<int, Desuckering>
     */
    public function desucker(Farm $farm, array $plantIds, array $data, ?User $by): Collection
    {
        $plants = Plant::query()->where('farm_id', $farm->id)->whereIn('id', $plantIds)->get();
        $mats = $plants->filter(fn (Plant $p) => $this->isMat($p));
        if ($mats->isEmpty()) {
            throw ValidationException::withMessages(['plant_ids' => __('messages.desucker_no_mats')]);
        }

        return DB::transaction(fn () => $mats->map(fn (Plant $plant) => Desuckering::query()->create([
            'organization_id' => $plant->organization_id,
            'farm_id' => $farm->id,
            'plant_id' => $plant->id,
            'done_on' => $data['done_on'],
            'removed_count' => $data['removed_count'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $by?->id,
        ]))->values());
    }

    /**
     * Undoes the last automatic move up on a mat: each stem goes back to the place it had.
     */
    public function undoMoveUp(Plant $plant): void
    {
        DB::transaction(function () use ($plant): void {
            $moved = $this->standing($plant)->filter(fn (PlantStem $s) => $s->previous_role !== null);
            if ($moved->isEmpty()) {
                throw ValidationException::withMessages(['stem' => __('messages.stem_nothing_to_undo')]);
            }
            // Clear the places first so the one-role-per-mat index never sees two mothers.
            $moved->each(fn (PlantStem $s) => $s->update(['role' => null]));
            foreach ($moved as $stem) {
                $stem->update(['role' => $stem->previous_role, 'previous_role' => null]);
            }
        });
    }

    /**
     * What happened to the stems of some plants, for their history: stems coming up, bunches
     * emerging, stems cut or lost, and desuckering rounds.
     *
     * @param  list<string>  $plantIds
     * @return Collection<int, array{id: string, kind: string, plant_id: string, date: string, at: string, by: string|null, text: string, body: string|null}>
     */
    public function events(array $plantIds): Collection
    {
        $entries = collect();
        $stems = PlantStem::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('plant_id', $plantIds)->with('creator')->get();
        $make = fn (PlantStem $stem, string $kind, CarbonInterface $on, string $text, ?string $body = null) => [
            'id' => 'stem-'.$kind.'-'.$stem->id,
            'kind' => $kind,
            'plant_id' => $stem->plant_id,
            'date' => $on->toDateString(),
            'at' => $stem->created_at?->toIso8601String() ?? '',
            'by' => $kind === 'added' ? $stem->creator?->name : null,
            'text' => $text,
            'body' => $body,
        ];

        foreach ($stems as $stem) {
            $name = __('messages.stem_number', ['number' => $stem->number]);
            $added = $stem->appeared_on ?? $stem->created_at;
            if ($added !== null) {
                $entries->push($make($stem, 'added', $added, $stem->sucker_type
                    ? __('messages.stem_history_added_type', ['stem' => $name, 'type' => $stem->sucker_type->getLabel()])
                    : __('messages.stem_history_added', ['stem' => $name]), $stem->notes));
            }
            if ($stem->bunch_emerged_on !== null) {
                $entries->push($make($stem, 'bunch', $stem->bunch_emerged_on, $stem->hands
                    ? __('messages.stem_history_bunch_hands', ['stem' => $name, 'hands' => $stem->hands])
                    : __('messages.stem_history_bunch', ['stem' => $name])));
            }
            if ($stem->removed_on !== null && $stem->removal_reason !== null) {
                $entries->push($make($stem, 'removed', $stem->removed_on, $stem->removal_reason === StemRemovalReason::Harvested
                    ? ($stem->bunch_weight_kg !== null
                        ? __('messages.stem_history_harvested_kg', ['stem' => $name, 'kg' => (float) $stem->bunch_weight_kg])
                        : __('messages.stem_history_harvested', ['stem' => $name]))
                    : __('messages.stem_history_removed', ['stem' => $name, 'reason' => $stem->removal_reason->getLabel()])));
            }
        }

        Desuckering::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereIn('plant_id', $plantIds)->with('creator')->get()
            ->each(fn (Desuckering $d) => $entries->push([
                'id' => 'desucker-'.$d->id,
                'kind' => 'desuckering',
                'plant_id' => $d->plant_id,
                'date' => $d->done_on->toDateString(),
                'at' => $d->created_at?->toIso8601String() ?? '',
                'by' => $d->creator?->name,
                'text' => $d->removed_count !== null
                    ? __('messages.desucker_history_count', ['count' => $d->removed_count])
                    : __('messages.desucker_history'),
                'body' => $d->notes,
            ]));

        return $entries;
    }

    /**
     * Summary of a mat for the map and the plant card.
     *
     * @return array{max: int, standing: int, with_bunch: int}|null
     */
    public function summary(Plant $plant): ?array
    {
        $max = $this->maxStems($plant);
        if ($max === null) {
            return null;
        }
        $standing = $this->standing($plant);

        return [
            'max' => $max,
            'standing' => $standing->count(),
            'with_bunch' => $standing->filter(fn (PlantStem $s) => in_array($s->stage, [StemStage::BunchEmerged, StemStage::Ready], true))->count(),
        ];
    }

    /**
     * Moves the standing stems up one place each, after the mother left the mat.
     * Each stem remembers its old place so the move can be undone.
     */
    private function moveUp(Plant $plant): void
    {
        $standing = $this->standing($plant)->sortBy(fn (PlantStem $s) => [$s->role?->rank() ?? 99, $s->number])->values();
        if ($standing->isEmpty() || $standing->contains(fn (PlantStem $s) => $s->role === StemRole::Mother)) {
            return;
        }

        // Clear the places first so the one-role-per-mat index never sees two mothers.
        $old = [];
        foreach ($standing as $stem) {
            $old[$stem->id] = $stem->role;
            $stem->update(['role' => null]);
        }
        $roles = StemRole::cases();
        foreach ($standing as $i => $stem) {
            $stem->update(['previous_role' => $old[$stem->id], 'role' => $roles[$i] ?? null]);
        }
    }

    /** Brings a stem back to the mat in its old place if free, else the first free one. */
    private function reopen(PlantStem $stem): void
    {
        $standing = $this->standing($this->plantOf($stem));
        $taken = fn (?StemRole $role) => $role !== null && $standing->contains(fn (PlantStem $s) => $s->role === $role);
        $role = $taken($stem->role) ? $this->firstFreeRole($standing) : $stem->role;

        $stem->update(['removed_on' => null, 'removal_reason' => null, 'role' => $role]);
    }

    private function swapRole(PlantStem $stem, ?StemRole $role): void
    {
        if ($role === $stem->role) {
            return;
        }
        $holder = $role === null ? null : $this->standing($this->plantOf($stem))->first(fn (PlantStem $s) => $s->role === $role && $s->id !== $stem->id);
        $old = $stem->role;
        if ($holder !== null) {
            $holder->update(['role' => null]);
        }
        $stem->update(['role' => $role, 'previous_role' => null]);
        $holder?->update(['role' => $old, 'previous_role' => null]);
    }

    /** @param  Collection<int, PlantStem>  $standing */
    private function firstFreeRole(Collection $standing): ?StemRole
    {
        foreach (StemRole::cases() as $role) {
            if (! $standing->contains(fn (PlantStem $s) => $s->role === $role)) {
                return $role;
            }
        }

        return null;
    }

    /** @return Collection<int, PlantStem> */
    private function standing(Plant $plant): Collection
    {
        return PlantStem::query()->where('plant_id', $plant->id)->standing()->orderBy('number')->get();
    }

    private function plantOf(PlantStem $stem): Plant
    {
        return Plant::query()->withoutGlobalScopes()->findOrFail($stem->plant_id);
    }

    private function assertMat(Plant $plant): int
    {
        $max = $this->maxStems($plant);
        if ($max === null) {
            throw ValidationException::withMessages(['stem' => __('messages.stem_not_mat')]);
        }

        return $max;
    }

    /**
     * The stem fields a form may set.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data): array
    {
        $fields = array_intersect_key($data, array_flip([
            'sucker_type', 'appeared_on', 'stage', 'bunch_emerged_on', 'hands', 'fingers', 'notes',
        ]));
        if (isset($fields['stage']) && $fields['stage'] instanceof StemStage) {
            $fields['stage'] = $fields['stage']->value;
        }

        return $fields;
    }
}
