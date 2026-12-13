<?php

namespace App\Support\Filament;

use App\Support\Localization\Locales;
use Filament\Actions\Action;
use Filament\Panel;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\HtmlString;

/**
 * Adds Arabic / English switching to a Filament panel: in the user menu, and as
 * links under the login form for signed-out users.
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

        return $panel
            ->userMenuItems($items)
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): HtmlString => self::links());
    }

    private static function links(): HtmlString
    {
        $links = [];
        foreach (Locales::SUPPORTED as $code => $locale) {
            if ($code === app()->getLocale()) {
                continue;
            }
            $links[] = sprintf(
                '<a href="%s" lang="%s" class="text-sm text-primary-600 hover:underline" data-test="lang-%s">%s</a>',
                e(request()->fullUrlWithQuery(['lang' => $code])),
                e($code),
                e($code),
                e($locale['name']),
            );
        }

        return new HtmlString('<div class="mt-4 flex justify-center gap-4">'.implode('', $links).'</div>');
    }
}
