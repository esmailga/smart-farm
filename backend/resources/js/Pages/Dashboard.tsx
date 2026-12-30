import { Link, router, usePage } from '@inertiajs/react';
import { type CSSProperties, useMemo, useState } from 'react';
import FarmFigures, { type Chosen, type Figures, type Scope } from '../Components/dashboard/FarmFigures';
import FarmLinks from '../Components/FarmLinks';
import TaskCard, { canFinishHere, taskArea, taskPageLabel } from '../Components/TaskCard';
import { Alert, Button, buttonClass } from '../Components/ui';
import AppLayout from '../Layouts/AppLayout';
import { formatNumber } from '../lib/format';
import { http } from '../lib/http';
import { useTranslation } from '../lib/i18n';
import type { FarmPageLink, SharedProps } from '../types';
import type { MapTask } from '../types/farm';

interface DashboardTask extends MapTask {
    farm_id: string;
    farm: string;
    map_url: string | null;
    complete_url: string;
}

interface TaskCategoryGroup {
    kind: string;
    label: string;
    tasks: DashboardTask[];
}

interface TaskFarmGroup {
    id: string;
    name: string;
    count: number;
    categories: TaskCategoryGroup[];
}

/** Groups dashboard tasks by farm, then by category inside each farm, preserving task urgency order within each category. */
function groupTasksByFarmAndCategory(tasks: DashboardTask[], locale: string): TaskFarmGroup[] {
    const farms = new Map<string, { id: string; name: string; count: number; categories: Map<string, TaskCategoryGroup> }>();

    for (const task of tasks) {
        const farmKey = task.farm_id || task.farm;
        let farmGroup = farms.get(farmKey);
        if (!farmGroup) {
            farmGroup = { id: farmKey, name: task.farm, count: 0, categories: new Map() };
            farms.set(farmKey, farmGroup);
        }

        let category = farmGroup.categories.get(task.kind);
        if (!category) {
            category = { kind: task.kind, label: task.kind_label, tasks: [] };
            farmGroup.categories.set(task.kind, category);
        }

        farmGroup.count += 1;
        category.tasks.push(task);
    }

    return Array.from(farms.values())
        .sort((a, b) => a.name.localeCompare(b.name, locale))
        .map((farm) => ({
            id: farm.id,
            name: farm.name,
            count: farm.count,
            categories: Array.from(farm.categories.values()).sort((a, b) => a.label.localeCompare(b.label, locale)),
        }));
}

interface Props {
    /** Organizations the person runs as an owner or manager; the figures are shown to them only. */
    scopes: Scope[];
    chosen: Chosen | null;
    analytics?: Figures | null;
    tasks: DashboardTask[];
    more_tasks: number;
    farms: { id: string; name: string; links: FarmPageLink[] }[];
    in_organization: boolean;
    organizations: { id: string; name: string; url: string }[];
}

