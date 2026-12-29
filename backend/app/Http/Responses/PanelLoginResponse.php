<?php

namespace App\Http\Responses;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/** After a password sign-in on a panel's own page, mark password confirmed and open the panel. */
class PanelLoginResponse implements LoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        session()->passwordConfirmed();

        return redirect()->intended(Filament::getUrl());
    }
}
