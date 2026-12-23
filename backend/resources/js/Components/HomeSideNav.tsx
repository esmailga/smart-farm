import { Link, usePage } from '@inertiajs/react';
import type { CSSProperties, PropsWithChildren } from 'react';
import { useTranslation } from '../lib/i18n';
import type { HomeNav, SharedProps } from '../types';
import AreaIcon from './AreaIcon';

/** The side panel of pages that belong to no farm: the main pages, each farm with its own pages, and the panels. */
export default function HomeSideNav({ nav, colors }: { nav: HomeNav; colors: Record<string, string> }) {
    const { props, url } = usePage<SharedProps>();
    const { t } = useTranslation();
    const at = url.split('?')[0];

    return (
        <nav aria-label={t('farm_nav.home')} className="divide-y divide-stone-200 *:py-2 *:first:pt-0 *:last:pb-0">
            <ul className="grid gap-1">
                <Item href="/dashboard" icon="home" color={colors.farms} open={at === '/dashboard'}>
                    {t('nav.dashboard')}
                </Item>
                <Item href="/farms" icon="farms" color={colors.farms} open={at === '/farms'}>
                    {t('nav.farms')}
                </Item>
            </ul>
            {nav.farms.length > 0 && (
                <div>
                    {nav.farms.map((farm, i) => (
                        // One farm is open at a time, so a long list stays short.
                        <details key={farm.id} name="farm-pages" open={i === 0}>
                            <summary className="flex min-h-9 cursor-pointer items-center justify-between gap-2 rounded-md px-2 text-sm font-semibold hover:bg-stone-100">
                                <bdi className="min-w-0 truncate">{farm.name}</bdi>
                                <Chevron />
                            </summary>
                            <ul className="grid gap-1 py-1">
                                {farm.links.map((link) => (
                                    <Item key={link.key} href={link.url} icon={link.key} color={colors[link.area]}>
                                        {t(`farm_nav.${link.key}`)}
                                    </Item>
                                ))}
                            </ul>
                        </details>
                    ))}
                </div>
            )}
            {(nav.organizations.length > 0 || props.auth.user?.is_platform_admin) && (
                <ul className="grid gap-1">
                    {nav.organizations.map((organization) => (
                        <Item key={organization.id} href={organization.url} icon="organization" color={colors.people} outside>
                            {nav.organizations.length > 1 ? <bdi>{organization.name}</bdi> : t('nav.organization_panel')}
                        </Item>
                    ))}
                    {props.auth.user?.is_platform_admin && (
                        <Item href="/admin" icon="admin" color={colors.system} outside>
                            {t('nav.admin_panel')}
                        </Item>
                    )}
                </ul>
            )}
        </nav>
    );
}

/** The panels are a different app, so they are opened with a full page load. */
function Item({ href, icon, color, open = false, outside = false, children }: PropsWithChildren<{ href: string; icon: Parameters<typeof AreaIcon>[0]['name']; color?: string; open?: boolean; outside?: boolean }>) {
    const Tag = outside ? 'a' : Link;
    return (
        <li style={{ '--area': color } as CSSProperties}>
            <Tag href={href} aria-current={open ? 'page' : undefined} className={`sf-side-link ${open ? 'sf-side-link-open' : ''}`}>
                <AreaIcon name={icon} />
                {children}
            </Tag>
        </li>
    );
}

/** Shows that a farm's pages can be opened below its name; it turns when they are. */
function Chevron() {
    return (
        <svg viewBox="0 0 24 24" aria-hidden="true" className="h-4 w-4 shrink-0 text-stone-500 transition-transform [details[open]_&]:rotate-180" fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
            <path d="m6 9 6 6 6-6" />
        </svg>
    );
}
