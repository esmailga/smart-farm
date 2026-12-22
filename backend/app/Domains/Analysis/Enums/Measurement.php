<?php

namespace App\Domains\Analysis\Enums;

use App\Domains\Inventory\Models\InventoryItem;
use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/**
 * What a soil, water or leaf test can measure. Each has one fixed unit per kind of test, so
 * results can always be compared and charted.
 */
enum Measurement: string implements HasLabel
{
    use TranslatableEnum;

    case Ph = 'ph';
    case Salinity = 'salinity';
    case OrganicMatter = 'organic_matter';
    case Lime = 'lime';
    case NitrateNitrogen = 'nitrate_nitrogen';
    case Nitrogen = 'nitrogen';
    case Phosphorus = 'phosphorus';
    case Potassium = 'potassium';
    case Calcium = 'calcium';
    case Magnesium = 'magnesium';
    case Sulfur = 'sulfur';
    case Sodium = 'sodium';
    case Chloride = 'chloride';
    case Bicarbonate = 'bicarbonate';
    case SodiumAdsorption = 'sodium_adsorption';
    case Iron = 'iron';
    case Zinc = 'zinc';
    case Manganese = 'manganese';
    case Copper = 'copper';
    case Boron = 'boron';

    public static function translationKey(): string
    {
        return 'enums.measurement';
    }

    /** @return list<self> in the order they are shown */
    public static function for(AnalysisKind $kind): array
    {
        return match ($kind) {
            AnalysisKind::Soil => [
                self::Ph, self::Salinity, self::OrganicMatter, self::Lime,
                self::NitrateNitrogen, self::Phosphorus, self::Potassium, self::Calcium, self::Magnesium, self::Sulfur,
                self::Sodium, self::SodiumAdsorption,
                self::Iron, self::Zinc, self::Manganese, self::Copper, self::Boron,
            ],
            AnalysisKind::Water => [
                self::Ph, self::Salinity, self::SodiumAdsorption, self::Sodium, self::Chloride, self::Bicarbonate,
                self::Calcium, self::Magnesium, self::Potassium, self::NitrateNitrogen, self::Boron, self::Iron,
            ],
            AnalysisKind::Leaf => [
                self::Nitrogen, self::Phosphorus, self::Potassium, self::Calcium, self::Magnesium, self::Sulfur,
                self::Sodium, self::Chloride,
                self::Iron, self::Zinc, self::Manganese, self::Copper, self::Boron,
            ],
        };
    }

    /** The unit's key in enums.test_unit, or null for a plain number. */
    public function unitKey(AnalysisKind $kind): ?string
    {
        return match (true) {
            in_array($this, [self::Ph, self::SodiumAdsorption], true) => null,
            $this === self::Salinity => 'ds_m',
            in_array($this, [self::OrganicMatter, self::Lime, self::Nitrogen], true) => 'percent',
            $kind === AnalysisKind::Water => 'mg_l',
            $kind === AnalysisKind::Leaf && ! $this->isMicronutrient() => 'percent',
            default => 'mg_kg',
        };
    }

    public function unit(AnalysisKind $kind): ?string
    {
        $key = $this->unitKey($kind);

        return $key === null ? null : __("enums.test_unit.{$key}");
    }

    /** The largest number that makes sense, to catch typing mistakes. */
    public function max(AnalysisKind $kind): float
    {
        return match (true) {
            $this === self::Ph => 14,
            $this->unitKey($kind) === 'percent' => 100,
            default => 1_000_000,
        };
    }

    /** @return list<LabMethod> methods whose numbers differ; empty when it doesn't matter */
    public function methods(AnalysisKind $kind): array
    {
        if ($kind !== AnalysisKind::Soil) {
            return [];
        }

        return match ($this) {
            self::Ph, self::Salinity => [LabMethod::SaturatedPaste, LabMethod::OneToOne, LabMethod::OneToTwoAndHalf, LabMethod::OneToFive],
            self::Phosphorus => [LabMethod::Olsen, LabMethod::Bray, LabMethod::Mehlich3],
            self::Potassium, self::Calcium, self::Magnesium, self::Sodium => [LabMethod::AmmoniumAcetate, LabMethod::Mehlich3],
            self::Iron, self::Zinc, self::Manganese, self::Copper => [LabMethod::Dtpa, LabMethod::Mehlich3],
            default => [],
        };
    }

    /** Whether a fertilizer can add it, so a test can change a fertilizer amount. */
    public function isNutrient(): bool
    {
        return in_array($this, array_merge(...array_values(InventoryItem::NUTRIENTS)), true);
    }

    private function isMicronutrient(): bool
    {
        return in_array($this, [self::Iron, self::Zinc, self::Manganese, self::Copper, self::Boron], true);
    }
}
