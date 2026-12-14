<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Calendar\Models\CropCalendar;
use App\Filament\Admin\Resources\CropCalendarResource\Pages;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The platform crop calendars every organization starts from. */
class CropCalendarResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = CropCalendar::class;

    protected static string $translationKey = 'crop_calendar';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes()->whereNull('organization_id');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components(CalendarSchema::fields());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('variety'))
            ->columns(CalendarSchema::columns())
            ->filters([SelectFilter::make('crop_id')->label(__('fields.crop'))->options(fn () => CalendarSchema::crops())])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort('crop_id');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCropCalendars::route('/'),
            'create' => Pages\CreateCropCalendar::route('/create'),
            'edit' => Pages\EditCropCalendar::route('/{record}/edit'),
        ];
    }
}
