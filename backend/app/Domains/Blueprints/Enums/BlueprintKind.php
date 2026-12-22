<?php

namespace App\Domains\Blueprints\Enums;

use App\Domains\Blueprints\Lines\BlueprintLines;
use App\Domains\Blueprints\Lines\CalendarLines;
use App\Domains\Blueprints\Lines\CatalogueLines;
use App\Domains\Blueprints\Lines\FertilizationLines;
use App\Domains\Blueprints\Lines\IrrigationLines;
use App\Domains\Calendar\Models\CropCalendar;
use App\Domains\Catalogue\Models\Crop;
use App\Domains\Catalogue\Models\CropVariety;
use App\Domains\Catalogue\Models\Rootstock;
use App\Domains\Fertilization\Models\FertilizationPlan;
use App\Domains\Irrigation\Models\IrrigationPlan;
use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Model;

/** What a client can copy from the platform and change. */
enum BlueprintKind: string implements HasLabel
{
    use TranslatableEnum;

    case Crop = 'crop';
    case Variety = 'crop_variety';
    case Rootstock = 'rootstock';
    case Calendar = 'crop_calendar';
    case Fertilization = 'fertilization_plan';
    case Irrigation = 'irrigation_plan';

    public static function translationKey(): string
    {
        return 'enums.blueprint_kind';
    }

    /** @return class-string<Model> the client's record */
    public function model(): string
    {
        return match ($this) {
            self::Crop => Crop::class,
            self::Variety => CropVariety::class,
            self::Rootstock => Rootstock::class,
            self::Calendar => CropCalendar::class,
            self::Fertilization => FertilizationPlan::class,
            self::Irrigation => IrrigationPlan::class,
        };
    }

    public static function of(Model $subject): ?self
    {
        foreach (self::cases() as $kind) {
            if ($subject instanceof ($kind->model())) {
                return $kind;
            }
        }

        return null;
    }

    public function lines(): BlueprintLines
    {
        return app(match ($this) {
            self::Crop, self::Variety, self::Rootstock => CatalogueLines::class,
            self::Calendar => CalendarLines::class,
            self::Fertilization => FertilizationLines::class,
            self::Irrigation => IrrigationLines::class,
        });
    }
}
