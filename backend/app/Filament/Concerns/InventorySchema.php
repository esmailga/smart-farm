<?php

namespace App\Filament\Concerns;

use App\Domains\Inventory\Models\InventoryItem;
use App\Domains\Inventory\Models\Warehouse;
use App\Domains\Reference\Enums\Dimension;
use App\Domains\Reference\Models\Unit;
use App\Support\Localization\Locales;
use Illuminate\Support\Number;

/** Option lists and number formatting shared by the inventory screens. */
final class InventorySchema
{
    /** Dimensions stock can be counted in. @return array<string, string> */
    public static function dimensions(): array
    {
        return collect([Dimension::Mass, Dimension::Volume, Dimension::Count])
            ->mapWithKeys(fn (Dimension $d) => [$d->value => $d->getLabel()])->all();
    }

    /** @return array<string, string> unit code => "name (symbol)" */
    public static function units(?string $dimension): array
    {
        if (! $dimension) {
            return [];
        }
        $organizationId = tenancy()->initialized ? tenant()->getTenantKey() : null;

        return Unit::query()->where('dimension', $dimension)
            ->where(fn ($q) => $q->whereNull('organization_id')->when($organizationId, fn ($o) => $o->orWhere('organization_id', $organizationId)))
            ->orderByDesc('is_base')->orderBy('to_base_factor')->get()
            ->mapWithKeys(fn (Unit $u) => [$u->code => "{$u->name} ({$u->symbol})"])->all();
    }

    public static function symbol(string $code): string
    {
        static $symbols = [];

        return $symbols[$code.app()->getLocale()] ??= (string) (Unit::query()->whereNull('organization_id')->where('code', $code)->first()?->symbol ?? $code);
    }

    /** @return array<string, string> */
    public static function warehouses(): array
    {
        return Warehouse::query()->where('is_active', true)->with('farm')->orderBy('name')->get()
            ->mapWithKeys(fn (Warehouse $w) => [$w->id => $w->farm ? "{$w->name} · {$w->farm->name}" : $w->name])->all();
    }

    /** @return array<string, string> */
    public static function items(): array
    {
        return InventoryItem::query()->where('is_active', true)->orderBy('type')->orderBy('name')->get()
            ->mapWithKeys(fn (InventoryItem $i) => [$i->id => "{$i->name} · {$i->type->getLabel()}"])->all();
    }

    public static function quantity(string|float|null $value, string $unitCode): string
    {
        if ($value === null) {
            return '';
        }

        return Number::format((float) $value, maxPrecision: 3, locale: Locales::numbers()).' '.self::symbol($unitCode);
    }

    public static function money(string|float|null $value, ?string $currency = null): string
    {
        if ($value === null) {
            return '';
        }
        $currency ??= tenancy()->initialized ? (tenant()->currency ?? 'YER') : 'YER';

        return Number::format((float) $value, maxPrecision: 2, locale: Locales::numbers()).' '.__('billing.currencies.'.$currency);
    }
}
