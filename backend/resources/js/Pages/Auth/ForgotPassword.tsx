import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import SignInLayout from '../../Components/SignInLayout';
import { TextField } from '../../Components/ui';
import { useTranslation } from '../../lib/i18n';

export default function ForgotPassword({ sent }: { sent: boolean }) {
    const { t } = useTranslation();
    const form = useForm({ email: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/forgot-password');
    };

    return (
        <SignInLayout title={t('auth.forgot_title')} footer={t('auth.no_email')}>
            <h1 className="text-2xl font-extrabold">{t('auth.forgot_title')}</h1>
            {sent ? (
                <p role="status" className="mt-3 rounded-lg border border-green-200 bg-green-50 p-3 text-green-900">
                    {t('auth.link_sent')}
                </p>
            ) : (
                <>
                    <p className="mt-1.5 text-stone-600">{t('auth.forgot_hint')}</p>
                    <form onSubmit={submit} className="mt-6 space-y-4" noValidate>
                        <TextField label={t('auth.email')} type="email" dir="ltr" autoComplete="username" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} error={form.errors.email} />
                        <button type="submit" disabled={form.processing} className="min-h-13 w-full rounded-xl bg-green-700 px-4 font-bold text-white transition hover:bg-green-800 disabled:opacity-50">
                            {t('auth.send_link')}
                        </button>
                    </form>
                </>
            )}
            <Link href="/login" className="mt-4 inline-flex min-h-11 items-center font-medium text-green-800 underline">
                {t('auth.back')}
            </Link>
        </SignInLayout>
    );
}
