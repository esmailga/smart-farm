<?php

namespace App\Domains\Access\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Laravel\Passkeys\Passkey as BasePasskey;

/**
 * A phone or computer its owner can sign in from with Face ID, a fingerprint or the screen lock.
 * Phones share it through iCloud Keychain or Google Password Manager. Saving and removing one is
 * logged by hand (AppServiceProvider), because the record changes on every sign-in.
 */
class Passkey extends BasePasskey
{
    use HasUuids;
}
