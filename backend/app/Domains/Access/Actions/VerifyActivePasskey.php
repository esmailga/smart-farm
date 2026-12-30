<?php

namespace App\Domains\Access\Actions;

use App\Domains\Access\Services\AccessManager;
use App\Models\User;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;

/** A disabled, deleted, or mobile-only worker account cannot sign in on the web with a passkey. */
class VerifyActivePasskey extends VerifyPasskey
{
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        $passkey = parent::getPasskey($credential, $lock);

        $user = User::query()->whereKey($passkey->user_id)->where('is_active', true)->first();
        if (! $user instanceof User) {
            throw InvalidPasskeyException::make(__('auth.failed'));
        }

        if (! app(AccessManager::class)->canAccessWeb($user)) {
            throw InvalidPasskeyException::make(__('auth.worker_mobile_only'));
        }

        return $passkey;
    }
}
