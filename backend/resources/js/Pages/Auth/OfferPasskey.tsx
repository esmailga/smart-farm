import { usePasskeyRegister } from '@laravel/passkeys/react';
import { Head, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import FingerprintIcon from '../../Components/FingerprintIcon';
import { Alert, Button } from '../../Components/ui';
import { useTranslation } from '../../lib/i18n';
import { canSaveHere, deviceKind, problemOf, reloadIfStale, saveAutomatically } from '../../lib/passkeys';

/**
 * Right after a password sign-in: the phone saves a passkey by itself where it can; otherwise one
 * button opens the phone's own Face ID or fingerprint sheet.
 */
export default function OfferPasskey() {
    const { t } = useTranslation();
    const [asking, setAsking] = useState(false);
    const [leaving, setLeaving] = useState(false);
    const [failed, setFailed] = useState(false);
    const started = useRef(false);

    const name = t(`passkeys.devices.${deviceKind()}`);
    const leave = (saved: boolean) => {
        setLeaving(true);
        router.post('/passkeys/offer', { saved }, { onError: () => setLeaving(false), onNetworkError: () => setLeaving(false) });
    };

    const { register, isLoading } = usePasskeyRegister({
        onSuccess: () => leave(true),
        onError: (error) => {
            const problem = problemOf(error);
            if (problem === 'exists') leave(true);
            else if (!reloadIfStale(error)) setFailed(problem !== null);
        },
    });

    useEffect(() => {
        if (started.current) return;
        started.current = true;
        void (async () => {
            if (!(await canSaveHere())) return leave(false);
            if ((await saveAutomatically(name)) !== 'no') return leave(true);
            setAsking(true);
        })();
    }, []);

    return (
        <div className="flex min-h-dvh items-center justify-center px-4 py-6">
            <Head title={t('passkeys.offer_title')} />
            {!asking ? (
                <p role="status" className="text-stone-600">
                    {t('passkeys.preparing')}
                </p>
            ) : (
                <main className="w-full max-w-sm rounded-xl border border-stone-200 bg-white p-6 text-center shadow-sm">
                    <span className="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-green-50 text-green-800">
                        <FingerprintIcon className="h-9 w-9" />
                    </span>
                    <h1 className="mt-4 text-xl font-semibold">{t('passkeys.offer_title')}</h1>
                    <p className="mt-2 text-stone-700">{t('passkeys.offer_text')}</p>
                    <p className="mt-2 text-sm text-stone-600">{t('passkeys.offer_private')}</p>
                    {failed && (
                        <div className="mt-4 text-start">
                            <Alert>{t('passkeys.failed')}</Alert>
                        </div>
                    )}
                    <div className="mt-6 space-y-2">
                        <Button
                            variant="primary"
                            className="w-full"
                            disabled={isLoading || leaving}
                            onClick={() => {
                                setFailed(false);
                                void register(name);
                            }}
                        >
                            {isLoading ? t('passkeys.saving') : t('passkeys.save')}
                        </Button>
                        <Button variant="ghost" className="w-full" disabled={leaving} onClick={() => leave(false)}>
                            {t('passkeys.later')}
                        </Button>
                    </div>
                </main>
            )}
        </div>
    );
}
