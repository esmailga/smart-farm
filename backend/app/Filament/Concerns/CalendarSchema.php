<?php

namespace App\Filament\Concerns;

use App\Domains\Calendar\Enums\CalendarMode;
use App\Domains\Calendar\Enums\CalendarReference;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\GrowthStage;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;

/** Form fields and columns shared by the admin and organization crop calendar screens. */
final class CalendarSchema
{
    /** @return array<string, string> root crop id => name */
    public static function crops(): array
    {
        return Crop::query()->visibleCatalogue()->orderBy('sort')->get()
            ->mapWithKeys(fn (Crop $crop) => [$crop->rootId() => $crop->name])->all();
    }

    /** @return array<string, string> */
    public static function varieties(?string $cropId): array
    {
        return $cropId ? CropVariety::query()->visibleCatalogue()->where('crop_id', $cropId)->orderBy('sort')->get()
            ->mapWithKeys(fn (CropVariety $v) => [$v->rootId() => $v->name])->all() : [];
    }

    /** @return array<string, string> */
    public static function stages(?string $cropId): array
    {
        return $cropId ? GrowthStage::query()->where('crop_id', $cropId)->orderBy('sort')->get()
            ->mapWithKeys(fn (GrowthStage $g) => [$g->id => "{$g->bbch_code} · {$g->name}"])->all() : [];
    }

    /** @return list<mixed> */
    public static function fields(): array
    {
        $months = fn (Get $get) => $get('../../mode') === CalendarMode::Months->value || $get('../../mode') === CalendarMode::Months;

        return [
            Select::make('crop_id')->label(__('fields.crop'))->options(fn () => self::crops())->required()->searchable()->live()
                ->afterStateUpdated(fn ($set) => $set('crop_variety_id', null)),
            Select::make('crop_variety_id')->label(__('fields.variety'))->placeholder(__('fields.calendar_all_varieties'))
                ->options(fn (Get $get) => self::varieties($get('crop_id'))),
            Select::make('mode')->label(__('fields.calendar_mode'))->options(CalendarMode::class)->required()
                ->default(CalendarMode::Days->value)->live()->helperText(__('fields.calendar_mode_help')),
            Select::make('reference')->label(__('fields.calendar_reference'))->options(CalendarReference::class)
                ->placeholder(__('fields.calendar_reference_auto'))->helperText(__('fields.calendar_reference_help'))
                ->visible(fn (Get $get) => in_array($get('mode'), [CalendarMode::Days->value, CalendarMode::Days], true)),
            Repeater::make('stages')->relationship()->label(__('fields.calendar_stages'))->columnSpanFull()
                ->orderColumn('sort')->defaultItems(0)->addActionLabel(__('actions.add_stage'))->columns(3)
                ->schema([
                    Select::make('growth_stage_id')->label(__('fields.growth_stage'))->required()
                        ->options(fn (Get $get) => self::stages($get('../../crop_id')))->distinct(),
                    TextInput::make('starts_at')->label(fn (Get $get) => $months($get) ? __('fields.calendar_from_month') : __('fields.calendar_from_day'))
                        ->integer()->required()->minValue(fn (Get $get) => $months($get) ? 1 : 0)->maxValue(fn (Get $get) => $months($get) ? 12 : 3650),
                    TextInput::make('ends_at')->label(fn (Get $get) => $months($get) ? __('fields.calendar_to_month') : __('fields.calendar_to_day'))
                        ->integer()->required()->minValue(fn (Get $get) => $months($get) ? 1 : 0)->maxValue(fn (Get $get) => $months($get) ? 12 : 3650)
                        ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get, $months): void {
                            if (! $months($get) && is_numeric($get('starts_at')) && (int) $value < (int) $get('starts_at')) {
                                $fail(__('validation.gte.numeric', ['attribute' => __('fields.calendar_to_day'), 'value' => $get('starts_at')]));
                            }
                        }),
                ]),
            Textarea::make('notes')->label(__('fields.notes'))->maxLength(2000)->columnSpanFull(),
        ];
    }

    /** @return list<TextColumn> */
    public static function columns(): array
    {
        $crops = self::crops();

        return [
            TextColumn::make('crop_id')->label(__('fields.crop'))->formatStateUsing(fn (?string $state) => $crops[$state] ?? '')
                ->description(fn (CropCalendar $record) => $record->crop_variety_id ? (string) $record->variety?->name : __('fields.calendar_all_varieties')),
            TextColumn::make('level')->label(__('fields.calendar_level'))->badge()
                ->state(fn (CropCalendar $record) => match ($record->level()) {
                    'platform' => __('fields.catalogue_source_platform'),
                    'organization' => __('fields.whole_organization'),
                    default => (string) $record->farm?->name,
                })
                ->color(fn (CropCalendar $record) => match ($record->level()) {
                    'platform' => 'gray',
                    'organization' => 'info',
                    default => 'success',
                }),
            TextColumn::make('mode')->label(__('fields.calendar_mode'))
                ->formatStateUsing(fn (CropCalendar $record) => $record->mode === CalendarMode::Days && $record->reference
                    ? $record->mode->getLabel().' · '.$record->reference->getLabel()
                    : $record->mode->getLabel()),
            TextColumn::make('stages_count')->label(__('fields.calendar_stages'))->counts('stages'),
        ];
    }
}
