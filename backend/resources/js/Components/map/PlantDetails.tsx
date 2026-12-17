import type { ReactNode } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { Plant } from '../../types/farm';
import { CropIcon } from '../CropIcon';

/** Read-only plant facts, shared by the map side panel and the plant card page. */
export default function PlantDetails({ plant }: { plant: Plant }) {
    const { t, locale } = useTranslation();
    const dash = t('common.none');
    const cm = (value: number | null) => (value === null ? dash : t('units.cm', { value: formatNumber(value, locale, 1) }));

    const path = plant.land_unit_path.length
        ? plant.land_unit_path.map((p, i) => (
              <span key={p.id}>
                  {i > 0 && ' › '}
                  <bdi>{p.name}</bdi>
              </span>
          ))
        : dash;

    const rows: [string, ReactNode][] = [
        [t('crop.variety'), plant.variety_name ? <bdi>{plant.variety_name}</bdi> : dash],
        ...(plant.rootstock_name ? ([[t('crop.rootstock'), <bdi key="rootstock">{plant.rootstock_name}</bdi>]] as [string, ReactNode][]) : []),
        ...(plant.stems
            ? ([
                  [
                      t('stems.section'),
                      t(plant.stems.with_bunch > 0 ? 'stems.summary_bunches' : 'stems.summary', {
                          standing: formatNumber(plant.stems.standing, locale),
                          max: formatNumber(plant.stems.max, locale),
                          bunches: formatNumber(plant.stems.with_bunch, locale),
                      }),
                  ],
              ] as [string, ReactNode][])
            : []),
        [t('plant.land_unit'), path],
        [t('plant.row_no'), plant.row_no === null ? dash : formatNumber(plant.row_no, locale)],
        [t('plant.position_no'), plant.position_no === null ? dash : formatNumber(plant.position_no, locale)],
        [t('plant.planted_at'), plant.planted_at ? formatDate(plant.planted_at, locale) : dash],
        [t('plant.source'), plant.source ?? dash],
        [t('plant.health_score'), plant.health_score === null ? dash : t('plant.health_score_value', { value: formatNumber(plant.health_score, locale) })],
        [t('plant.height_cm'), cm(plant.height_cm)],
        [t('plant.canopy_diameter_cm'), cm(plant.canopy_diameter_cm)],
        [t('plant.trunk_circumference_cm'), cm(plant.trunk_circumference_cm)],
        [t('plant.location'), plant.latitude !== null && plant.longitude !== null ? `${plant.latitude.toFixed(7)}, ${plant.longitude.toFixed(7)}` : dash],
    ];

    return (
        <div>
            <div className="mb-3 flex items-center gap-3 rounded-lg bg-stone-50 p-2">
                <CropIcon code={plant.crop?.code} src={plant.crop?.image_url} label={plant.crop?.name ?? t('crop.no_crop')} size={44} decorative />
                <div>
                    <p className="text-xs text-stone-500">{t('crop.crop')}</p>
                    <p className="font-semibold">
                        <bdi>{plant.crop?.name ?? t('crop.no_crop')}</bdi>
                    </p>
                </div>
            </div>
            <div className="flex items-center gap-2">
                <span className="h-3 w-3 rounded-full" style={{ backgroundColor: plant.status_color }} />
                <span className="font-medium">{plant.status_label}</span>
            </div>
            {plant.safety?.no_entry && <p className="mt-2 rounded-md bg-red-50 px-2 py-1.5 text-sm font-medium text-red-800 ring-1 ring-red-200">⚠ {plant.safety.no_entry}</p>}
            {plant.safety?.no_harvest && <p className="mt-2 rounded-md bg-amber-50 px-2 py-1.5 text-sm text-amber-900 ring-1 ring-amber-200">{plant.safety.no_harvest}</p>}
            <dl className="mt-3 divide-y divide-stone-100 text-sm">
                {rows.map(([label, value]) => (
                    <div key={label} className="flex justify-between gap-3 py-1.5">
                        <dt className="text-stone-500">{label}</dt>
                        <dd className="text-end font-medium" dir={label === t('plant.location') ? 'ltr' : undefined}>
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
            {plant.growth && (plant.growth.calendar || plant.growth.last) && (
                <div className="mt-3 rounded-md border border-stone-200 p-2 text-sm">
                    <p className="font-medium">{t('stage.growth')}</p>
                    {plant.growth.calendar && (
                        <p className="mt-1 text-stone-600">
                            {t('stage.expected_now')}: <span className="font-medium text-stone-900">{plant.growth.expected.length ? plant.growth.expected.join(locale === 'ar' ? '، ' : ', ') : t('stage.expected_unknown')}</span>
                        </p>
                    )}
                    {plant.growth.last && (
                        <p className="mt-1 text-stone-600">
                            {t('stage.last_recorded')}: <span className="font-medium text-stone-900">{plant.growth.last.stage}</span> · {formatDate(plant.growth.last.observed_on, locale)}
                            {plant.growth.last.deviation_days !== null && plant.growth.last.deviation_days !== 0 && (
                                <span className="ms-1 text-amber-700">
                                    ({t(plant.growth.last.deviation_days < 0 ? 'stage.ahead' : 'stage.behind', { days: formatNumber(Math.abs(plant.growth.last.deviation_days), locale) })})
                                </span>
                            )}
                        </p>
                    )}
                </div>
            )}
            {plant.notes && <p className="mt-3 whitespace-pre-line rounded-md bg-stone-50 p-2 text-sm">{plant.notes}</p>}
        </div>
    );
}
