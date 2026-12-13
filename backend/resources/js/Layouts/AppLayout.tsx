import { Head, Link, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import LanguageSwitcher from '../Components/LanguageSwitcher';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';

export default function AppLayout({ title, children }: PropsWithChildren<{ title: string }>) {
    const { auth } = usePage<SharedProps>().props;
    const { t } = useTranslation();

    return (
        <div className="min-h-screen">
            <Head title={title} />
            <header className="border-b border-stone-200 bg-white">
                <div className="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-3">
                    <Link href="/dashboard" className="font-semibold text-green-800">
                        {t('app_name')}
                    </Link>
                    <div className="flex items-center gap-4">
                        <LanguageSwitcher />
                        {auth.user?.is_platform_admin && (
                            <a href="/admin" className="text-sm text-stone-600 hover:text-stone-900">
                                {t('nav.admin_panel')}
                            </a>
                        )}
                        {auth.user && (
                            <Link href="/logout" method="post" as="button" className="text-sm text-stone-600 hover:text-stone-900">
                                {t('nav.sign_out')}
                            </Link>
                        )}
                    </div>
                </div>
            </header>
            <main className="mx-auto max-w-6xl px-4 py-8">{children}</main>
        </div>
    );
}
