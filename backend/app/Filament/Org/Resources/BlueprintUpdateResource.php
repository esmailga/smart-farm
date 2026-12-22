<?php

namespace App\Filament\Org\Resources;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Blueprints\Services\BlueprintNames;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\BlueprintUpdateResource\Pages;
use App\Support\Filament\PanelFarms;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/** Changes of the platform's blueprints waiting for this organization to take or leave. */
class BlueprintUpdateResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = BlueprintLink::class;

    protected static ?string $slug = 'blueprint-updates';

    protected static string $translationKey = 'blueprint_update';

    protected static ?string $navigationGroupKey = 'operations';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static ?int $navigationSort = 9;

    /** Only what the member can edit, on the panel's farms. */
    public static function getEloquentQuery(): Builder
    {
        $query = PanelFarms::limit(parent::getEloquentQuery());
        $ids = (clone $query)->where('pending_count', '>', 0)->get()->filter(fn (BlueprintLink $link) => Gate::allows('update', $link))->modelKeys();

        return $query->whereKey($ids);
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        $names = app(BlueprintNames::class);

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('farm'))
            ->columns([
                TextColumn::make('name')->label(__('fields.name'))->state(fn (BlueprintLink $record) => $names->subject($record))
                    ->description(fn (BlueprintLink $record) => $record->kind->getLabel()),
                TextColumn::make('farm.name')->label(__('fields.farm'))->placeholder(__('fields.whole_organization')),
                TextColumn::make('source')->label(__('fields.blueprint'))->state(fn (BlueprintLink $record) => $names->source($record)),
                TextColumn::make('pending_count')->label(__('fields.blueprint_changes'))->badge()->color('warning'),
            ])
            ->filters([SelectFilter::make('kind')->label(__('fields.type'))->options(BlueprintKind::class)])
            ->recordActions([
                Action::make('review')->label(__('actions.review'))->icon(Heroicon::OutlinedEye)
                    ->url(fn (BlueprintLink $record) => static::getUrl('review', ['record' => $record])),
            ])
            ->emptyStateHeading(__('blueprints.nothing_waiting'))
            ->defaultSort('updated_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBlueprintUpdates::route('/'),
            'review' => Pages\ReviewBlueprintUpdate::route('/{record}'),
        ];
    }
}
