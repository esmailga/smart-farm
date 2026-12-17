import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { CropIcon } from '../../Components/CropIcon';
import { Alert, Button, Modal, SelectField, TextField } from '../../Components/ui';
import { sky, skyEmoji } from '../../Components/weather/symbols';
import AppLayout from '../../Layouts/AppLayout';
import { formatDate, formatNumber } from '../../lib/format';
import { http, HttpError } from '../../lib/http';
import { useTranslation } from '../../lib/i18n';

interface CropRef {
    id?: string;
    code: string | null;
    name: string;
    image_url: string | null;
}

interface Day {
    date: string;
    tmin: number | null;
    tmax: number | null;
    rain: number | null;
    humidity: number | null;
    wind: number | null;
    et0: number | null;
    symbol: string | null;
}

interface Hour {
    time: string;
    temp: number | null;
    humidity: number | null;
    rain: number | null;
    wind: number | null;
    gust: number | null;
    symbol: string | null;
    spray: 'good' | 'marginal' | 'poor';
}

interface Need {
    mm: number;
    litres: number | null;
    per_plant: number | null;
}

interface CropSettings {
    crop_id: string;
    code: string | null;
    name: string;
    image_url: string | null;
    values: Record<string, number>;
    defaults: Record<string, number>;
    changed: string[];
}

interface Props {
    farm: { id: string; name: string; timezone: string; map_url: string; weather_url: string };
    location: { latitude: number; longitude: number; elevation: number | null; updated_at: string | null; history_through: string | null } | null;
    days: Day[];
    hours: Hour[];
    alerts: { id: string; kind: string; label: string; text: string; starts_at: string }[];
    degree_days: { crop: CropRef; base: number; total: number; from: string; season: string | null; days_counted: number; days_in_period: number }[];
    water: { land_unit: { id: string; name: string }; crop: CropRef | null; stage: string | null; kc: number; plants: number; area_m2: number | null; today: Need | null; tomorrow: Need | null }[];
    settings: { keys: string[]; ranges: Record<string, [number, number]>; crops: CropSettings[]; url: string } | null;
    urls: { report: string };
}

const SPRAY_COLOUR: Record<Hour['spray'], string> = {
    good: 'bg-green-500',
    marginal: 'bg-amber-400',
    poor: 'bg-red-400',
};

const ALERT_COLOUR: Record<string, string> = {
    frost: 'border-sky-300 bg-sky-50',
    heat: 'border-orange-300 bg-orange-50',
    wind: 'border-stone-300 bg-stone-50',
    heavy_rain: 'border-blue-300 bg-blue-50',
    disease_risk: 'border-purple-300 bg-purple-50',
};

