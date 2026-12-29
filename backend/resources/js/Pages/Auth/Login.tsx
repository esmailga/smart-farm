import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import PasskeyButton from '../../Components/PasskeyButton';
import SignInLayout from '../../Components/SignInLayout';
import { useTranslation } from '../../lib/i18n';

/* Heroicons, as on the panels' sign-in pages. */
const ENVELOPE = 'M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0v.243a2.25 2.25 0 0 1-1.07 1.916l-7.5 4.615a2.25 2.25 0 0 1-2.36 0L3.32 8.91a2.25 2.25 0 0 1-1.07-1.916V6.75';
const LOCK = 'M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z';
const EYE = 'M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178ZM15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z';
const EYE_OFF = 'M3.98 8.223A10.477 10.477 0 0 0 1.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.451 10.451 0 0 1 12 4.5c4.756 0 8.773 3.162 10.065 7.498a10.522 10.522 0 0 1-4.293 5.774M6.228 6.228 3 3m3.228 3.228 3.65 3.65m7.894 7.894L21 21m-3.228-3.228-3.65-3.65m0 0a3 3 0 1 0-4.243-4.243m4.242 4.242L9.88 9.88';

function Icon({ path }: { path: string }) {
    return (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" className="h-5 w-5">
            <path d={path} />
        </svg>
    );
}

interface LoginProps {
    password_changed: boolean;
    csrf_token: string;
    old: { email: string; remember: boolean };
}

export default function Login({ password_changed, csrf_token, old }: LoginProps) {
    const { t } = useTranslation();
    const { errors } = usePage<{ errors?: Record<string, string> }>().props;
    const [email, setEmail] = useState(old.email);
    const [password, setPassword] = useState('');
    const [remember, setRemember] = useState(old.remember);
    const [revealed, setRevealed] = useState(false);
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        const reset = () => setSubmitting(false);
        window.addEventListener('pageshow', reset);
        return () => window.removeEventListener('pageshow', reset);
    }, []);

    return (
        <SignInLayout title={t('auth.title')}>
            <h1 className="text-2xl font-extrabold">{t('auth.title')}</h1>
            <p className="mt-1.5 text-stone-600">{t('auth.hint')}</p>
            {password_changed && (
                <p role="status" className="mt-3 rounded-lg border border-green-200 bg-green-50 p-3 text-green-900">
                    {t('auth.password_changed')}
                </p>
            )}

            <form method="post" action="/login" onSubmit={() => setSubmitting(true)} className="mt-6 space-y-4" noValidate>
                <input type="hidden" name="_token" value={csrf_token} />
                <div>
                    <label htmlFor="email" className="mb-1.5 block text-sm font-bold">
                        {t('auth.email')}
                    </label>
                    <div className="sf-sign-in-field">
                        <Icon path={ENVELOPE} />
                        <input
                            id="email"
                            name="email"
                            type="email"
                            dir="ltr"
                            autoComplete="username webauthn"
                            value={email}
                            onChange={(e) => setEmail(e.target.value)}
                            aria-invalid={!!errors?.email}
                            aria-describedby={errors?.email ? 'email-error' : undefined}
                        />
                    </div>
                    {errors?.email && (
                        <p id="email-error" role="alert" className="mt-1.5 text-sm text-red-700">
                            {errors.email}
                        </p>
                    )}
                </div>
                <div>
                    <label htmlFor="password" className="mb-1.5 block text-sm font-bold">
                        {t('auth.password')}
                    </label>
                    <div className="sf-sign-in-field">
                        <Icon path={LOCK} />
                        <input
                            id="password"
                            name="password"
                            type={revealed ? 'text' : 'password'}
                            dir="ltr"
                            autoComplete="current-password"
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            aria-invalid={!!errors?.password}
                            aria-describedby={errors?.password ? 'password-error' : undefined}
                        />
                        <button type="button" onClick={() => setRevealed(!revealed)} aria-label={t(revealed ? 'auth.hide_password' : 'auth.show_password')} className="sf-sign-in-reveal">
                            <Icon path={revealed ? EYE_OFF : EYE} />
                        </button>
                    </div>
                    {errors?.password && (
                        <p id="password-error" role="alert" className="mt-1.5 text-sm text-red-700">
                            {errors.password}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap items-center justify-between gap-x-4">
                    <label className="flex min-h-11 w-fit items-center gap-2.5">
                        <input type="checkbox" name="remember" value="1" className="h-5 w-5 accent-green-700" checked={remember} onChange={(e) => setRemember(e.target.checked)} />
                        {t('auth.remember')}
                    </label>
                    <Link href="/forgot-password" className="inline-flex min-h-11 items-center font-medium text-green-800 underline">
                        {t('auth.forgot')}
                    </Link>
                </div>
                <button type="submit" disabled={submitting} className="min-h-13 w-full rounded-xl bg-green-700 px-4 font-bold text-white transition hover:bg-green-800 disabled:opacity-50">
                    {t('auth.submit')}
                </button>
            </form>

            <div className="mt-5">
                <PasskeyButton prominent label={t('passkeys.sign_in')} autofill remember={remember} onDone={(redirect) => window.location.assign(redirect ?? '/dashboard')} />
            </div>
        </SignInLayout>
    );
}
