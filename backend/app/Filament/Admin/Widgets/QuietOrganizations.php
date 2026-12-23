<?php

namespace App\Filament\Admin\Widgets;

use App\Domains\Billing\Services\PlatformAnalytics;
use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\OrganizationResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Customers who may be about to leave: nobody of theirs has used the platform lately. */
class QuietOrganizations extends TableWidget
{
    protected static bool $isLazy = false;

    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('app.home.quiet', ['days' => PlatformAnalytics::QUIET_DAYS]))
            ->description(__('app.home.quiet_note'))
            ->query(fn (): Builder => app(PlatformAnalytics::class)->quietOrganizations())
            ->defaultSort(fn (Builder $query) => $query->orderByRaw('last_seen_at DESC NULLS LAST'))
            ->columns([
                TextColumn::make('name')->label(__('resources.organization.singular')),
                TextColumn::make('farms_count')->label(__('app.home.farms')),
                TextColumn::make('last_seen_at')->label(__('app.home.last_activity'))->date()->placeholder(__('app.home.never')),
                TextColumn::make('created_at')->label(__('fields.created_at'))->date(),
            ])
            ->recordUrl(fn (Organization $record) => OrganizationResource::getUrl('edit', ['record' => $record]))
            ->paginated([5, 10, 25])
            ->emptyStateHeading(__('app.home.quiet_none'));
    }
}
