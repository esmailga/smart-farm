import { Link, router } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { CropIcon } from '../../Components/CropIcon';
import { Button, SelectField, TextField } from '../../Components/ui';
import AppLayout from '../../Layouts/AppLayout';
import { formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';

interface Totals {
    days: number;
    rain: number;
    rainy_days: number;
    tmin: number | null;
    tmax: number | null;
    lowest: number | null;
    highest: number | null;
    et0: number;
}

interface Month extends Totals {
    month: string;
    measured_days: number;
}

interface Props {
    farm: { id: string; name: string; map_url: string; weather_url: string };
    filters: { from: string; to: string; season_id: string | null };
    seasons: { value: string; label: string }[];
    report: {
        months: Month[];
        totals: Totals | null;
        crops: { crop: { id: string; code: string | null; name: string; image_url: string | null }; base: number; months: Record<string, number>; total: number }[];
        areas: { land_unit: string; crop: string | null; plants: number; mm: number; litres: number | null; per_plant: number | null }[];
    };
}

/** Weather over a period or season: rain, temperatures, ET0, degree days and water need. */
export default function WeatherReport({ farm, filters, seasons, report }: Props) {
    const { t, locale } = useTranslation();
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);
    const [season, setSeason] = useState(filters.season_id ?? '');
    const num = (value: number | null, digits = 0) => (value === null ? t('common.none') : formatNumber(value, locale, digits));
    const monthLabel = (m: string) => new Intl.DateTimeFormat(`${locale}-u-nu-latn`, { month: 'short', year: 'numeric' }).format(new Date(`${m}-15T12:00:00`));

    const filter = (event: FormEvent) => {
        event.preventDefault();
        router.get(`/farms/${farm.id}/weather/report`, season ? { season_id: season } : { from, to }, { preserveScroll: true });
    };

    const totals = report.totals;

    return (
        <AppLayout title={t('weather_report.title', { farm: farm.name })}>
            <nav className="text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
                <span className="mx-1">›</span>
                <Link href={farm.weather_url} className="hover:underline">
                    {t('weather.heading')}
                </Link>
            </nav>
            <h1 className="mt-2 text-2xl font-semibold">{t('weather_report.heading')}</h1>

            <form onSubmit={filter} className="mt-4 flex flex-wrap items-end gap-3">
                <SelectField label={t('yield.season')} value={season} onChange={(e) => setSeason(e.target.value)}>
                    <option value="">{t('yield.by_dates')}</option>
                    {seasons.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </SelectField>
                {!season && (
                    <>
                        <TextField label={t('harvest.from')} type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
                        <TextField label={t('harvest.to')} type="date" value={to} onChange={(e) => setTo(e.target.value)} />
                    </>
                )}
                <Button type="submit" variant="primary">
                    {t('harvest.show')}
                </Button>
            </form>

            {!totals ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('weather_report.empty')}</p>
            ) : (
                <>
                    <ul className="mt-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <Tile label={t('weather_report.rain')} value={t('weather.rain_mm', { value: num(totals.rain, 1) })} note={t('weather_report.rainy_days', { count: num(totals.rainy_days) })} />
                        <Tile label={t('weather_report.temperature')} value={`${t('weather.degrees', { value: num(totals.tmin, 1) })} – ${t('weather.degrees', { value: num(totals.tmax, 1) })}`} note={t('weather_report.extremes', { low: num(totals.lowest, 1), high: num(totals.highest, 1) })} />
                        <Tile label={t('weather_report.et0')} value={t('weather.et0_mm', { value: num(totals.et0) })} note={t('weather.et0_hint')} />
                        <Tile label={t('weather_report.days')} value={num(totals.days)} note={t('weather_report.days_note')} />
                    </ul>

                    <h2 className="mt-8 text-lg font-semibold">{t('weather_report.by_month')}</h2>
                    <div className="mt-2 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                        <table className="w-full text-sm">
                            <thead className="bg-stone-50 text-stone-500">
                                <tr>
                                    <th className="px-3 py-2 text-start font-medium">{t('weather_report.month')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('weather_report.rain')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('weather_report.avg_min')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('weather_report.avg_max')}</th>
                                    <th className="px-3 py-2 text-start font-medium">{t('weather_report.et0')}</th>
                                    {report.crops.map((c) => (
                                        <th key={c.crop.id} className="px-3 py-2 text-start font-medium">
                                            {t('weather_report.gdd_for', { crop: c.crop.name })}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-stone-100">
                                {report.months.map((m) => (
                                    <tr key={m.month}>
                                        <td className="px-3 py-2">
                                            {monthLabel(m.month)}
                                            {m.measured_days < m.days && <p className="text-xs text-stone-500">{t('weather_report.forecast_days', { count: num(m.days - m.measured_days) })}</p>}
                                        </td>
                                        <td className="px-3 py-2">{t('weather.rain_mm', { value: num(m.rain, 1) })}</td>
                                        <td className="px-3 py-2">{t('weather.degrees', { value: num(m.tmin, 1) })}</td>
                                        <td className="px-3 py-2">{t('weather.degrees', { value: num(m.tmax, 1) })}</td>
                                        <td className="px-3 py-2">{t('weather.et0_mm', { value: num(m.et0) })}</td>
                                        {report.crops.map((c) => (
                                            <td key={c.crop.id} className="px-3 py-2">
                                                {num(c.months[m.month] ?? null)}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {report.crops.length > 0 && (
                        <>
                            <h2 className="mt-8 text-lg font-semibold">{t('weather.gdd_heading')}</h2>
                            <ul className="mt-2 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {report.crops.map((c) => (
                                    <li key={c.crop.id} className="flex items-center gap-3 rounded-lg border border-stone-200 bg-white p-3">
                                        <CropIcon code={c.crop.code} src={c.crop.image_url} label={c.crop.name} size={32} decorative />
                                        <div>
                                            <bdi className="font-medium">{c.crop.name}</bdi>
                                            <p className="text-sm">
                                                {t('weather.gdd_value', { value: num(c.total) })} · {t('weather.gdd_base', { value: num(c.base, 1) })}
                                            </p>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}

                    {report.areas.length > 0 && (
                        <>
                            <h2 className="mt-8 text-lg font-semibold">{t('weather_report.water_heading')}</h2>
                            <div className="mt-2 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                                <table className="w-full text-sm">
                                    <thead className="bg-stone-50 text-stone-500">
                                        <tr>
                                            <th className="px-3 py-2 text-start font-medium">{t('plant.land_unit')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('crop.crop')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('weather_report.water_mm')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('weather_report.water_litres')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('weather_report.water_per_plant')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-stone-100">
                                        {report.areas.map((a, i) => (
                                            <tr key={i}>
                                                <td className="px-3 py-2">
                                                    <bdi>{a.land_unit}</bdi>
                                                </td>
                                                <td className="px-3 py-2">
                                                    <bdi>{a.crop ?? t('common.none')}</bdi>
                                                </td>
                                                <td className="px-3 py-2">{t('weather.need_mm', { value: num(a.mm) })}</td>
                                                <td className="px-3 py-2">{a.litres !== null ? t('weather.need_litres', { value: num(a.litres) }) : t('common.none')}</td>
                                                <td className="px-3 py-2">{a.per_plant !== null ? t('weather.need_per_plant', { value: num(a.per_plant) }) : t('common.none')}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <p className="mt-1 text-xs text-stone-500">{t('weather.water_note')}</p>
                        </>
                    )}
                </>
            )}
            <p className="mt-8 text-xs text-stone-500">{t('weather.attribution')}</p>
        </AppLayout>
    );
}

function Tile({ label, value, note }: { label: string; value: string; note?: string }) {
    return (
        <li className="rounded-lg border border-stone-200 bg-white p-4">
            <p className="text-sm text-stone-500">{label}</p>
            <p className="mt-1 text-xl font-semibold">{value}</p>
            {note && <p className="text-xs text-stone-500">{note}</p>}
        </li>
    );
}
