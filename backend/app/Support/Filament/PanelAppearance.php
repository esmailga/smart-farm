<?php

namespace App\Support\Filament;

use Filament\FontProviders\LocalFontProvider;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Vite;

/**
 * Logo, font, avatars and colours shared by the Filament panels. Font and avatars are served by the app
 * itself (no fonts.bunny.net or ui-avatars.com), like the web app's font.
 */
final class PanelAppearance
{
    /** Must match the family in resources/css/fonts.css and --font-sans in app.css. */
    public const FONT_FAMILY = 'Almarai';

    public static function apply(Panel $panel): Panel
    {
        return AreaColors::register($panel)
            ->colors(['primary' => self::primary(), 'success' => self::primary()])
            ->brandLogo(fn (): View => view('filament.partials.brand'))
            ->brandLogoHeight('2.25rem')
            ->favicon(asset('favicon.svg'))
            ->font(
                self::FONT_FAMILY,
                url: fn (): string => Vite::asset('resources/css/fonts.css'),
                provider: LocalFontProvider::class,
            )
            ->defaultAvatarProvider(InitialsAvatarProvider::class);
    }

    /**
     * The web app's green, in every panel: white text on its button shade is readable outdoors.
     *
     * @return array<int, string>
     */
    private static function primary(): array
    {
        // Filament only puts white text on a button when shades 500 (hover) and 600 are both dark enough for it.
        return array_replace(Color::Green, [500 => Color::Green[700], 600 => 'oklch(0.49 0.145 150)', 700 => Color::Green[800], 800 => Color::Green[900]]);
    }
}
