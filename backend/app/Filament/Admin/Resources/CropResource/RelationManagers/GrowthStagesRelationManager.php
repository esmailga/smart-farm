<?php

namespace App\Filament\Admin\Resources\CropResource\RelationManagers;

use App\Filament\Concerns\TranslatableInputs;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;

/** BBCH principal growth stages of the crop. */
class GrowthStagesRelationManager extends RelationManager
{
    protected static string $relationship = 'growthStages';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('resources.growth_stage.plural');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('bbch_code')->label(__('fields.bbch_code'))->required()->maxLength(3)->regex('/^[0-9]{1,3}$/')
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('crop_id', $this->getOwnerRecord()->getKey()))
                ->helperText(__('fields.bbch_code_help')),
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            TranslatableInputs::make('name')->columnSpanFull(),
            TranslatableInputs::make('description', required: false, textarea: true)->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('resources.growth_stage.singular'))
            ->pluralModelLabel(__('resources.growth_stage.plural'))
            ->columns([
                TextColumn::make('bbch_code')->label(__('fields.bbch_code')),
                TextColumn::make('name')->label(__('fields.name')),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('sort');
    }
}
