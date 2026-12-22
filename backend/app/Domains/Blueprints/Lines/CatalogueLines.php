<?php

namespace App\Domains\Blueprints\Lines;

use App\Domains\Blueprints\Models\BlueprintLink;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use BackedEnum;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Model;

/** Crops, varieties and rootstocks: one line per field. */
class CatalogueLines extends BlueprintLines
{
    private const CROP_FIELDS = ['name', 'scientific_name', 'category', 'lifecycle', 'harvest_part', 'max_stems', 'image_path', 'is_active', 'notes'];

    private const LABELS = [
        'name' => 'fields.name', 'scientific_name' => 'fields.scientific_name', 'category' => 'fields.crop_category',
        'lifecycle' => 'fields.crop_lifecycle', 'harvest_part' => 'fields.harvest_part', 'max_stems' => 'fields.max_stems',
        'image_path' => 'fields.crop_image', 'is_active' => 'fields.catalogue_active', 'notes' => 'fields.notes',
        'code' => 'fields.code', 'origin' => 'fields.variety_origin',
    ];

    public function blueprint(Model $source): array
    {
        $values = [];
        foreach ($this->fields($source) as $field) {
            $value = in_array($field, ['name', 'notes'], true) ? $source->getAttribute($field.'_translations') : $source->getAttribute($field);
            $values['field:'.$field] = $value instanceof BackedEnum ? $value->value : $value;
        }

        return $values;
    }

    public function client(Model $subject): array
    {
        return $this->blueprint($subject);
    }

    public function apply(Model $subject, BlueprintLink $link, array $values, array $sections = []): void
    {
        foreach ($values as $key => $value) {
            $field = substr($key, 6);
            $subject->setAttribute(in_array($field, ['name', 'notes'], true) ? $field.'_translations' : $field, $value);
        }
        $subject->save();
    }

    public function label(string $key, mixed $value): string
    {
        return __(self::LABELS[substr($key, 6)]);
    }

    public function text(string $key, mixed $value): ?string
    {
        $field = substr($key, 6);
        if (self::normal($value) === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? __('blueprints.yes') : __('blueprints.no');
        }
        if (is_array($value)) {
            return implode(' / ', array_filter($value));
        }
        $enum = (new Crop)->getCasts()[$field] ?? null;
        if (is_string($enum) && enum_exists($enum) && is_subclass_of($enum, HasLabel::class)) {
            return (string) $enum::from($value)->getLabel();
        }

        return $field === 'image_path' ? basename((string) $value) : (string) $value;
    }

    /** @return list<string> */
    private function fields(Model $item): array
    {
        return match (true) {
            $item instanceof Crop => self::CROP_FIELDS,
            $item instanceof CropVariety => ['name', 'code', 'origin', 'is_active', 'notes'],
            default => ['name', 'code', 'is_active', 'notes'],
        };
    }
}
