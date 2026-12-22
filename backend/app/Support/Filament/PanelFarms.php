<?php

namespace App\Support\Filament;

use App\Domains\Access\Services\AccessManager;
use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Services\Entitlements;
use App\Domains\Farms\Models\Farm;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The doctor and engineer panels reuse the organization panel's pages, but only for farms
 * with that panel's add-on. Every other panel shows all the farms a person can open.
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
     * (no farm). Leaves the query alone in panels without a required add-on.
     *
     * @template TQuery of Builder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function limit(Builder $query, string $column = 'farm_id'): Builder
    {
        if (self::requiredFeature() === null) {
            return $query;
        }
        $user = auth()->user();
        $access = app(AccessManager::class);
        $ids = $user instanceof User ? Farm::query()->get()
            ->filter(fn (Farm $farm) => $access->canAccessFarm($user, $farm) && self::includes($farm))->modelKeys() : [];

        return $query->where(fn (Builder $q) => $q->whereNull($column)->orWhereIn($column, $ids));
    }
}
