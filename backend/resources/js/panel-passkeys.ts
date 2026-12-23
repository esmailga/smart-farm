import { Passkeys } from '@laravel/passkeys';
import { problemOf, reloadIfStale } from './lib/passkeys';

/** Face ID and fingerprint on the panels' sign-in pages (filament/partials/passkey-sign-in). */
function start(box: HTMLElement): void {
    const button = box.querySelector('button');
    const message = box.querySelector<HTMLElement>('[role="alert"]');
    if (!button || !message || !Passkeys.isSupported()) return;

    const checkbox = document.querySelector<HTMLInputElement>('form input[type="checkbox"]');
    const options = { remember: () => checkbox?.checked ?? false, routes: { submit: box.dataset.submit } };
    const signIn = async (attempt: () => ReturnType<typeof Passkeys.autofill>, tapped: boolean) => {
        message.hidden = true;
        try {
            const response = await attempt();
            if (response?.redirect) window.location.assign(response.redirect);
        } catch (error) {
            const problem = problemOf(error);
            if (reloadIfStale(error) || problem === null) return;
            // The suggestion above the keyboard starts by itself, so when it can't, nobody needs to know.
            if (!tapped && problem !== 'unknown') return;
            message.textContent = (problem === 'unknown' ? box.dataset.unknown : box.dataset.failed) ?? '';
            message.hidden = false;
        }
    };

    button.addEventListener('click', () => void signIn(() => Passkeys.verify(options), true));
    box.hidden = false;

    // The phone offers the saved passkey above the keyboard as well.
    const email = document.querySelector<HTMLInputElement>('form input[type="email"]');
    if (email) {
        email.autocomplete = 'username webauthn' as AutoFill;
        void signIn(() => Passkeys.autofill(options), false);
    }
}

document.querySelectorAll<HTMLElement>('[data-passkey-sign-in]').forEach(start);
