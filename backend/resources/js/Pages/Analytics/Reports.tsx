import { Link, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import AnalyticsPage, { Card, DataTable, Empty, type AnalyticsProps } from '../../Components/analytics/AnalyticsPage';
import { Button, SelectField, TextField } from '../../Components/ui';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Named {
    id: string;
    name: string;
}

interface Filters {
    crop_id?: string | null;
    period_id?: string | null;
}

interface Saved {
    id: string;
    name: string;
    group_by: string;
    measures: string[];
    filters: Filters;
    schedule: 'weekly' | 'monthly' | null;
    recipients: string[];
    last_sent_at: string | null;
    can_edit: boolean;
    url: string;
}

interface Data {
    groups: Named[];
    measures: Named[];
    filters: { crops: Named[]; periods: Named[] };
    people: Named[];
    can_send: boolean;
    saved: Saved[];
    open_id: string | null;
    query: { group_by: string; measures: string[]; filters: Filters } | null;
    table: { title: string; columns: { label: string; type: string }[]; rows: (string | number | null)[][]; notes: string[] } | null;
    currency: string;
    store_url: string;
}

interface SaveForm {
    name: string;
    group_by: string;
    measures: string[];
    crop_id: string;
    period_id: string;
    schedule: string;
    recipients: string[];
}

export default function ReportsPage(props: AnalyticsProps<Data>) {
    if (!props.data) return <Frame {...props} />;
    // A new form for each report opened, so its choices are filled in.
    return <Builder key={props.data.open_id ?? 'new'} page={props} data={props.data} />;
}

function Frame(props: AnalyticsProps<Data>) {
    const { t } = useTranslation();
    return (
        <AnalyticsPage page={props} intro={t('analytics.reports.intro')} exportQuery={null}>
            {null}
        </AnalyticsPage>
    );
}

function Builder({ page, data }: { page: AnalyticsProps<Data>; data: Data }) {
    const { t, locale } = useTranslation();
    const open = data.saved.find((r) => r.id === data.open_id) ?? null;
    const [removing, setRemoving] = useState(false);
    const form = useForm<SaveForm>({
        name: open?.name ?? '',
        group_by: data.query?.group_by ?? 'season_area',
        measures: data.query?.measures ?? ['kg'],
        crop_id: data.query?.filters.crop_id ?? '',
        period_id: data.query?.filters.period_id ?? '',
        schedule: open?.schedule ?? '',
        recipients: open?.recipients ?? [],
    });
    const { group_by, measures, crop_id, period_id } = form.data;
    const toggle = (key: 'measures' | 'recipients', id: string) => form.setData(key, form.data[key].includes(id) ? form.data[key].filter((m) => m !== id) : [...form.data[key], id]);
    const query = { ...(open ? { report: open.id } : {}), group_by, measures, crop_id, period_id };
    const show = (event: FormEvent) => {
        event.preventDefault();
        router.get(window.location.pathname, query, { preserveScroll: true, preserveState: true });
    };
    const save = (event: FormEvent) => {
        event.preventDefault();
        if (open?.can_edit) form.put(`${data.store_url}/${open.id}`, { preserveScroll: true });
        else form.post(data.store_url, { preserveScroll: true });
    };
    const problem = (key: string) => (form.errors as Record<string, string>)[key];
    const chip = (on: boolean) => `flex min-h-9 cursor-pointer items-center gap-2 rounded-md border px-3 py-1 text-sm ${on ? 'border-green-700 bg-green-50' : 'border-stone-300 bg-white'}`;

    return (
        <AnalyticsPage
            page={page}
            intro={t('analytics.reports.intro')}
            exportQuery={data.table ? undefined : null}
            actions={
                page.urls.export && (
                    <a href={`${page.urls.export}?format=xlsx&raw=1`} className="inline-flex items-center justify-center rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium text-stone-800 hover:bg-stone-50">
                        {t('analytics.reports.raw_download')}
                    </a>
                )
            }
        >
            {data.saved.length > 0 && (
                <Card title={t('analytics.reports.saved')}>
                    <ul className="divide-y divide-stone-100">
                        {data.saved.map((r) => (
                            <li key={r.id} className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2.5 first:pt-0 last:pb-0">
                                <Link href={r.url} className={`font-medium hover:underline ${r.id === data.open_id ? 'text-stone-900' : 'text-green-700'}`}>
                                    <bdi>{r.name}</bdi>
                                </Link>
                                <span className="text-sm text-stone-600">
                                    {r.schedule ? t(`analytics.reports.sent_${r.schedule}`, { count: formatNumber(r.recipients.length, locale) }) : t('analytics.reports.not_sent')}
                                    {r.last_sent_at && ` · ${t('analytics.reports.last_sent', { date: formatDate(r.last_sent_at, locale) })}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            <Card title={open ? open.name : t('analytics.reports.build')} aside={open && <Link href={page.tabs.find((x) => x.key === 'reports')?.url ?? '#'} className="text-sm text-green-700 hover:underline">{t('analytics.reports.new')}</Link>}>
                <form onSubmit={show} className="space-y-4">
                    <div className="grid gap-4 sm:grid-cols-3">
                        <SelectField label={t('analytics.reports.row')} value={group_by} onChange={(e) => form.setData('group_by', e.target.value)}>
                            {data.groups.map((g) => (
                                <option key={g.id} value={g.id}>
                                    {g.name}
                                </option>
                            ))}
                        </SelectField>
                        <SelectField label={t('analytics.crop')} value={crop_id} onChange={(e) => form.setData('crop_id', e.target.value)}>
                            <option value="">{t('analytics.all_crops')}</option>
                            {data.filters.crops.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </SelectField>
                        <SelectField label={t('analytics.season')} value={period_id} onChange={(e) => form.setData('period_id', e.target.value)}>
                            <option value="">{t('analytics.all_seasons')}</option>
                            {data.filters.periods.map((p) => (
                                <option key={p.id} value={p.id}>
                                    {p.name}
                                </option>
                            ))}
                        </SelectField>
                    </div>
                    <fieldset>
                        <legend className="text-sm font-medium text-stone-700">{t('analytics.reports.figures')}</legend>
                        <div className="mt-1 flex flex-wrap gap-2">
                            {data.measures.map((m) => (
                                <label key={m.id} className={chip(measures.includes(m.id))}>
                                    <input type="checkbox" className="accent-green-700" checked={measures.includes(m.id)} onChange={() => toggle('measures', m.id)} />
                                    {m.name}
                                </label>
                            ))}
                        </div>
                        {problem('measures') && <p className="mt-1 text-sm text-red-600">{problem('measures')}</p>}
                    </fieldset>
                    <Button type="submit" variant="primary" disabled={measures.length === 0}>
                        {t('analytics.show')}
                    </Button>
                </form>
            </Card>

            {data.table &&
                (data.table.rows.length === 0 ? (
                    <Empty>{t('analytics.empty')}</Empty>
                ) : (
                    <Card title={data.table.title}>
                        <DataTable
                            rows={data.table.rows}
                            rowKey={(_, i) => String(i)}
                            columns={data.table.columns.map((c, i) => ({
                                label: c.type === 'money' ? `${c.label} (${data.currency})` : c.label,
                                cell: (row: (string | number | null)[]) => {
                                    const value = row[i];
                                    return value === null || value === undefined ? '—' : typeof value === 'number' ? <span dir="ltr">{formatNumber(value, locale, 2)}</span> : <bdi>{value}</bdi>;
                                },
                            }))}
                        />
                        {data.table.notes.map((n) => (
                            <p key={n} className="mt-3 text-sm text-stone-600">
                                {n}
                            </p>
                        ))}
                    </Card>
                ))}

            {data.table && (
                <Card title={open?.can_edit ? t('analytics.reports.change') : t('analytics.reports.save_title')} note={t('analytics.reports.save_note')}>
                    <form onSubmit={save} className="space-y-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <TextField label={t('analytics.reports.name')} value={form.data.name} maxLength={120} required error={problem('name')} onChange={(e) => form.setData('name', e.target.value)} />
                            {data.can_send && (
                                <SelectField label={t('analytics.reports.email')} value={form.data.schedule} error={problem('schedule')} onChange={(e) => form.setData('schedule', e.target.value)}>
                                    <option value="">{t('analytics.reports.never')}</option>
                                    <option value="weekly">{t('analytics.reports.weekly')}</option>
                                    <option value="monthly">{t('analytics.reports.monthly')}</option>
                                </SelectField>
                            )}
                        </div>
                        {data.can_send && form.data.schedule && (
                            <fieldset>
                                <legend className="text-sm font-medium text-stone-700">{t('analytics.reports.people')}</legend>
                                <div className="mt-1 flex flex-wrap gap-2">
                                    {data.people.map((p) => (
                                        <label key={p.id} className={chip(form.data.recipients.includes(p.id))}>
                                            <input type="checkbox" className="accent-green-700" checked={form.data.recipients.includes(p.id)} onChange={() => toggle('recipients', p.id)} />
                                            <bdi>{p.name}</bdi>
                                        </label>
                                    ))}
                                </div>
                                {problem('recipients') ? <p className="mt-1 text-sm text-red-600">{problem('recipients')}</p> : <p className="mt-1 text-xs text-stone-500">{t('analytics.reports.people_note')}</p>}
                            </fieldset>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" variant="primary" disabled={form.processing}>
                                {t('common.save')}
                            </Button>
                            {open?.can_edit &&
                                (removing ? (
                                    <>
                                        <Button variant="danger" onClick={() => router.delete(`${data.store_url}/${open.id}`)}>
                                            {t('analytics.reports.confirm_delete')}
                                        </Button>
                                        <Button onClick={() => setRemoving(false)}>{t('common.cancel')}</Button>
                                    </>
                                ) : (
                                    <Button variant="danger-ghost" onClick={() => setRemoving(true)}>
                                        {t('common.delete')}
                                    </Button>
                                ))}
                        </div>
                    </form>
                </Card>
            )}
        </AnalyticsPage>
    );
}