/** The first page after signing in: the farms in figures for those who run them, what to do today, then the farms and the organizations' panels. */
export default function Dashboard({ scopes, chosen, analytics, tasks, more_tasks, farms, in_organization, organizations }: Props) {
    const { auth, areaColors } = usePage<SharedProps>().props;
    const { t, locale } = useTranslation();
    const [busy, setBusy] = useState<string | null>(null);
    const [choosing, setChoosing] = useState(false);
    const [notice, setNotice] = useState<{ tone: 'success' | 'error'; text: string } | null>(null);
    const groupedTasks = useMemo(() => groupTasksByFarmAndCategory(tasks, locale), [tasks, locale]);

    const finish = async (task: DashboardTask) => {
        setBusy(task.id);
        try {
            await http.post(task.complete_url);
            setNotice({ tone: 'success', text: t('dashboard.task_done', { title: task.title }) });
            router.reload({ only: ['tasks', 'more_tasks', 'analytics'] });
        } catch {
            setNotice({ tone: 'error', text: t('dashboard.task_failed') });
        } finally {
            setBusy(null);
        }
    };

    // On computers the side panel lists the farms.
    const farmList = farms.length > 0 && (
        <section className="mt-6 md:hidden">
            <h2 className="text-lg font-medium">{t('dashboard.my_farms')}</h2>
            <ul className="mt-3 space-y-3">
                {farms.map((farm) => (
                    <li key={farm.id}>
                        <details open={farms.length === 1} className="rounded-lg border border-stone-200 bg-white px-4">
                            <summary className="cursor-pointer font-medium">
                                <bdi>{farm.name}</bdi>
                            </summary>
                            <div className="pb-4 pt-1">
                                <FarmLinks links={farm.links} />
                            </div>
                        </details>
                    </li>
                ))}
            </ul>
        </section>
    );

    return (
        <AppLayout title={t('dashboard.title')}>
            <h1 className="text-2xl font-semibold">{t('dashboard.welcome', { name: auth.user?.name ?? '' })}</h1>
            {farms.length > 0 && <p className="mt-1 text-stone-600">{t('dashboard.subtitle')}</p>}
            {notice && (
                <div className="mt-3">
                    <Alert tone={notice.tone}>{notice.text}</Alert>
                </div>
            )}

            {chosen && farmList}
            {chosen && (
                <FarmFigures
                    scopes={scopes}
                    chosen={chosen}
                    data={analytics ?? null}
                    links={farms.find((f) => f.id === chosen.farm)?.links ?? []}
                    busy={choosing}
                    onChoose={(kind, id) =>
                        router.get(
                            window.location.pathname,
                            { [kind]: id },
                            { only: ['chosen', 'analytics'], preserveScroll: true, preserveState: true, onStart: () => setChoosing(true), onFinish: () => setChoosing(false) },
                        )
                    }
                />
            )}

            {farms.length > 0 && (
                <section className="mt-8">
                    <h2 className="text-lg font-medium">{t('dashboard.my_tasks')}</h2>
                    {tasks.length === 0 ? (
                        <p className="mt-2 rounded-lg border border-dashed border-stone-300 p-5 text-center text-stone-600">{t('dashboard.no_tasks')}</p>
                    ) : (
                        <div className="mt-4 space-y-6">
                            {groupedTasks.map((farmGroup) => (
                                <div key={farmGroup.id} className="space-y-4">
                                    <h3 className="flex items-center justify-between gap-2 border-b border-stone-200 pb-1.5 text-base font-semibold text-stone-900">
                                        <span className="border-s-4 border-green-700 ps-2.5">
                                            <bdi>{farmGroup.name}</bdi>
                                        </span>
                                        <span className="rounded-full bg-stone-100 px-2 py-0.5 text-xs font-medium text-stone-600">
                                            {formatNumber(farmGroup.count, locale)}
                                        </span>
                                    </h3>
                                    <div className="space-y-4 ps-1">
                                        {farmGroup.categories.map((category) => (
                                            <div key={category.kind}>
                                                <h4
                                                    style={{ '--area': areaColors[taskArea(category.kind)] } as CSSProperties}
                                                    className="mb-2 flex items-center gap-2 text-sm font-semibold text-stone-700"
                                                >
                                                    <span className="h-2.5 w-2.5 shrink-0 rounded-full bg-(--area)" aria-hidden="true" />
                                                    <span>{category.label}</span>
                                                    <span className="rounded-full bg-stone-100 px-1.5 py-0.5 text-xs font-medium text-stone-500">
                                                        {formatNumber(category.tasks.length, locale)}
                                                    </span>
                                                </h4>
                                                <ul className="grid items-start gap-3 md:grid-cols-2">
                                                    {category.tasks.map((task) => {
                                                        // Fertilizer and watering are finished by recording amounts, on the map.
                                                        const onMap = task.kind === 'fertilizer' || task.kind === 'irrigation';
                                                        return (
                                                            <TaskCard
                                                                key={task.id}
                                                                task={task}
                                                                showKind={false}
                                                                place={<bdi>{task.land_unit ?? t('tasks.whole_farm')}</bdi>}
                                                            >
                                                                <div className="mt-2 flex flex-wrap gap-2">
                                                                    {task.action_url && (
                                                                        <a href={task.action_url} className={buttonClass('primary')}>
                                                                            {taskPageLabel(task, t)}
                                                                        </a>
                                                                    )}
                                                                    {canFinishHere(task) && !onMap && (
                                                                        <Button variant="primary" disabled={busy === task.id} onClick={() => void finish(task)}>
                                                                            {t('tasks.mark_done')}
                                                                        </Button>
                                                                    )}
                                                                    {task.map_url && (
                                                                        <Link href={task.map_url} className={buttonClass(onMap && canFinishHere(task) ? 'primary' : 'secondary')}>
                                                                            {onMap && canFinishHere(task) ? t('dashboard.record_on_map') : t('dashboard.show_on_map')}
                                                                        </Link>
                                                                    )}
                                                                </div>
                                                            </TaskCard>
                                                        );
                                                    })}
                                                </ul>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                    {more_tasks > 0 && <p className="mt-2 text-sm text-stone-600">{t('dashboard.more_tasks', { count: formatNumber(more_tasks, locale) })}</p>}
                </section>
            )}

            {!chosen && farmList}

            {auth.user?.is_platform_admin && (
                <section className="mt-6">
                    <p className="text-stone-600">{t('dashboard.admin_intro')}</p>
                    <ul className="mt-3 grid gap-3 sm:grid-cols-2">
                        {[
                            { href: '/admin', title: t('nav.admin_panel'), text: t('dashboard.admin_panel_text') },
                            { href: '/farms', title: t('nav.farms'), text: t('dashboard.admin_farms_text') },
                        ].map((card) => (
                            <li key={card.href}>
                                <a href={card.href} className="block h-full rounded-lg border border-stone-200 border-s-4 border-s-green-700 bg-white p-4 hover:border-green-600">
                                    <span className="font-medium">{card.title}</span>
                                    <span className="mt-1 block text-sm text-stone-600">{card.text}</span>
                                </a>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {/* A platform admin works on every organization without belonging to one. */}
            {(organizations.length > 0 || (!in_organization && !auth.user?.is_platform_admin)) && (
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
                                        <span className="mt-1 block text-sm text-green-800">{t('nav.organization_panel')}</span>
                                    </a>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}
        </AppLayout>
    );
}
