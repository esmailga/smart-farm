import { usePage } from '@inertiajs/react';
import { useCallback, useEffect } from 'react';
import type { SharedProps, TranslationTree } from '../types';

/**
 * Looks up a dotted key ("auth.title") in the shared `web` translations and
 * replaces :placeholders. A missing key is reported loudly (console.error and a
 * visible marker) so untranslated text is caught in both languages.
 */
export function translate(tree: TranslationTree, key: string, replacements: Record<string, string | number> = {}): string {
    const value = key.split('.').reduce<string | TranslationTree | undefined>(
        (node, part) => (typeof node === 'object' && node !== null ? node[part] : undefined),
        tree,
    );

    if (typeof value !== 'string') {
        console.error(`[i18n] Missing translation: web.${key}`);
        return `⟦web.${key}⟧`;
    }

    return Object.entries(replacements).reduce(
        (text, [name, replacement]) => text.replaceAll(`:${name}`, String(replacement)),
        value,
    );
}

export function useTranslation() {
    const { translations, locale, dir } = usePage<SharedProps>().props;

    // Keep <html lang/dir> in sync after client-side language changes.
    useEffect(() => {
        document.documentElement.lang = locale;
        document.documentElement.dir = dir;
    }, [locale, dir]);

    const t = useCallback(
        (key: string, replacements?: Record<string, string | number>) => translate(translations, key, replacements),
        [translations],
    );

    return { t, locale, dir };
}
