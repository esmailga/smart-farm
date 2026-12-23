import { useTranslation } from '../../lib/i18n';
import type { TestLayer, TestLayerMeasurement, TestReading } from '../../types/farm';

interface Props {
    layer: TestLayer | null;
    loading: boolean;
    measurement: TestLayerMeasurement | null;
    onMeasurement: (key: string) => void;
    onClose: () => void;
}

/** Chooses the measurement that colours the map, with the legend and the number of every tested area. */
export default function TestLayerPanel({ layer, loading, measurement, onMeasurement, onClose }: Props) {
    const { t, locale } = useTranslation();
    const kinds = [...new Map((layer?.measurements ?? []).map((m) => [m.kind, m.kind_label])).entries()];
    const tested: { name: string; reading: TestReading }[] = measurement
        ? [...(measurement.farm ? [{ name: t('map.tests.whole_farm'), reading: measurement.farm }] : []), ...measurement.areas.filter((a) => a.own).map((a) => ({ name: a.name, reading: a }))]
        : [];
    const date = (value: string) => new Date(`${value}T00:00:00`).toLocaleDateString(locale === 'ar' ? 'ar-u-nu-latn' : 'en-GB', { day: 'numeric', month: 'short', year: 'numeric' });

    return (
        <div className="absolute start-3 top-3 z-10 flex max-h-[50%] w-72 max-w-[calc(100%-4.5rem)] flex-col sm:max-h-[calc(100%-6rem)] overflow-hidden rounded-lg border border-stone-200 bg-white text-sm shadow-md">
            <div className="flex items-center justify-between border-b border-stone-100 px-3 py-2">
                <h2 className="font-semibold">{t('map.tests.title')}</h2>
                <button type="button" onClick={onClose} className="-my-1 -me-2 flex h-11 w-11 items-center justify-center rounded text-lg text-stone-500 hover:bg-stone-100 md:h-8 md:w-8" aria-label={t('common.close')}>
                    ×
                </button>
            </div>
            <div className="space-y-3 overflow-y-auto px-3 py-2">
                {loading && !layer ? (
                    <p className="text-stone-500">{t('map.tests.loading')}</p>
                ) : !measurement ? (
                    <p className="text-stone-500">{t('map.tests.empty')}</p>
                ) : (
                    <>
                        <label className="block">
                            <span className="mb-1 block text-xs font-medium text-stone-500">{t('map.tests.measurement')}</span>
                            <select value={measurement.key} onChange={(e) => onMeasurement(e.target.value)} className="w-full rounded-md border border-stone-300 bg-white px-2 py-1.5">
                                {kinds.map(([kind, label]) => (
                                    <optgroup key={kind} label={label}>
                                        {layer?.measurements
                                            .filter((m) => m.kind === kind)
                                            .map((m) => (
                                                <option key={m.key} value={m.key}>
                                                    {m.label}
                                                </option>
                                            ))}
                                    </optgroup>
                                ))}
                            </select>
                        </label>
                        <div className="flex flex-wrap gap-x-3 gap-y-1">
                            {layer?.levels.map((l) => (
                                <span key={l.value} className="flex items-center gap-1 text-xs">
                                    <span className="inline-block h-2.5 w-2.5 rounded-full" style={{ backgroundColor: l.color }} />
                                    {l.label}
                                </span>
                            ))}
                        </div>
                        <ul className="divide-y divide-stone-100 border-t border-stone-100">
                            {tested.map(({ name, reading }, i) => {
                                const row = (
                                    <>
                                        <span className="flex items-center gap-2">
                                            <span className="inline-block h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: reading.color }} />
                                            <bdi className="truncate font-medium">{name}</bdi>
                                            <bdi className="ms-auto shrink-0">
                                                {reading.value} {measurement.unit}
                                            </bdi>
                                        </span>
                                        <span className="block ps-[1.125rem] text-xs text-stone-500">{[reading.crop, date(reading.date), reading.depth, reading.method].filter(Boolean).join(' · ')}</span>
                                    </>
                                );
                                return (
                                    <li key={`${i}-${name}`}>
                                        {reading.url ? (
                                            <a href={reading.url} className="block py-1.5 hover:text-green-800">
                                                {row}
                                            </a>
                                        ) : (
                                            <div className="py-1.5">{row}</div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                        <p className="text-xs text-stone-500">{t('map.tests.help')}</p>
                    </>
                )}
            </div>
        </div>
    );
}
