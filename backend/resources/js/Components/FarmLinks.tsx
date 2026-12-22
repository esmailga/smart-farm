import { Link, usePage } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { useTranslation } from '../lib/i18n';
import type { FarmPageLink, SharedProps } from '../types';
import AreaIcon from './AreaIcon';
import { areaChipClass } from './ui';

/** Shortcuts to a farm's pages, each in its area's colour. */
export default function FarmLinks({ links }: { links: FarmPageLink[] }) {
    const { areaColors } = usePage<SharedProps>().props;
    const { t } = useTranslation();

    return (
        <div className="flex flex-wrap gap-2">
            {links.map((link) => (
                <Link key={link.key} href={link.url} className={areaChipClass} style={{ '--area': areaColors[link.area] } as CSSProperties}>
                    <AreaIcon name={link.key} />
                    {t(`farm_nav.${link.key}`)}
                </Link>
            ))}
        </div>
    );
}
