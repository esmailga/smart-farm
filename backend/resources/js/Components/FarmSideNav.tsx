import { Link } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { useTranslation } from '../lib/i18n';
import type { FarmNav } from '../types';
import AreaIcon from './AreaIcon';

/** The farm's own pages in the side panel of a computer screen, each in its area's colour. Phones have FarmTabs. */
export default function FarmSideNav({ nav, colors, columns = 1 }: { nav: FarmNav; colors: Record<string, string>; columns?: 1 | 2 }) {
    const { t } = useTranslation();

    return (
        <nav aria-label={`${t('farm_nav.title')}: ${nav.name}`}>
            <ul className={`grid gap-1 ${columns === 2 ? 'grid-cols-2' : ''}`}>
                {nav.links.map((link) => {
                    const open = link.key === nav.active;
                    return (
                        <li key={link.key} style={{ '--area': colors[link.area] } as CSSProperties}>
                            <Link href={link.url} aria-current={open ? 'page' : undefined} className={`sf-side-link ${open ? 'sf-side-link-open' : ''}`}>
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
