import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import LanguageSwitcher from '../../Components/LanguageSwitcher';
import PasskeyButton from '../../Components/PasskeyButton';
import { useTranslation } from '../../lib/i18n';

export default function Login() {
    const { t } = useTranslation();
    const form = useForm({ email: '', password: '', remember: false });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post('/login', { onFinish: () => form.reset('password') });
    };

    return (
        <div className="flex min-h-screen items-center justify-center px-4">
            <Head title={t('auth.title')} />
            <div className="w-full max-w-sm rounded-xl border border-stone-200 bg-white p-6 shadow-sm">
                <h1 className="text-xl font-semibold text-green-800">{t('app_name')}</h1>
                <p className="mt-1 text-sm text-stone-500">{t('auth.title')}</p>

                <form onSubmit={submit} className="mt-6 space-y-4" noValidate>
                    <div>
                        <label htmlFor="email" className="block text-sm font-medium">
                            {t('auth.email')}
                        </label>
                        <input
                            id="email"
                            type="email"
                            dir="ltr"
                            autoComplete="username webauthn"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            className="mt-1 w-full rounded-md border border-stone-300 sf-tap px-3 py-2 text-start"
                        />
                        {form.errors.email && <p className="mt-1 text-sm text-red-600">{form.errors.email}</p>}
                    </div>
                    <div>
                        <label htmlFor="password" className="block text-sm font-medium">
                            {t('auth.password')}
                        </label>
                        <input
                            id="password"
                            type="password"
                            dir="ltr"
                            autoComplete="current-password"
                            value={form.data.password}
                            onChange={(e) => form.setData('password', e.target.value)}
                            className="mt-1 w-full rounded-md border border-stone-300 sf-tap px-3 py-2 text-start"
                        />
                        {form.errors.password && <p className="mt-1 text-sm text-red-600">{form.errors.password}</p>}
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                        {t('auth.remember')}
                    </label>
                    <button type="submit" disabled={form.processing} className="w-full rounded-md bg-green-700 sf-tap px-4 py-2 font-medium text-white hover:bg-green-800 disabled:opacity-50">
                        {t('auth.submit')}
                    </button>
                </form>

                <div className="mt-3">
                    <PasskeyButton label={t('passkeys.sign_in')} autofill remember={form.data.remember} onDone={(redirect) => window.location.assign(redirect ?? '/dashboard')} />
                </div>

                <div className="mt-6 flex justify-center">
                    <LanguageSwitcher />
                </div>
            </div>
        </div>
    );
}
