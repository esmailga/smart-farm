import FarmLinks from '../../Components/FarmLinks';
import AppLayout from '../../Layouts/AppLayout';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import { formatArea } from '../../lib/measure';
import type { FarmPageLink } from '../../types';

interface FarmRow {
    id: string;
    name: string;
    code: string | null;
    area_m2: number | null;
    plants: number;
    land_units: number;
    links: FarmPageLink[];
}

interface OrganizationRow {
    id: string;
    name: string;
    farms: FarmRow[];
}

export default function FarmsIndex({ organizations }: { organizations: OrganizationRow[] }) {
    const { t } = useTranslation();

    return (
        <AppLayout title={t('farms.title')}>
            <h1 className="text-2xl font-semibold">{t('farms.title')}</h1>
            <p className="mt-1 text-stone-600">{t('farms.intro')}</p>

            {organizations.length === 0 && <p className="mt-8 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('farms.empty')}</p>}

            {organizations.map((organization) => (
                <section key={organization.id} className="mt-8">
                    {organizations.length > 1 && <h2 className="mb-3 text-lg font-medium">{organization.name}</h2>}
                    <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {organization.farms.map((farm) => (
                            <li key={farm.id}>
                                <div className="flex h-full flex-col gap-4 rounded-lg border border-stone-200 bg-white p-4">
                                    <FarmSummary farm={farm} />
                                    <div className="mt-auto">
                                        {!farm.links.some((link) => link.key === 'map') && <p className="mb-2 text-sm text-stone-500">{t('farms.no_map')}</p>}
                                        <FarmLinks links={farm.links} />
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
        </AppLayout>
    );
}

function FarmSummary({ farm }: { farm: FarmRow }) {
    const { t, locale } = useTranslation();

    return (
        <div>
            <div className="flex items-baseline justify-between gap-2">
                <span className="font-medium">{farm.name}</span>
                {farm.code && (
                    <span className="text-xs text-stone-500" dir="ltr">
                        {farm.code}
                    </span>
                )}
            </div>
            <dl className="mt-3 grid grid-cols-2 gap-2 text-sm">
                <div>
                    <dt className="text-stone-500">{t('farms.plants')}</dt>
                    <dd className="font-medium">{formatNumber(farm.plants, locale)}</dd>
                </div>
                <div>
                    <dt className="text-stone-500">{t('farms.areas')}</dt>
                    <dd className="font-medium">{formatNumber(farm.land_units, locale)}</dd>
                </div>
                {farm.area_m2 !== null && (
                    <div className="col-span-2">
                        <dt className="text-stone-500">{t('farms.size')}</dt>
                        <dd className="font-medium">{formatArea(farm.area_m2, locale, t)}</dd>
                    </div>
                )}
            </dl>
        </div>
    );
}
