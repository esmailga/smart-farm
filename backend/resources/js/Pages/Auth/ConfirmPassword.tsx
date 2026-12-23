import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import PasskeyButton from '../../Components/PasskeyButton';
import { Button, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { useTranslation } from '../../lib/i18n';

const routes = { options: '/passkeys/confirm/options', submit: '/passkeys/confirm' };

export default function ConfirmPassword({ has_passkey }: { has_passkey: boolean }) {
    const { t } = useTranslation();
    const form = useForm({ password: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/confirm-password', { onError: () => form.reset('password') });
    };

    return (
        <AppLayout title={t('passkeys.confirm_title')}>
            <div className="mx-auto max-w-sm rounded-xl border border-stone-200 bg-white p-6">
                <h1 className="text-xl font-semibold">{t('passkeys.confirm_title')}</h1>
                <p className="mt-1 text-stone-600">{t('passkeys.confirm_text')}</p>
                <form onSubmit={submit} className="mt-4 space-y-4" noValidate>
                    <TextField label={t('auth.password')} type="password" dir="ltr" autoComplete="current-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} error={form.errors.password} />
                    <Button type="submit" variant="primary" className="w-full" disabled={form.processing}>
                        {t('passkeys.confirm')}
                    </Button>
                </form>
                {has_passkey && (
                    <div className="mt-2">
                        <PasskeyButton label={t('passkeys.confirm_passkey')} routes={routes} onDone={() => window.location.assign('/account/passkeys')} />
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
