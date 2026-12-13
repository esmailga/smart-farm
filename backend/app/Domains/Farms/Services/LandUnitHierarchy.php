<?php

namespace App\Domains\Farms\Services;

use App\Domains\Farms\Exceptions\InvalidLandUnitException;
use App\Domains\Farms\Models\LandUnit;
use Illuminate\Support\Collection;

class LandUnitHierarchy
{
    /** A parent must be on the same farm and must not be the unit itself or one of its descendants. */
    public function assertValidParent(LandUnit $unit): void
    {
        if ($unit->parent_id === null) {
            return;
        }

        $parents = LandUnit::query()->withoutGlobalScopes()
            ->where('farm_id', $unit->farm_id)
            ->whereNull('deleted_at')
            ->pluck('parent_id', 'id');

        if (! $parents->has($unit->parent_id)) {
            throw InvalidLandUnitException::otherFarm('parent_id');
        }

        if (! $unit->exists) {
            return;
        }

        $current = $unit->parent_id;
        $seen = [];
        while ($current !== null && ! isset($seen[$current])) {
            if ($current === $unit->getKey()) {
                throw InvalidLandUnitException::cycle();
            }
            $seen[$current] = true;
            $current = $parents->get($current);
        }
    }

    /**
     * Nested tree for the map sidebar.
     *
     * @param  Collection<int, LandUnit>  $units
     * @return list<array<string, mixed>>
     */
    public function tree(Collection $units, ?string $parentId = null): array
    {
        return $units
            ->filter(fn (LandUnit $u) => $u->parent_id === $parentId)
            ->sortBy([['sort', 'asc'], ['name', 'asc']])
            ->map(fn (LandUnit $u) => [
                'id' => $u->id,
                'children' => $this->tree($units, $u->id),
            ])
            ->values()
            ->all();
    }

    /**
     * The unit and every unit below it.
     *
     * @return list<string>
     */
    public function descendantIds(LandUnit $unit): array
    {
        $children = LandUnit::query()->withoutGlobalScopes()
            ->where('farm_id', $unit->farm_id)->whereNull('deleted_at')
            ->get(['id', 'parent_id'])->groupBy('parent_id');

        $ids = [];
        $queue = [$unit->getKey()];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (in_array($id, $ids, true)) {
                continue;
            }
            $ids[] = $id;
            foreach ($children->get($id, collect()) as $child) {
                $queue[] = $child->id;
            }
        }

        return $ids;
    }
}
