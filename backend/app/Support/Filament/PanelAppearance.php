<?php

namespace App\Support\Filament;

use Filament\FontProviders\LocalFontProvider;
use Filament\Panel;
use Illuminate\Support\Facades\Vite;

/**
 * Font and avatars shared by the Filament panels. Both are served by the app
 * itself (no fonts.bunny.net or ui-avatars.com), like the web app's font.
 */
final class PanelAppearance
{
    /** Must match the family in resources/css/fonts.css and --font-sans in app.css. */
    public const FONT_FAMILY = 'Almarai';

    public static function apply(Panel $panel): Panel
    {
        return $panel
            ->font(
                self::FONT_FAMILY,
                url: fn (): string => Vite::asset('resources/css/fonts.css'),
                provider: LocalFontProvider::class,
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class);
    }
}
