<?php

namespace App\Filament\Concerns;

use App\Domains\Catalogue\Enums\CropCategory;
use App\Domains\Catalogue\Enums\CropLifecycle;
use App\Domains\Catalogue\Enums\HarvestPart;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Farms\Services\PlantStems;
use App\Support\Uploads\ImageUse;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;

/** Form fields and table columns shared by the admin and organization catalogue screens. */
final class CatalogueSchema
{
    /**
     * Customised copies keep the platform code: it links them to the built-in artwork and imports.
     * Only the platform admin sets crop pictures ($withPicture).
     *
     * @return list<mixed>
     */
    public static function cropFields(?\Closure $codeRule = null, bool $withPicture = false): array
    {
        $locked = fn (?Model $record) => $record?->getAttribute('base_id') !== null;
        $code = TextInput::make('code')->label(__('fields.code'))->required()->maxLength(40)
            ->regex('/^[a-z0-9_]+$/')->helperText(__('fields.crop_code_help'))
            ->disabled($locked)->dehydrated(fn (?Model $record) => ! $locked($record));
        if ($codeRule) {
            $code->rule($codeRule);
        }

        return [
            $code,
            TextInput::make('scientific_name')->label(__('fields.scientific_name'))->maxLength(255),
            TranslatableInputs::make('name')->columnSpanFull(),
            Select::make('category')->label(__('fields.crop_category'))->options(CropCategory::class)->required(),
            Select::make('lifecycle')->label(__('fields.crop_lifecycle'))->options(CropLifecycle::class)->required(),
            Select::make('harvest_part')->label(__('fields.harvest_part'))->options(HarvestPart::class)->required(),
            TextInput::make('max_stems')->label(__('fields.max_stems'))->helperText(__('fields.max_stems_help'))
                ->integer()->minValue(PlantStems::MIN_STEMS)->maxValue(PlantStems::MAX_STEMS)->nullable(),
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            ...($withPicture ? [CataloguePicture::make('crops', ImageUse::CropPicture, 512)->label(__('fields.crop_image'))->helperText(__('fields.crop_image_help'))] : []),
            Toggle::make('is_active')->label(__('fields.catalogue_active'))->helperText(__('fields.catalogue_active_help'))->default(true),
            TranslatableInputs::make('notes', required: false, textarea: true)->columnSpanFull(),
        ];
    }

    /** @return list<mixed> */
    public static function childFields(bool $withOrigin = false): array
    {
        return array_values(array_filter([
            TranslatableInputs::make('name')->columnSpanFull(),
            TextInput::make('code')->label(__('fields.code'))->maxLength(40)->regex('/^[a-z0-9_]+$/'),
            $withOrigin ? TextInput::make('origin')->label(__('fields.variety_origin'))->maxLength(255) : null,
            TextInput::make('sort')->label(__('fields.sort'))->integer()->minValue(0)->default(0),
            Toggle::make('is_active')->label(__('fields.catalogue_active'))->helperText(__('fields.catalogue_active_help'))->default(true),
            TranslatableInputs::make('notes', required: false, textarea: true)->columnSpanFull(),
        ]));
    }

    public static function imageColumn(): ImageColumn
    {
        return ImageColumn::make('picture')->label('')
            ->state(fn (Crop $record) => $record->displayImageUrl())
            ->imageSize(32);
    }

    /** Equipment types have no base_id: an organization can only add its own, not change the platform's. */
    private static function isCustomised(Model $record): bool
    {
        return ($record->getAttributes()['base_id'] ?? null) !== null;
    }

    /** Platform item, customised copy, or the organization's own item. */
    public static function sourceColumn(): TextColumn
    {
        return TextColumn::make('source')->label(__('fields.catalogue_source'))->badge()
            ->state(fn (Model $record) => match (true) {
                $record->getAttribute('organization_id') === null => __('fields.catalogue_source_platform'),
                self::isCustomised($record) => __('fields.catalogue_source_customised'),
                default => __('fields.catalogue_source_own'),
            })
            ->color(fn (Model $record) => match (true) {
                $record->getAttribute('organization_id') === null => 'gray',
                self::isCustomised($record) => 'warning',
                default => 'success',
            });
    }

    public static function activeColumn(): IconColumn
    {
        return IconColumn::make('is_active')->label(__('fields.catalogue_active'))->boolean();
    }
}
