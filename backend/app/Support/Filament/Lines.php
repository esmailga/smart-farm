<?php

namespace App\Support\Filament;

use Illuminate\Support\HtmlString;

/** Several sentences as the text of a notice: one per line, with a dot when there are more. */
class Lines
{
    /** @param  list<string>  $lines */
    public static function html(array $lines): HtmlString
    {
        return new HtmlString(implode('<br>', array_map(fn (string $line) => (count($lines) > 1 ? '• ' : '').e($line), $lines)));
    }
}
