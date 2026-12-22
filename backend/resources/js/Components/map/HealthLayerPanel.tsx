import { Link } from '@inertiajs/react';
import { useTranslation } from '../../lib/i18n';
import type { HealthLayer } from '../../types/farm';

export const UNDIAGNOSED = 'none';

interface Props {
    layer: HealthLayer | null;
    loading: boolean;
    includeClosed: boolean;
    hidden: string[];
    onIncludeClosed: (value: boolean) => void;
    onToggle: (conditionId: string) => void;
    onClose: () => void;
}

/** Filter and legend for the map's plant health layer: which diseases to show, and the severity colours. */
export default function HealthLayerPanel({ layer, loading, includeClosed, hidden, onIncludeClosed, onToggle, onClose }: Props) {
    const { t } = useTranslation();
    const conditions = [...(layer?.conditions ?? [])];
    if (layer?.cases.some((c) => c.condition_id === UNDIAGNOSED)) conditions.push({ id: UNDIAGNOSED, name: t('map.health.undiagnosed') });
    const count = (id: string) => layer?.cases.filter((c) => c.condition_id === id).length ?? 0;
    const shown = (layer?.cases ?? []).filter((c) => !hidden.includes(c.condition_id));

    return (
        <div className="absolute start-3 top-3 z-10 flex max-h-[calc(100%-6rem)] w-72 flex-col overflow-hidden rounded-lg border border-stone-200 bg-white text-sm shadow-md">
            <div className="flex items-center justify-between border-b border-stone-100 px-3 py-2">
                <h2 className="font-semibold">{t('map.health.title')}</h2>
                <button type="button" onClick={onClose} className="-my-1 -me-2 flex h-11 w-11 items-center justify-center rounded text-lg text-stone-500 hover:bg-stone-100 md:h-8 md:w-8" aria-label={t('common.close')}>
                    ×
                </button>
            </div>
            <div className="space-y-3 overflow-y-auto px-3 py-2">
                <label className="flex items-center gap-2">
                    <input type="checkbox" checked={includeClosed} onChange={(e) => onIncludeClosed(e.target.checked)} />
                    {t('map.health.include_closed')}
                </label>

                {loading && !layer ? (
                    <p className="text-stone-500">{t('map.health.loading')}</p>
                ) : conditions.length === 0 ? (
                    <p className="text-stone-500">{t('map.health.no_cases')}</p>
                ) : (
                    <fieldset>
                        <legend className="mb-1 text-xs font-medium text-stone-500">{t('map.health.show')}</legend>
                        {conditions.map((c) => (
                            <label key={c.id} className="flex items-center gap-2 py-0.5">
                                <input type="checkbox" checked={!hidden.includes(c.id)} onChange={() => onToggle(c.id)} />
                                <span className="truncate">{c.name}</span>
                                <span className="ms-auto text-xs text-stone-500">{count(c.id)}</span>
                            </label>
                        ))}
                    </fieldset>
                )}

                <div>
                    <div className="mb-1 text-xs font-medium text-stone-500">{t('map.health.severity')}</div>
                    <div className="flex flex-wrap gap-x-3 gap-y-1">
                        {(layer?.severities ?? []).map((s) => (
                            <span key={s.value} className="flex items-center gap-1 text-xs">
                                <span className="inline-block h-2.5 w-2.5 rounded-full" style={{ backgroundColor: s.color }} />
                                {s.label}
                            </span>
                        ))}
                        <span className="flex items-center gap-1 text-xs">
                            <span className="inline-block h-2.5 w-2.5 rounded-full bg-stone-300" />
                            {t('map.health.no_case')}
                        </span>
                    </div>
                </div>

                {shown.length > 0 && (
                    <ul className="divide-y divide-stone-100 border-t border-stone-100">
                        {shown.slice(0, 30).map((c) => (
                            <li key={c.id}>
                                <Link href={c.url} className="flex items-center gap-2 py-1.5 hover:text-green-800">
                                    <span className="inline-block h-2.5 w-2.5 shrink-0 rounded-full" style={{ backgroundColor: c.color }} />
                                    <bdi className="shrink-0 font-medium">{c.reference}</bdi>
                                    <span className="truncate">{c.condition ?? t('map.health.undiagnosed')}</span>
                                    <span className="ms-auto shrink-0 text-xs text-stone-500">{c.status_label}</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </div>
    );
}
