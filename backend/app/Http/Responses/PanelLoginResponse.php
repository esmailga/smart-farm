<?php

namespace App\Http\Responses;

use App\Domains\Access\Services\PasskeyOffer;
use App\Models\User;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/** After a password sign-in on a panel's own page: offer Face ID or fingerprint, then the panel. */
class PanelLoginResponse implements LoginResponse
{
    public function __construct(private readonly PasskeyOffer $offer) {}

    public function toResponse($request): RedirectResponse|Redirector
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return redirect()->to($this->offer->afterPassword($request, $user, Filament::getUrl())->getTargetUrl());
    }
}
