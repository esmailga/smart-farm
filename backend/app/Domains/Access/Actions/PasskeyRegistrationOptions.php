<?php

namespace App\Domains\Access\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * With ?automatic=1 the phone may save the passkey by itself, without a prompt, right after its own
 * password manager filled in the password (iOS 18, Android). StoreNewPasskey then expects that.
 */
class PasskeyRegistrationOptions extends GenerateRegistrationOptions
{
    public const AUTOMATIC = 'passkey.automatic';

    public function __invoke(Authenticatable $user): PublicKeyCredentialCreationOptions
    {
        session()->put(self::AUTOMATIC, request()->boolean('automatic'));

        return parent::__invoke($user);
    }
}
