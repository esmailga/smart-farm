<?php

namespace App\Domains\Access\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * A phone that saves the passkey by itself does not check Face ID at that moment, so the check is left
 * out for that one save. Saving by hand, and every sign-in, always need it.
 */
class StoreNewPasskey extends StorePasskey
{
    public function __invoke(Authenticatable $user, string $name, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options): Passkey
    {
        if (session()->pull(PasskeyRegistrationOptions::AUTOMATIC) === true) {
            $options->mediation = PublicKeyCredentialCreationOptions::MEDIATION_CONDITIONAL;
        }

        return parent::__invoke($user, $name, $credential, $options);
    }
}
