<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Tenancy\Models\Organization;
use App\Filament\Admin\Resources\ActivityResource\Pages;
use App\Filament\Concerns\ActivityLogTable;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Spatie\Activitylog\Models\Activity;

/** Every interaction in the system, across all organizations. Read-only. */
class ActivityResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Activity::class;

    protected static string $translationKey = 'activity';

    protected static ?string $navigationGroupKey = 'system';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    public static function table(Table $table): Table
    {
        $table = ActivityLogTable::table($table);

        return $table
            ->pushColumns([
                TextColumn::make('organization_id')->label(__('resources.organization.singular'))
                    ->formatStateUsing(fn (?string $state) => $state
                        ? Organization::query()->withTrashed()->whereKey($state)->value('name')
                        : '-')
                    ->toggleable(),
            ])
            ->pushFilters([
                SelectFilter::make('organization_id')->label(__('resources.organization.singular'))
                    ->options(fn () => Organization::query()->pluck('name', 'id'))
                    ->searchable(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ActivityLogTable::infolist($schema);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListActivities::route('/'),
            'view' => Pages\ViewActivity::route('/{record}'),
        ];
    }
}
