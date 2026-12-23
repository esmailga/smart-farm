import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import SignInLayout from '../../Components/SignInLayout';
import { TextField } from '../../Components/ui';
import { useTranslation } from '../../lib/i18n';

export default function ResetPassword({ token, email }: { token: string; email: string }) {
    const { t } = useTranslation();
    const form = useForm({ token, email, password: '', password_confirmation: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/reset-password', { onError: () => form.reset('password', 'password_confirmation') });
    };

    return (
        <SignInLayout title={t('auth.reset_title')}>
            <h1 className="text-2xl font-extrabold">{t('auth.reset_title')}</h1>
            <p className="mt-1.5 text-stone-600">{t('auth.reset_hint')}</p>
            <form onSubmit={submit} className="mt-6 space-y-4" noValidate>
                <TextField label={t('auth.email')} type="email" dir="ltr" autoComplete="username" value={form.data.email} readOnly error={form.errors.email} />
                <TextField label={t('auth.new_password')} type="password" dir="ltr" autoComplete="new-password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} error={form.errors.password} />
                <TextField label={t('auth.repeat_password')} type="password" dir="ltr" autoComplete="new-password" value={form.data.password_confirmation} onChange={(e) => form.setData('password_confirmation', e.target.value)} />
                <button type="submit" disabled={form.processing} className="min-h-13 w-full rounded-xl bg-green-700 px-4 font-bold text-white transition hover:bg-green-800 disabled:opacity-50">
                    {t('auth.save_password')}
                </button>
            </form>
            {form.errors.email && (
                <Link href="/forgot-password" className="mt-4 inline-flex min-h-11 items-center font-medium text-green-800 underline">
                    {t('auth.new_link')}
                </Link>
            )}
        </SignInLayout>
    );
}
