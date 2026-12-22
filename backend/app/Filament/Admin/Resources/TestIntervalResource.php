<?php

namespace App\Filament\Admin\Resources;

use App\Domains\Analysis\Enums\AnalysisKind;
use App\Domains\Analysis\Models\TestInterval;
use App\Filament\Admin\Resources\TestIntervalResource\Pages;
use App\Filament\Concerns\CalendarSchema;
use App\Filament\Concerns\TranslatedResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** How often soil, water and leaf tests should be repeated, decided by the platform for every organization. */
class TestIntervalResource extends Resource
{
    use TranslatedResource;

    protected static ?string $model = TestInterval::class;

    protected static string $translationKey = 'test_interval';

    protected static ?string $navigationGroupKey = 'catalogue';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?int $navigationSort = 7;

    public static function form(Schema $schema): Schema
    {
        $kind = fn (Get $get) => $get('kind') instanceof AnalysisKind ? $get('kind') : AnalysisKind::tryFrom((string) $get('kind'));

        return $schema->columns(3)->components([
            Select::make('kind')->label(__('fields.test_kind'))->options(AnalysisKind::class)->required()->live()
                ->rule(fn (Get $get, ?TestInterval $record) => function (string $attribute, mixed $value, \Closure $fail) use ($get, $kind, $record): void {
                    $crop = $kind($get) === AnalysisKind::Water ? null : ($get('crop_id') ?: null);
                    if (TestInterval::query()->where('kind', $kind($get))->where('crop_id', $crop)
                        ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists()) {
                        $fail(__('messages.test_interval_exists'));
                    }
                }),
            Select::make('crop_id')->label(__('fields.crop'))->placeholder(__('fields.test_all_crops'))->searchable()
                ->options(fn () => CalendarSchema::crops())->hidden(fn (Get $get) => $kind($get) === AnalysisKind::Water),
            TextInput::make('months')->label(__('fields.repeat_every_months'))->integer()->minValue(1)->maxValue(120)->required()
                ->suffix(__('fields.months_unit')),
        ]);
    }

    public static function table(Table $table): Table
    {
        $crops = CalendarSchema::crops();

        return $table
            ->columns([
                TextColumn::make('kind')->label(__('fields.test_kind'))->badge(),
                TextColumn::make('crop_id')->label(__('fields.crop'))
                    ->state(fn (TestInterval $record) => $record->crop_id ? ($crops[$record->crop_id] ?? '—') : __('fields.test_all_crops')),
                TextColumn::make('months')->label(__('fields.repeat_every_months')),
                TextColumn::make('updated_at')->label(__('fields.updated_at'))->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([EditAction::make(), DeleteAction::make()])
            ->defaultSort(fn ($query) => $query->orderBy('kind')->orderBy('created_at'));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTestIntervals::route('/'),
            'create' => Pages\CreateTestInterval::route('/create'),
            'edit' => Pages\EditTestInterval::route('/{record}/edit'),
        ];
    }
}
