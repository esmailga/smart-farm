import { Link, usePage } from '@inertiajs/react';
import AppLayout from '../Layouts/AppLayout';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';

interface OrganizationLink {
    id: string;
    name: string;
    url: string;
}

export default function Dashboard({ organizations }: { organizations: OrganizationLink[] }) {
    const { auth } = usePage<SharedProps>().props;
    const { t } = useTranslation();

    return (
        <AppLayout title={t('dashboard.title')}>
            <h1 className="text-2xl font-semibold">{t('dashboard.welcome', { name: auth.user?.name ?? '' })}</h1>
            <p className="mt-2 text-stone-600">{t('dashboard.coming_soon')}</p>
            <Link href="/farms" className="mt-4 inline-flex rounded-md bg-green-700 px-4 py-2 text-sm font-medium text-white hover:bg-green-800">
                {t('dashboard.open_farms')}
            </Link>

            <section className="mt-8">
                <h2 className="text-lg font-medium">{t('dashboard.organizations')}</h2>
                {organizations.length === 0 ? (
                    <p className="mt-2 text-stone-600">{t('dashboard.no_organization')}</p>
                ) : (
                    <ul className="mt-3 grid gap-3 sm:grid-cols-2">
                        {organizations.map((organization) => (
                            <li key={organization.id}>
                                <a href={organization.url} className="block rounded-lg border border-stone-200 bg-white p-4 hover:border-green-600">
                                    <span className="font-medium">{organization.name}</span>
                                    <span className="mt-1 block text-sm text-green-700">{t('nav.organization_panel')}</span>
                                </a>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </AppLayout>
    );
}
