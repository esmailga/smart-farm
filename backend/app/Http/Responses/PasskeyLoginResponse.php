<?php

namespace App\Http\Responses;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;

/**
 * Tells the browser where to go after a passkey sign-in: the page asked for, or the panel whose
 * sign-in page was used (?panel=admin). People who may not open that panel go to the dashboard.
 */
class PasskeyLoginResponse implements PasskeyLoginResponseContract
{
    /** @param  Request  $request */
    public function toResponse($request): JsonResponse
    {
        // Face ID or a fingerprint was just checked, which counts as much as the password.
        $request->session()->passwordConfirmed();

        return new JsonResponse(['redirect' => $this->destination($request)]);
    }

    private function destination(Request $request): string
    {
        $panel = Filament::getPanels()[$request->string('panel')->toString()] ?? null;
        /** @var User $user */
        $user = $request->user();

        if ($panel !== null && ! $user->canAccessPanel($panel)) {
            $request->session()->forget('url.intended');

            return route('dashboard');
        }

        return redirect()->intended($panel ? url($panel->getPath()) : route('dashboard'))->getTargetUrl();
    }
}
