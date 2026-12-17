import { Head, Link, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import LanguageSwitcher from '../Components/LanguageSwitcher';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';

export default function AppLayout({ title, children, fullWidth = false }: PropsWithChildren<{ title: string; fullWidth?: boolean }>) {
    const { auth, farmBilling } = usePage<SharedProps>().props;
    const { t } = useTranslation();

    return (
        <div className={fullWidth ? 'flex h-screen flex-col' : 'min-h-screen'}>
            <Head title={title} />
            <header className="shrink-0 border-b border-stone-200 bg-white print:hidden">
                <div className={`mx-auto flex items-center justify-between gap-4 px-4 py-3 ${fullWidth ? '' : 'max-w-6xl'}`}>
                    <nav className="flex items-center gap-5">
                        <Link href="/dashboard" className="font-semibold text-green-800">
                            {t('app_name')}
                        </Link>
                        {auth.user && (
                            <Link href="/farms" className="text-sm text-stone-600 hover:text-stone-900">
                                {t('nav.farms')}
                            </Link>
                        )}
                    </nav>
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
            {farmBilling && (
                <div
                    role="status"
                    className={`shrink-0 border-b px-4 py-2 text-sm print:hidden ${
                        farmBilling.read_only ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-900'
                    }`}
                >
                    <div className={`mx-auto flex flex-wrap items-center justify-between gap-2 ${fullWidth ? '' : 'max-w-6xl'}`}>
                        <span>{farmBilling.message}</span>
                        {farmBilling.url && (
                            <a href={farmBilling.url} className="font-medium underline">
                                {farmBilling.action}
                            </a>
                        )}
                    </div>
                </div>
            )}
            {fullWidth ? <main className="min-h-0 flex-1">{children}</main> : <main className="mx-auto max-w-6xl px-4 py-8">{children}</main>}
        </div>
    );
}
