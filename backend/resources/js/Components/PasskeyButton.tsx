import { usePasskeyVerify } from '@laravel/passkeys/react';
import { useState } from 'react';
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
    routes?: { options: string; submit: string };
}

/** Opens the phone's own Face ID or fingerprint sheet. Hidden in browsers without passkeys. */
export default function PasskeyButton({ label, onDone, autofill = false, remember = false, routes }: Props) {
    const { t } = useTranslation();
    const [problem, setProblem] = useState<PasskeyProblem | null>(null);
    const { verify, isLoading, isSupported } = usePasskeyVerify({
        autofill,
        remember,
        routes,
        onSuccess: (response) => onDone(response.redirect),
        onError: (error) => {
            if (!reloadIfStale(error)) setProblem(problemOf(error));
        },
    });

    if (!isSupported) return null;

    return (
        <div className="space-y-2">
            <Button
                className="w-full"
                disabled={isLoading}
                onClick={() => {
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
