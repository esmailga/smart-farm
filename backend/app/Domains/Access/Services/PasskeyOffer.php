<?php

namespace App\Domains\Access\Services;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * After signing in with a password, people are asked once per phone to save Face ID or their
 * fingerprint for next time. A cookie per person remembers the answer, since phones can be shared.
 */
class PasskeyOffer
{
    private const NEXT = 'passkeys.next';

    private const SAVED = 'saved';

    private const LATER = 'later';

    /** Days before asking again after "Not now". */
    private const LATER_DAYS = 7;

    /** Browsers keep a cookie for 400 days at most. */
    private const SAVED_DAYS = 400;

    /** Where to go right after a password was accepted: the offer, or straight to the page asked for. */
    public function afterPassword(Request $request, User $user, string $default): RedirectResponse
    {
        // The password was just typed, so saving a passkey does not ask for it again.
        session()->passwordConfirmed();
        $next = redirect()->intended($default);

        if (! $this->shouldOffer($request, $user)) {
            return $next;
        }
        session()->put(self::NEXT, $next->getTargetUrl());

        return redirect()->route('passkeys.offer');
    }

    public function shouldOffer(Request $request, User $user): bool
    {
        return match ($request->cookie($this->cookie($user))) {
            self::LATER => false,
            // Removed since then, perhaps from another phone: ask again.
            self::SAVED => ! $user->hasPasskeysEnabled(),
            default => true,
        };
    }

    /** The page the person was going to when they were asked. */
    public function next(): string
    {
        return session()->pull(self::NEXT) ?? route('dashboard');
    }

    public function rememberSaved(User $user): void
    {
        Cookie::queue($this->cookie($user), self::SAVED, self::SAVED_DAYS * 24 * 60);
    }

    public function askLater(User $user): void
    {
        Cookie::queue($this->cookie($user), self::LATER, self::LATER_DAYS * 24 * 60);
    }

    public function cookie(User $user): string
    {
        return 'passkey_'.substr(hash('sha256', $user->id), 0, 16);
    }
}
