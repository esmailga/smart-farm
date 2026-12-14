<?php

namespace App\Filament\Org\Resources;

use App\Domains\Inventory\Models\HarvestGrade;
use App\Filament\Concerns\TranslatedResource;
use App\Filament\Org\Resources\HarvestGradeResource\Pages;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Quality grades for harvested crops, named by the organization. */
class HarvestGradeResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = HarvestGrade::class;

    protected static string $translationKey = 'harvest_grade';

    protected static ?string $navigationGroupKey = 'inventory';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static ?int $navigationSort = 9;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->label(__('fields.name'))->required()->maxLength(100),
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('fields.name')),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('sort')
            ->reorderable('sort');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListHarvestGrades::route('/'),
            'create' => Pages\CreateHarvestGrade::route('/create'),
            'edit' => Pages\EditHarvestGrade::route('/{record}/edit'),
        ];
    }
}
