<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Billing\Enums\FeatureType;
use App\Domains\Billing\Models\Feature;
use App\Filament\Admin\Resources\FeatureResource\Pages;
use App\Filament\Concerns\TranslatableInputs;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Feature catalogue. Codes are defined in App\Domains\Billing\Enums\FeatureCode and
 * seeded; admins edit names/descriptions, and set values per package / add-on.
 */
class FeatureResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = Feature::class;

    protected static string $translationKey = 'feature';

    protected static ?string $navigationGroupKey = 'billing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('code')->label(__('fields.code'))->disabled(),
            Select::make('type')->label(__('fields.type'))->options(FeatureType::class)->disabled(),
            TranslatableInputs::make('name')->columnSpanFull(),
            TranslatableInputs::make('description', required: false, textarea: true)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->label(__('fields.code'))->searchable()->sortable(),
                TextColumn::make('name')->label(__('fields.name')),
                TextColumn::make('type')->label(__('fields.type'))->badge(),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('code');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFeatures::route('/'),
            'edit' => Pages\EditFeature::route('/{record}/edit'),
        ];
    }
}
