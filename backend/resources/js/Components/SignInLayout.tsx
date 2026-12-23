import { Head, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';

/** The logo's four plots, each standing for a part of the system. */
const FEATURES = [
    { key: 'health', color: '#FFFFFF', path: 'M6 0H7C58.36 0 100 41.64 100 93V94C100 94.11 100 94.22 99.99 94.33L44.83 39.17Q44.27 38.61 43.53 38.3Q42.8 38 42 38Q41.2 38 40.47 38.3Q39.73 38.61 39.17 39.17Q38.61 39.73 38.3 40.47Q38 41.2 38 42Q38 42.8 38.3 43.53Q38.61 44.27 39.17 44.83L94.33 99.99C94.22 100 94.11 100 94 100H93C41.64 100 0 58.36 0 7V6C0 2.69 2.69 0 6 0Z' },
    { key: 'harvest', color: '#F6B21B', path: 'M100 50C100 77.61 77.61 100 50 100C22.39 100 0 77.61 0 50C0 22.39 22.39 0 50 0C77.61 0 100 22.39 100 50Z' },
    { key: 'water', color: '#5CC6DB', path: 'M50 0H94C97.31 0 100 2.69 100 6V50C100 77.61 77.61 100 50 100C22.39 100 0 77.61 0 50C0 22.39 22.39 0 50 0Z' },
    { key: 'map', color: '#8EDB62', path: 'M100 0C100 55.23 55.23 100 0 100V73.33C40.5 73.33 73.33 40.5 73.33 0ZM63.33 0C63.33 34.98 34.98 63.33 0 63.33V36.67C20.25 36.67 36.67 20.25 36.67 0ZM26.67 0C26.67 14.73 14.73 26.67 0 26.67V0Z' },
];

/** The sign-in screen: the green side with the logo, and a card for the form. Styled in css/sign-in.css. */
export default function SignInLayout({ title, footer, children }: PropsWithChildren<{ title: string; footer?: string }>) {
    const { locales } = usePage<SharedProps>().props;
    const { t, locale } = useTranslation();

    const urlFor = (code: string) => {
        const url = new URL(window.location.href);
        url.searchParams.set('lang', code);
        return url.pathname + url.search;
    };

    return (
        <div className="sf-sign-in">
            <Head title={title} />
            <div className="sf-sign-in-brand">
                <img src={`/brand/logo-${locale}-white.svg`} alt={t('app_name')} className="sf-sign-in-logo" />
                <div className="sf-sign-in-about">
                    <h2>{t('auth.headline')}</h2>
                    <p>{t('tagline')}</p>
                    <ul>
                        {FEATURES.map(({ key, color, path }) => (
                            <li key={key}>
                                <svg viewBox="0 0 100 100" aria-hidden="true">
                                    <path fill={color} d={path} />
                                </svg>
                                <strong>{t(`auth.features.${key}.title`)}</strong>
                                <span>{t(`auth.features.${key}.text`)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
                <div className="sf-sign-in-mosaic" />
            </div>
            <div className="sf-sign-in-side">
                <nav aria-label={t('language')} className="sf-sign-in-languages">
                    {locales.map((option) => (
                        // Full page load so the server re-renders <html dir> and all translations.
                        <a key={option.code} href={urlFor(option.code)} lang={option.code} dir={option.dir} aria-current={option.code === locale ? 'true' : undefined}>
                            {option.name}
                        </a>
                    ))}
                </nav>
                <main className="sf-sign-in-card">{children}</main>
                {footer && <p className="sf-sign-in-foot">{footer}</p>}
            </div>
        </div>
    );
}
