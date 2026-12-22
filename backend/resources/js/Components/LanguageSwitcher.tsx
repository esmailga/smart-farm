import { usePage } from '@inertiajs/react';
import type { SharedProps } from '../types';
import { useTranslation } from '../lib/i18n';

export default function LanguageSwitcher() {
    const { locales } = usePage<SharedProps>().props;
    const { t, locale } = useTranslation();

    const urlFor = (code: string) => {
        const url = new URL(window.location.href);
        url.searchParams.set('lang', code);
        return url.pathname + url.search;
    };

    return (
        <nav aria-label={t('language')} className="flex items-center text-sm">
            {locales
                .filter((option) => option.code !== locale)
                .map((option) => (
                    // Full page load so the server re-renders <html dir> and all translations.
                    <a key={option.code} href={urlFor(option.code)} lang={option.code} dir={option.dir} className="flex min-h-11 items-center rounded-md px-2 font-medium text-green-800 hover:bg-stone-100">
                        {option.name}
                    </a>
                ))}
        </nav>
    );
}
