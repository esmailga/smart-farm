<?php

namespace App\Support\Filament;

use App\Support\Localization\Locales;
use Filament\Actions\Action;
use Filament\Panel;

/**
 * Adds Arabic / English switching to a Filament panel's user menu. Signed-out users
 * switch on the sign-in page itself (views/filament/layouts/sign-in).
 */
final class LanguageSwitcher
{
    public static function register(Panel $panel): Panel
    {
        $items = [];
        foreach (Locales::SUPPORTED as $code => $locale) {
            $items['lang_'.$code] = Action::make('lang_'.$code)
                ->label($locale['name'])
                ->icon('heroicon-o-language')
                ->url(fn (): string => request()->fullUrlWithQuery(['lang' => $code]))
                ->visible(fn (): bool => app()->getLocale() !== $code);
        }

        return $panel->userMenuItems($items);
    }
}
