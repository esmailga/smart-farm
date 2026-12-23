<?php

namespace App\Domains\Access\Actions;

use App\Models\User;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;

/** A disabled or deleted account's passkeys are treated as unknown, like its password. */
class VerifyActivePasskey extends VerifyPasskey
{
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        $passkey = parent::getPasskey($credential, $lock);

        if (! User::query()->whereKey($passkey->user_id)->where('is_active', true)->exists()) {
            throw InvalidPasskeyException::make(__('auth.failed'));
        }

        return $passkey;
    }
}
