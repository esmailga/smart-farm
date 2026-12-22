<?php

namespace App\Domains\Inventory\Enums;

use App\Domains\Access\Enums\Permission;
use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum MovementType: string implements HasColor, HasLabel
{
    use TranslatableEnum;

    case Purchase = 'purchase';
    case Harvest = 'harvest';
    case AdjustmentIn = 'adjustment_in';
    case TransferIn = 'transfer_in';
    case Usage = 'usage';
    case Sale = 'sale';
    case Spoilage = 'spoilage';
    case AdjustmentOut = 'adjustment_out';
    case TransferOut = 'transfer_out';

    public static function translationKey(): string
    {
        return 'enums.movement_type';
    }

    /** +1 adds to stock, -1 takes from it. */
    public function direction(): int
    {
        return match ($this) {
            self::Purchase, self::Harvest, self::AdjustmentIn, self::TransferIn => 1,
            default => -1,
        };
    }

    public function getColor(): string
    {
        return $this->direction() > 0 ? 'success' : 'danger';
    }

    /** Types a person enters by hand (harvests and transfers are created by their own screens). @return list<self> */
    /** The permission needed to enter this kind of movement by hand. */
    public function permission(): Permission
    {
        return match ($this) {
            self::Purchase => Permission::PurchasesRecord,
            self::Sale => Permission::SalesRecord,
            self::Harvest => Permission::HarvestsRecord,
            default => Permission::StockAdjust,
        };
    }

    public static function manual(): array
    {
        return [self::Purchase, self::AdjustmentIn, self::Usage, self::Sale, self::Spoilage, self::AdjustmentOut];
    }
}
