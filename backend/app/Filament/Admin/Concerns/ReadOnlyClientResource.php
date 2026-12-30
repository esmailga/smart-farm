<?php

namespace App\Filament\Admin\Concerns;

use App\Domains\Farms\Models\Farm;
use App\Domains\Tenancy\Models\Organization;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Model;

/** Shared read-only guards and organization/farm filters for Admin client-data resources. */
trait ReadOnlyClientResource
{
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    protected static function organizationFilter(): SelectFilter
    {
        return SelectFilter::make('organization_id')
            ->label(__('resources.organization.singular'))
            ->searchable()
            ->options(fn () => Organization::query()->orderBy('name')->pluck('name', 'id')->all());
    }

    protected static function farmFilter(): SelectFilter
    {
        return SelectFilter::make('farm_id')
            ->label(__('fields.farm'))
            ->searchable()
            ->options(fn () => Farm::query()->withoutGlobalScopes()->whereNull('deleted_at')
                ->with('organization')->orderBy('name')->get()
                ->mapWithKeys(fn (Farm $farm) => [$farm->id => ($farm->organization?->name ? "{$farm->organization->name} · " : '').$farm->name])
                ->all());
    }
}
