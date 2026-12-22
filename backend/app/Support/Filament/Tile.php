<?php

namespace App\Support\Filament;

use Filament\Widgets\StatsOverviewWidget\Stat;

/** A count on a panel's first page, with an edge in the colour of what it means (red needs attention). */
final class Tile
{
    public static function make(string $label, int|string $value, string $color, ?string $url = null): Stat
    {
        return Stat::make($label, $value)->url($url)->extraAttributes(['style' => "--tile: var(--{$color}-600)"]);
    }
}
