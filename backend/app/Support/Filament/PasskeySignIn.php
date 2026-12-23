<?php

namespace App\Support\Filament;

use Filament\Actions\Action;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;

/** Face ID and fingerprint in a Filament panel: a button on its sign-in page and a link in the user menu. */
final class PasskeySignIn
{
    public static function register(Panel $panel): Panel
    {
        return $panel
            ->userMenuItems([
                'passkeys' => Action::make('passkeys')
                    ->label(fn (): string => __('web.passkeys.title'))
                    ->icon(Heroicon::OutlinedFingerPrint)
                    ->url(fn (): string => route('passkeys.index')),
            ])
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): View => view('filament.partials.passkey-sign-in', [
                'panel' => $panel->getId(),
            ]));
    }
}
