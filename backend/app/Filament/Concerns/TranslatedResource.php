<?php

namespace App\Filament\Concerns;

/**
 * Model labels and navigation groups come from lang/{locale}/resources.php.
 * A resource sets $translationKey (e.g. "farm") and optionally $navigationGroupKey.
 */
trait TranslatedResource
{
    public static function getModelLabel(): string
    {
        return __('resources.'.static::$translationKey.'.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('resources.'.static::$translationKey.'.plural');
    }

    public static function getNavigationGroup(): ?string
    {
        return isset(static::$navigationGroupKey) && static::$navigationGroupKey
            ? __('resources.groups.'.static::$navigationGroupKey)
            : null;
    }
}
