import { Link } from '@inertiajs/react';
import { useEffect, useRef, type CSSProperties } from 'react';
import { useTranslation } from '../lib/i18n';
import type { FarmNav } from '../types';
import AreaIcon from './AreaIcon';

/** The farm's own pages, each in its area's colour, in a row that slides sideways: for phones, and for workers on every screen. Others have FarmSideNav on computers. */
export default function FarmTabs({ nav, colors, className = '' }: { nav: FarmNav; colors: Record<string, string>; className?: string }) {
    const { t } = useTranslation();
    const active = useRef<HTMLAnchorElement>(null);

    // Keep the open page's tab in view when the row is wider than the screen.
    useEffect(() => {
        // Newer browsers return a promise here, which must not become the effect's clean-up.
        active.current?.scrollIntoView({ block: 'nearest', inline: 'center' });
    }, [nav.active]);

    return (
        <nav aria-label={`${t('farm_nav.title')}: ${nav.name}`} className="shrink-0 border-b border-stone-200 bg-white print:hidden">
            <ul className={`flex overflow-x-auto px-2 [scrollbar-width:none] ${className}`}>
                {nav.links.map((link) => {
                    const open = link.key === nav.active;
                    return (
                        <li key={link.key} className="shrink-0" style={{ '--area': colors[link.area] } as CSSProperties}>
                            <Link ref={open ? active : undefined} href={link.url} aria-current={open ? 'page' : undefined} className={`sf-tab ${open ? 'sf-tab-open' : ''}`}>
                                <AreaIcon name={link.key} />
                                {t(`farm_nav.${link.key}`)}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
