<?php

namespace App\Support\Filament;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Members see the farms they work on, and what belongs to those farms or to the whole
 * organization. The doctor and engineer panels reuse the organization panel's pages, but only
 * for farms with that panel's add-on.
 */
class PanelFarms
{
    /** The add-on a farm needs to appear in the current panel, if any. */
    public static function requiredFeature(): ?FeatureCode
    {
        return match (filament()->getCurrentPanel()?->getId()) {
            'doctor' => FeatureCode::AgriDoctor,
            'engineer' => FeatureCode::AgriEngineer,
            default => null,
        };
    }

    public static function includes(Farm $farm): bool
    {
        $feature = self::requiredFeature();

        return $feature === null || app(Entitlements::class)->enabled($farm, $feature);
    }

    /**
     * Limits records to the panel's farms, plus those shared by the whole organization
     * (no farm). Leaves the platform's own panel alone.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function limit(Builder $query, string $column = 'farm_id'): Builder
    {
        if (! tenancy()->initialized) {
            return $query;
        }
        // What belonged to a farm that was deleted stays in the organization panel's lists.
        $ids = self::ids(withTrashed: self::requiredFeature() === null);

        return $query->where(fn (Builder $q) => $q->whereNull($column)->orWhereIn($column, $ids));
    }

    /** @return list<string> the farms of the organization this person can open in this panel */
    public static function ids(bool $withTrashed = false): array
    {
        $user = auth()->user();
        $access = app(AccessManager::class);

        return $user instanceof User ? Farm::query()->when($withTrashed, fn (Builder $q) => $q->withTrashed())->get()
            ->filter(fn (Farm $farm) => $access->canOpenFarm($user, $farm) && self::includes($farm))->modelKeys() : [];
    }
}
