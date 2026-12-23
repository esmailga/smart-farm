import { Head, Link, usePage } from '@inertiajs/react';
import type { CSSProperties, PropsWithChildren } from 'react';
import FarmSideNav from '../Components/FarmSideNav';
import HomeSideNav from '../Components/HomeSideNav';
import FarmTabs from '../Components/FarmTabs';
import FingerprintIcon from '../Components/FingerprintIcon';
import LanguageSwitcher from '../Components/LanguageSwitcher';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';

const link = 'flex min-h-11 items-center rounded-md px-2 text-sm text-stone-600 hover:bg-stone-100 hover:text-stone-900';

export default function AppLayout({ title, children, fullWidth = false }: PropsWithChildren<{ title: string; fullWidth?: boolean }>) {
    const { auth, farmBilling, farmNav, homeNav, areaColors } = usePage<SharedProps>().props;
    const { t, locale } = useTranslation();
    // On computers every page of a signed-in person has a side panel, which needs more room.
    const sidePanel = Boolean(farmNav ?? homeNav);
    const width = fullWidth ? '' : `mx-auto ${sidePanel ? 'max-w-7xl' : 'max-w-6xl'}`;
    const area = farmNav?.area ? areaColors[farmNav.area] : undefined;

    return (
        <div className={fullWidth ? 'flex h-dvh flex-col' : 'min-h-dvh'} style={area ? ({ '--area': area } as CSSProperties) : undefined}>
            <Head title={title} />
            <header className="shrink-0 border-b border-stone-200 bg-white print:hidden">
                <div className={`flex items-center justify-between gap-1 px-2 sm:gap-4 sm:px-4 ${width}`}>
                    <nav className="flex min-w-0 items-center sm:gap-3">
                        <Link href="/dashboard" className="flex min-h-11 shrink-0 items-center px-2">
                            <img src="/brand/mark.svg" alt={t('app_name')} className="h-8 w-8 sm:hidden" />
                            <img src={`/brand/logo-${locale}.svg`} alt={t('app_name')} className="hidden h-8 w-auto sm:block" />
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
                        {/* Admins have no room for it on a phone; it is in the admin panel's menu too. */}
                        {auth.user && (
                            <Link href="/account/passkeys" className={`${link} min-w-11 justify-center ${auth.user.is_platform_admin ? 'max-sm:hidden' : ''}`} aria-label={t('passkeys.title')} title={t('passkeys.title')}>
                                <FingerprintIcon />
                            </Link>
                        )}
                        {auth.user && (
                            <Link href="/logout" method="post" as="button" className={link}>
                                {t('nav.sign_out')}
                            </Link>
                        )}
                    </div>
                </div>
            </header>
            {farmNav && (
                <div className="md:hidden">
                    <FarmTabs nav={farmNav} colors={areaColors} className={width} />
                </div>
            )}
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
            {fullWidth ? (
                // The map puts the farm's pages in its own side panel.
                <main className="min-h-0 flex-1">{children}</main>
            ) : sidePanel ? (
                <div className={`gap-6 px-4 md:flex lg:gap-8 print:block ${width}`}>
                    <aside className="hidden w-52 shrink-0 py-8 md:block lg:w-56 print:hidden">
                        <div className="sticky top-4 max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-xl border border-stone-200 bg-white p-3">
                            {farmNav ? (
                                <>
                                    <p className="px-2 pb-2 font-semibold">
                                        <bdi>{farmNav.name}</bdi>
                                    </p>
                                    <FarmSideNav nav={farmNav} colors={areaColors} />
                                </>
                            ) : (
                                homeNav && <HomeSideNav nav={homeNav} colors={areaColors} />
                            )}
                        </div>
                    </aside>
                    <main className="sf-page min-w-0 flex-1 py-5 sm:py-8">{children}</main>
                </div>
            ) : (
                <main className={`sf-page px-4 py-5 sm:py-8 ${width}`}>{children}</main>
            )}
        </div>
    );
}
