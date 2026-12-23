import { usePasskeyRegister } from '@laravel/passkeys/react';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import FingerprintIcon from '../../Components/FingerprintIcon';
import { Alert, Button, Modal } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate } from '../../lib/format';
import { http, HttpError } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';
import { canSaveHere, deviceKind, problemOf, reloadIfStale } from '../../lib/passkeys';

interface SavedPasskey {
    id: string;
    name: string;
    /** Who keeps it, such as iCloud Keychain. */
    keeper: string | null;
    created_at: string;
    last_used_at: string | null;
}

/** The phones and computers that can sign in to this account with Face ID or a fingerprint. */
export default function Passkeys({ passkeys }: { passkeys: SavedPasskey[] }) {
    const { t, locale } = useTranslation();
    const [supported, setSupported] = useState<boolean | null>(null);
    const [notice, setNotice] = useState<{ tone: 'success' | 'error' | 'info'; text: string } | null>(null);
    const [removing, setRemoving] = useState<SavedPasskey | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => void canSaveHere().then(setSupported), []);

    const { register, isLoading } = usePasskeyRegister({
        onSuccess: () => {
            setNotice({ tone: 'success', text: t('passkeys.saved') });
            router.reload();
        },
        onError: (error) => {
            const problem = problemOf(error);
            if (reloadIfStale(error) || problem === null) return;
            setNotice(problem === 'exists' ? { tone: 'info', text: t('passkeys.exists') } : { tone: 'error', text: t('passkeys.failed') });
        },
    });

    const remove = async (passkey: SavedPasskey) => {
        setBusy(true);
        try {
            await http.delete(`/user/passkeys/${passkey.id}`);
            setNotice({ tone: 'success', text: t('passkeys.removed') });
            router.reload();
        } catch (error) {
            // 423: the password was given too long ago. Loading the page again asks for it.
            if (error instanceof HttpError && [401, 419, 423].includes(error.status)) window.location.reload();
            else setNotice({ tone: 'error', text: t('common.error') });
        } finally {
            setBusy(false);
            setRemoving(null);
        }
    };

    return (
        <AppLayout title={t('passkeys.title')}>
            <div className="mx-auto max-w-xl">
                <h1 className="text-2xl font-semibold">{t('passkeys.title')}</h1>
                <p className="mt-1 text-stone-600">{t('passkeys.intro')}</p>
                {notice && (
                    <div className="mt-4">
                        <Alert tone={notice.tone}>{notice.text}</Alert>
                    </div>
                )}
                {passkeys.length === 0 ? (
                    <p className="mt-4 rounded-lg border border-dashed border-stone-300 p-5 text-center text-stone-600">{t('passkeys.empty')}</p>
                ) : (
                    <ul className="mt-4 divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white">
                        {passkeys.map((passkey) => (
                            <li key={passkey.id} className="flex items-center gap-3 p-4">
                                <FingerprintIcon className="h-7 w-7 text-green-800" />
                                <div className="min-w-0 flex-1">
                                    <p className="font-medium">
                                        <bdi>{passkey.name}</bdi>
                                    </p>
                                    <p className="text-sm text-stone-600">
                                        {passkey.last_used_at ? t('passkeys.last_used', { date: formatDate(passkey.last_used_at, locale) }) : t('passkeys.never_used')}
                                    </p>
                                    <p className="text-sm text-stone-600">
                                        {t('passkeys.added', { date: formatDate(passkey.created_at, locale) })}
                                        {passkey.keeper && <> · {t('passkeys.kept_in', { keeper: passkey.keeper })}</>}
                                    </p>
                                </div>
                                <Button variant="danger-ghost" onClick={() => setRemoving(passkey)}>
                                    {t('passkeys.remove')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
                {supported === false ? (
                    <p className="mt-4 text-sm text-stone-600">{t('passkeys.unsupported')}</p>
                ) : (
                    <Button
                        variant="primary"
                        className="mt-4 w-full sm:w-auto"
                        disabled={supported === null || isLoading}
                        onClick={() => {
                            setNotice(null);
                            void register(t(`passkeys.devices.${deviceKind()}`));
                        }}
                    >
                        {isLoading ? t('passkeys.saving') : t('passkeys.add')}
                    </Button>
                )}
            </div>
            <Modal
                title={t('passkeys.remove_title')}
                open={removing !== null}
                onClose={() => setRemoving(null)}
                footer={
                    <>
                        <Button onClick={() => setRemoving(null)}>{t('common.cancel')}</Button>
                        <Button variant="danger" disabled={busy} onClick={() => removing && void remove(removing)}>
                            {t('passkeys.remove')}
                        </Button>
                    </>
                }
            >
                <p>{t('passkeys.remove_text', { name: removing?.name ?? '' })}</p>
            </Modal>
        </AppLayout>
    );
}
