import { usePasskeyVerify } from '@laravel/passkeys/react';
import { useRef, useState } from 'react';
import { useTranslation } from '../lib/i18n';
import { problemOf, reloadIfStale, type PasskeyProblem } from '../lib/passkeys';
import FingerprintIcon from './FingerprintIcon';
import { Alert, Button } from './ui';

interface Props {
    label: string;
    onDone: (redirect?: string) => void;
    /** Also offer the saved passkey above the keyboard, in a field with autocomplete="… webauthn". */
    autofill?: boolean;
    remember?: boolean;
    /** On the sign-in page: set apart from the password form by a line and a green outline. */
    prominent?: boolean;
    routes?: { options: string; submit: string };
}

/** Opens the phone's own Face ID or fingerprint sheet. Hidden in browsers without passkeys. */
export default function PasskeyButton({ label, onDone, autofill = false, remember = false, prominent = false, routes }: Props) {
    const { t } = useTranslation();
    const [problem, setProblem] = useState<PasskeyProblem | null>(null);
    const tapped = useRef(false);
    const { verify, isLoading, isSupported } = usePasskeyVerify({
        autofill,
        remember,
        routes,
        onSuccess: (response) => onDone(response.redirect),
        onError: (error) => {
            const found = problemOf(error);
            if (reloadIfStale(error)) return;
            // The suggestion above the keyboard starts by itself, so when it can't, nobody needs to know.
            if (tapped.current || found === 'unknown') setProblem(found);
        },
    });

    if (!isSupported) return null;

    return (
        <div className="space-y-2">
            {prominent && <div className="sf-sign-in-or">{t('auth.or')}</div>}
            <Button
                className={prominent ? 'sf-sign-in-passkey w-full' : 'w-full'}
                disabled={isLoading}
                onClick={() => {
                    tapped.current = true;
                    setProblem(null);
                    void verify();
                }}
            >
                <FingerprintIcon />
                {label}
            </Button>
            {problem && <Alert>{t(`passkeys.${problem}`)}</Alert>}
        </div>
    );
}
