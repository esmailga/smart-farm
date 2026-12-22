import { Head, Link, usePage } from '@inertiajs/react';
import type { CSSProperties, PropsWithChildren } from 'react';
import FarmTabs from '../Components/FarmTabs';
import LanguageSwitcher from '../Components/LanguageSwitcher';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';

const link = 'flex min-h-11 items-center rounded-md px-2 text-sm text-stone-600 hover:bg-stone-100 hover:text-stone-900';

export default function AppLayout({ title, children, fullWidth = false }: PropsWithChildren<{ title: string; fullWidth?: boolean }>) {
    const { auth, farmBilling, farmNav, areaColors } = usePage<SharedProps>().props;
    const { t } = useTranslation();
    const width = fullWidth ? '' : 'mx-auto max-w-6xl';
    const area = farmNav?.area ? areaColors[farmNav.area] : undefined;

    return (
        <div className={fullWidth ? 'flex h-dvh flex-col' : 'min-h-dvh'} style={area ? ({ '--area': area } as CSSProperties) : undefined}>
            <Head title={title} />
            <header className="shrink-0 border-b border-stone-200 bg-white print:hidden">
                <div className={`flex items-center justify-between gap-1 px-2 sm:gap-4 sm:px-4 ${width}`}>
                    <nav className="flex min-w-0 items-center sm:gap-3">
                        <Link href="/dashboard" className="flex min-h-11 items-center truncate px-2 font-semibold text-green-800">
                            {t('app_name')}
                        </Link>
                        {auth.user && (
                            <Link href="/farms" className={link}>
                                {t('nav.farms')}
                            </Link>
                        )}
                    </nav>
                    <div className="flex shrink-0 items-center sm:gap-2">
                        <LanguageSwitcher />
                        {auth.user?.is_platform_admin && (
                            <a href="/admin" className={link}>
                                {t('nav.admin_panel')}
                            </a>
                        )}
                        {auth.user && (
                            <Link href="/logout" method="post" as="button" className={link}>
                                {t('nav.sign_out')}
                            </Link>
                        )}
                    </div>
                </div>
            </header>
            {farmNav && farmNav.links.length > 0 && <FarmTabs nav={farmNav} colors={areaColors} className={width} />}
            {farmBilling && (
                <div
                    role="status"
                    className={`shrink-0 border-b px-4 py-2 text-sm print:hidden ${
                        farmBilling.read_only ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-900'
                    }`}
                >
                    <div className={`flex flex-wrap items-center justify-between gap-2 ${width}`}>
                        <span>{farmBilling.message}</span>
                        {farmBilling.url && (
                            <a href={farmBilling.url} className="sf-tap inline-flex items-center font-medium underline">
                                {farmBilling.action}
                            </a>
                        )}
                    </div>
                </div>
            )}
            {fullWidth ? <main className="min-h-0 flex-1">{children}</main> : <main className="sf-page mx-auto max-w-6xl px-4 py-5 sm:py-8">{children}</main>}
        </div>
    );
}
