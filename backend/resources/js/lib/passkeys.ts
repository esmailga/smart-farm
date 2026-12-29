import { PasskeyExistsError, Passkeys, ServerError, UnexpectedResponseError, UserCancelledError } from '@laravel/passkeys';

/** Keys of `web.passkeys.devices`. */
export type DeviceKind = 'iphone' | 'ipad' | 'android' | 'mac' | 'windows' | 'other';

export function deviceKind(): DeviceKind {
    const agent = navigator.userAgent;
    if (/iPhone|iPod/.test(agent)) return 'iphone';
    // iPads present themselves as a Mac, but no Mac has a touch screen.
    if (/iPad/.test(agent) || (/Macintosh/.test(agent) && navigator.maxTouchPoints > 1)) return 'ipad';
    if (/Android/.test(agent)) return 'android';
    if (/Macintosh/.test(agent)) return 'mac';
    return /Windows/.test(agent) ? 'windows' : 'other';
}

/** Whether this phone or computer itself can keep a passkey (Face ID, fingerprint or screen lock set up). */
export async function canSaveHere(): Promise<boolean> {
    try {
        return Passkeys.isSupported() && (await PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable());
    } catch {
        return false;
    }
}

export type PasskeyProblem = 'exists' | 'unknown' | 'failed';

/** What to tell the person; null when they closed the phone's prompt themselves. */
export function problemOf(error: unknown): PasskeyProblem | null {
    if (error instanceof UserCancelledError) return null;
    if (error instanceof PasskeyExistsError) return 'exists';
    return error instanceof ServerError && error.status === 422 ? 'unknown' : 'failed';
}

/** The page is out of date (signed in elsewhere, or the session ended): load it again. Returns whether it did. */
export function reloadIfStale(error: unknown): boolean {
    const signedIn = error instanceof UnexpectedResponseError && error.redirected;
    if (!signedIn && !(error instanceof ServerError && [401, 419, 423].includes(error.status))) return false;
    window.location.reload();
    return true;
}
