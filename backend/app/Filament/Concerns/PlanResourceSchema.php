<?php

namespace App\Filament\Concerns;

use App\Domains\Billing\Enums\FeatureCode;
use App\Domains\Billing\Enums\FeatureType;
use App\Domains\Billing\Models\Feature;
use App\Domains\Billing\Models\Plan;
use App\Support\Money;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

/** Shared form and table for packages and add-ons. */
final class PlanResourceSchema
{
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('sections.general'))->columns(2)->schema([
                TextInput::make('code')->label(__('fields.code'))->required()->alphaDash()
                    ->maxLength(64)->unique(ignoreRecord: true),
                TextInput::make('sort')->label(__('fields.sort'))->numeric()->default(0),
                TranslatableInputs::make('name')->columnSpanFull(),
                TranslatableInputs::make('description', required: false, textarea: true)->columnSpanFull(),
            ]),
            Section::make(__('sections.pricing'))->columns(3)->schema([
                // All prices are in Yemeni rials.
                TextInput::make('price_monthly')->label(__('fields.price_monthly'))->numeric()->minValue(0)->required()->default(0)
                    ->suffix(__('billing.currency')),
                TextInput::make('price_yearly')->label(__('fields.price_yearly'))->numeric()->minValue(0)->required()->default(0)
                    ->suffix(__('billing.currency')),
                Toggle::make('is_active')->label(__('fields.is_active'))->default(true),
            ]),
            Section::make(__('sections.features'))->columnSpanFull()->schema([
                Repeater::make('featureValues')
                    ->label(__('resources.feature.plural'))
                    ->relationship('featureValues')
                    ->columns(['default' => 1, 'md' => 4])
                    ->schema([
                        Select::make('feature_id')->label(__('resources.feature.singular'))
                            ->options(fn () => Feature::query()->orderBy('code')->get()
                                ->mapWithKeys(fn (Feature $f) => [$f->id => $f->name.' ('.$f->code.')']))
                            ->required()->searchable()->live()->distinct()->columnSpan(['md' => 2]),
                        Toggle::make('enabled')->label(__('fields.enabled'))->default(true),
                        TextInput::make('limit_value')->label(__('fields.limit_value'))->numeric()->minValue(0)
                            ->helperText(__('fields.limit_value_help'))
                            ->visible(fn (Get $get): bool => self::isLimit($get('feature_id'))),
                    ]),
            ]),
        ]);
    }

    /** Limits shown in the packages and add-ons lists, so they are easy to check and change. */
    private const LIMIT_COLUMNS = [FeatureCode::MaxPlants, FeatureCode::MaxCrops, FeatureCode::MaxUsers, FeatureCode::MaxPhotoStorage];

    /** "Unlimited", a number, or a dash when the package does not set it. */
    public static function limitLabel(Plan $plan, FeatureCode $code): string
    {
        $value = $plan->featureValues->first(fn ($v) => $v->feature?->code === $code->value);
        if ($value === null || ! $value->enabled) {
            return '—';
        }

        return $value->limit_value === null ? __('fields.unlimited') : number_format((int) $value->limit_value);
    }

    /** Whether the chosen feature is a numeric limit (shows the limit field). */
    public static function isLimit(mixed $featureId): bool
    {
        return filled($featureId)
            && Feature::query()->whereKey($featureId)->where('type', FeatureType::Limit->value)->exists();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('featureValues.feature'))
            ->columns([
                TextColumn::make('code')->label(__('fields.code'))->searchable(),
                TextColumn::make('name')->label(__('fields.name')),
                TextColumn::make('price_monthly')->label(__('fields.price_monthly'))->formatStateUsing(fn ($state) => Money::format($state)),
                TextColumn::make('price_yearly')->label(__('fields.price_yearly'))->formatStateUsing(fn ($state) => Money::format($state)),
                ...array_map(fn (FeatureCode $code) => TextColumn::make('limit_'.$code->value)
                    ->label(fn () => Feature::query()->where('code', $code->value)->first()?->name ?? $code->value)
                    ->state(fn (Plan $record) => self::limitLabel($record, $code)), self::LIMIT_COLUMNS),
                IconColumn::make('is_active')->label(__('fields.is_active'))->boolean(),
            ])
            ->filters([TrashedFilter::make()])
            ->recordActions([EditAction::make()])
            ->defaultSort('sort')
            ->reorderable('sort');
    }
}
