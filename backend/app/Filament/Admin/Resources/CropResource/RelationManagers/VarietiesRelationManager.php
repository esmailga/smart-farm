<?php

namespace App\Filament\Admin\Resources\CropResource\RelationManagers;

use App\Domains\Blueprints\Enums\BlueprintKind;
use App\Domains\Blueprints\Jobs\AnnounceBlueprintChange;
use App\Filament\Concerns\CatalogueSchema;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Global items only; organizations' own items are managed in their panel. */
class VarietiesRelationManager extends RelationManager
{
    protected static string $relationship = 'varieties';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.crop_variety.plural');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CatalogueSchema::childFields(withOrigin: true));
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('resources.crop_variety.singular'))
            ->pluralModelLabel(__('resources.crop_variety.plural'))
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes()->whereNull('organization_id')->whereNull('deleted_at'))
            ->columns(array_values(array_filter([
                TextColumn::make('name')->label(__('fields.name')),
                TextColumn::make('code')->label(__('fields.code')),
                true ? TextColumn::make('origin')->label(__('fields.variety_origin')) : null,
                CatalogueSchema::activeColumn(),
            ])))
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make()->after(fn (Model $record) => AnnounceBlueprintChange::dispatch(BlueprintKind::Variety, $record->getKey())), DeleteAction::make()])
            ->defaultSort('sort');
    }
}