/** The farm's weather: alerts, the next days, spray hours, degree days and water need. */
export default function WeatherShow({ farm, location, days, hours, alerts, degree_days, water, settings: initialSettings, urls }: Props) {
    const { t, locale } = useTranslation();
    const [settings, setSettings] = useState(initialSettings);
    const [editing, setEditing] = useState(false);
    const num = (value: number | null, digits = 0) => (value === null ? t('common.none') : formatNumber(value, locale, digits));
    const hourLabel = (iso: string) => new Intl.DateTimeFormat(`${locale}-u-nu-latn`, { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: farm.timezone }).format(new Date(iso));
    const dayLabel = (date: string) => new Intl.DateTimeFormat(`${locale}-u-nu-latn`, { weekday: 'short', day: 'numeric', month: 'short' }).format(new Date(`${date}T12:00:00`));

    return (
        <AppLayout title={t('weather.title', { farm: farm.name })}>
            <nav className="text-sm text-stone-500">
                <Link href={farm.map_url} className="hover:underline">
                    <bdi>{farm.name}</bdi>
                </Link>
            </nav>
            <div className="mt-2 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-semibold">{t('weather.heading')}</h1>
                    {location?.updated_at && <p className="mt-1 text-sm text-stone-500">{t('weather.updated', { time: formatDate(location.updated_at, locale) + ' ' + hourLabel(location.updated_at) })}</p>}
                </div>
                <div className="flex flex-wrap gap-2">
                    <Link href={urls.report} className="inline-flex items-center rounded-md border border-stone-300 bg-white px-3 py-1.5 text-sm font-medium hover:bg-stone-50">
                        {t('weather.report_link')}
                    </Link>
                    {settings && settings.crops.length > 0 && <Button onClick={() => setEditing(true)}>{t('weather.settings_button')}</Button>}
                </div>
            </div>

            {!location ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">
                    {t('weather.no_location')}{' '}
                    <Link href={farm.map_url} className="font-medium text-green-700 hover:underline">
                        {t('weather.open_map')}
                    </Link>
                </p>
            ) : days.length === 0 ? (
                <p className="mt-6 rounded-lg border border-dashed border-stone-300 p-6 text-center text-stone-600">{t('weather.not_yet')}</p>
            ) : (
                <>
                    {alerts.length > 0 && (
                        <section className="mt-6">
                            <h2 className="text-lg font-semibold">{t('weather.alerts')}</h2>
                            <ul className="mt-2 space-y-2">
                                {alerts.map((a) => (
                                    <li key={a.id} className={`rounded-lg border p-3 text-sm ${ALERT_COLOUR[a.kind] ?? 'border-stone-300 bg-white'}`}>
                                        <span className="font-semibold">{a.label}</span> · {a.text}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    <section className="mt-6">
                        <h2 className="text-lg font-semibold">{t('weather.next_days')}</h2>
                        <ul className="mt-2 flex gap-2 overflow-x-auto pb-2">
                            {days.map((d) => {
                                const kind = sky(d.symbol);
                                return (
                                    <li key={d.date} className="w-28 shrink-0 rounded-lg border border-stone-200 bg-white p-3 text-center text-sm">
                                        <p className="font-medium">{dayLabel(d.date)}</p>
                                        <p className="my-1 text-2xl" role="img" aria-label={kind ? t(`weather.sky.${kind}`) : ''} title={kind ? t(`weather.sky.${kind}`) : ''}>
                                            {skyEmoji(kind)}
                                        </p>
                                        <p>
                                            <span className="font-semibold">{t('weather.degrees', { value: num(d.tmax) })}</span> <span className="text-stone-500">{t('weather.degrees', { value: num(d.tmin) })}</span>
                                        </p>
                                        <p className="mt-1 text-xs text-blue-700">{t('weather.rain_mm', { value: num(d.rain, 1) })}</p>
                                        <p className="text-xs text-stone-600">{t('weather.wind_kmh', { value: num(d.wind) })}</p>
                                        <p className="text-xs text-stone-600" title={t('weather.et0_hint')}>
                                            {t('weather.et0_mm', { value: num(d.et0, 1) })}
                                        </p>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>

                    {hours.length > 0 && (
                        <section className="mt-6">
                            <h2 className="text-lg font-semibold">{t('weather.spray_heading')}</h2>
                            <p className="text-sm text-stone-600">{t('weather.spray_intro')}</p>
                            <div className="mt-2 overflow-x-auto rounded-lg border border-stone-200 bg-white p-3">
                                <ol className="flex min-w-max gap-0.5">
                                    {hours.map((h, i) => (
                                        <li key={h.time} className="flex w-7 flex-col items-center text-[10px] text-stone-600">
                                            <span className="h-4">{i % 3 === 0 ? hourLabel(h.time).slice(0, 2) : ''}</span>
                                            <span
                                                className={`h-6 w-full rounded-sm ${SPRAY_COLOUR[h.spray]}`}
                                                title={`${hourLabel(h.time)} · ${t(`weather.spray.${h.spray}`)} · ${t('weather.degrees', { value: num(h.temp) })} · ${t('weather.wind_kmh', { value: num(h.wind) })} · ${t('weather.rain_mm', { value: num(h.rain, 1) })}`}
                                            />
                                            <span className="mt-0.5">{h.temp !== null ? Math.round(h.temp) : ''}°</span>
                                        </li>
                                    ))}
                                </ol>
                                <ul className="mt-3 flex flex-wrap gap-4 text-xs text-stone-600">
                                    {(['good', 'marginal', 'poor'] as const).map((r) => (
                                        <li key={r} className="flex items-center gap-1">
                                            <span className={`inline-block h-3 w-3 rounded-sm ${SPRAY_COLOUR[r]}`} /> {t(`weather.spray.${r}`)}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </section>
                    )}

                    {degree_days.length > 0 && (
                        <section className="mt-6">
                            <h2 className="text-lg font-semibold">{t('weather.gdd_heading')}</h2>
                            <p className="text-sm text-stone-600">{t('weather.gdd_intro')}</p>
                            <ul className="mt-2 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                {degree_days.map((g) => (
                                    <li key={g.crop.id} className="rounded-lg border border-stone-200 bg-white p-4">
                                        <div className="flex items-center gap-2">
                                            <CropIcon code={g.crop.code} src={g.crop.image_url} label={g.crop.name} size={32} decorative />
                                            <bdi className="font-medium">{g.crop.name}</bdi>
                                        </div>
                                        <p className="mt-2 text-xl font-semibold">{t('weather.gdd_value', { value: num(g.total) })}</p>
                                        <p className="text-xs text-stone-600">
                                            {g.season ? t('weather.gdd_since_season', { season: g.season, date: formatDate(g.from, locale) }) : t('weather.gdd_since', { date: formatDate(g.from, locale) })} · {t('weather.gdd_base', { value: num(g.base, 1) })}
                                        </p>
                                        {g.days_counted < g.days_in_period && <p className="mt-1 text-xs text-amber-700">{t('weather.gdd_partial', { days: num(g.days_counted), total: num(g.days_in_period) })}</p>}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}

                    {water.length > 0 && (
                        <section className="mt-6">
                            <h2 className="text-lg font-semibold">{t('weather.water_heading')}</h2>
                            <p className="text-sm text-stone-600">{t('weather.water_intro')}</p>
                            <div className="mt-2 overflow-x-auto rounded-lg border border-stone-200 bg-white">
                                <table className="w-full text-sm">
                                    <thead className="bg-stone-50 text-stone-500">
                                        <tr>
                                            <th className="px-3 py-2 text-start font-medium">{t('plant.land_unit')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('crop.crop')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('weather.stage_kc')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('weather.today')}</th>
                                            <th className="px-3 py-2 text-start font-medium">{t('weather.tomorrow')}</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-stone-100">
                                        {water.map((w) => (
                                            <tr key={w.land_unit.id}>
                                                <td className="px-3 py-2">
                                                    <bdi>{w.land_unit.name}</bdi>
                                                    <p className="text-xs text-stone-500">{t('weather.plants', { count: num(w.plants) })}</p>
                                                </td>
                                                <td className="px-3 py-2">
                                                    <bdi>{w.crop?.name ?? t('common.none')}</bdi>
                                                </td>
                                                <td className="px-3 py-2">
                                                    {w.stage ? <bdi>{w.stage}</bdi> : t('weather.stage_unknown')}
                                                    <p className="text-xs text-stone-500">{t('weather.kc', { value: num(w.kc, 2) })}</p>
                                                </td>
                                                {[w.today, w.tomorrow].map((n, i) => (
                                                    <td key={i} className="px-3 py-2">
                                                        {n ? (
                                                            <>
                                                                <p className="font-medium">{t('weather.need_mm', { value: num(n.mm, 1) })}</p>
                                                                {n.litres !== null && <p className="text-xs text-stone-600">{t('weather.need_litres', { value: num(n.litres) })}</p>}
                                                                {n.per_plant !== null && <p className="text-xs text-stone-600">{t('weather.need_per_plant', { value: num(n.per_plant, 1) })}</p>}
                                                            </>
                                                        ) : (
                                                            t('common.none')
                                                        )}
                                                    </td>
                                                ))}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <p className="mt-1 text-xs text-stone-500">{t('weather.water_note')}</p>
                        </section>
                    )}
                </>
            )}

            <p className="mt-8 text-xs text-stone-500">{t('weather.attribution')}</p>

            {settings && editing && <SettingsDialog settings={settings} onClose={() => setEditing(false)} onSaved={(crops) => setSettings({ ...settings, crops })} />}
        </AppLayout>
    );
}

function SettingsDialog({ settings, onClose, onSaved }: { settings: NonNullable<Props['settings']>; onClose: () => void; onSaved: (crops: CropSettings[]) => void }) {
    const { t, locale } = useTranslation();
    const [cropId, setCropId] = useState(settings.crops[0]?.crop_id ?? '');
    const crop = settings.crops.find((c) => c.crop_id === cropId);
    const [values, setValues] = useState<Record<string, string>>(() => toStrings(crop));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState(false);

    function toStrings(c: CropSettings | undefined): Record<string, string> {
        return Object.fromEntries(settings.keys.map((k) => [k, c && c.changed.includes(k) ? String(c.values[k]) : '']));
    }

    const choose = (id: string) => {
        setCropId(id);
        setValues(toStrings(settings.crops.find((c) => c.crop_id === id)));
        setErrors({});
        setSaved(false);
    };

    const save = async () => {
        setSaving(true);
        setErrors({});
        setFailed(null);
        try {
            const { crops } = await http.put<{ crops: CropSettings[] }>(settings.url, { crop_id: cropId, values });
            onSaved(crops);
            setSaved(true);
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.fieldErrors());
            else setFailed(t('common.error'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal
            title={t('weather.settings_title')}
            open
            onClose={onClose}
            wide
            footer={
                <>
                    <Button onClick={onClose}>{t('common.close')}</Button>
                    <Button variant="primary" onClick={save} disabled={saving || !cropId}>
                        {saving ? t('common.saving') : t('common.save')}
                    </Button>
                </>
            }
        >
            <p className="text-sm text-stone-600">{t('weather.settings_intro')}</p>
            <div className="mt-3">
                <SelectField label={t('crop.crop')} value={cropId} onChange={(e) => choose(e.target.value)}>
                    {settings.crops.map((c) => (
                        <option key={c.crop_id} value={c.crop_id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
            </div>
            {crop && (
                <div className="mt-3 grid gap-3 sm:grid-cols-2">
                    {settings.keys.map((key) => (
                        <TextField
                            key={key}
                            label={t(`weather.setting.${key}`)}
                            type="number"
                            inputMode="decimal"
                            step="any"
                            min={settings.ranges[key][0]}
                            max={settings.ranges[key][1]}
                            value={values[key] ?? ''}
                            placeholder={formatNumber(crop.defaults[key], locale, 2)}
                            onChange={(e) => {
                                setValues({ ...values, [key]: e.target.value });
                                setSaved(false);
                            }}
                            error={errors[key] ?? errors[`values.${key}`]}
                            hint={t('weather.setting_default', { value: formatNumber(crop.defaults[key], locale, 2) })}
                        />
                    ))}
                </div>
            )}
            <div className="mt-3 space-y-2">
                {saved && <Alert tone="success">{t('common.saved')}</Alert>}
                {failed && <Alert>{failed}</Alert>}
            </div>
        </Modal>
    );
}
