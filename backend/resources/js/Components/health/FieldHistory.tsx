import { useState } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { HistoryCategory } from '../../types/health';

/** What happened around a case in the last 12 months, one category at a time. */
export default function FieldHistory({ categories }: { categories: HistoryCategory[] }) {
    const { t, locale } = useTranslation();
    const [selected, setSelected] = useState(() => (categories.find((c) => c.count > 0) ?? categories[0])?.key);
    const category = categories.find((c) => c.key === selected);
    if (!category) return null;

    return (
        <section className="rounded-xl border border-stone-200 bg-white p-4">
            <h2 className="text-sm font-semibold text-stone-700">{t('cases.field_history')}</h2>
            <div className="mt-2 flex flex-wrap gap-1.5">
                {categories.map((c) => (
                    <button
                        key={c.key}
                        type="button"
                        aria-pressed={c.key === selected}
                        onClick={() => setSelected(c.key)}
                        className={`min-h-11 rounded-full px-3 py-1 text-sm ring-1 md:min-h-8 ${c.key === selected ? 'bg-green-700 text-white ring-green-700' : 'bg-white text-stone-700 ring-stone-300 hover:bg-stone-50'}`}
                    >
                        {c.label}
                        {c.count > 0 && <span className="ms-1 opacity-70">{formatNumber(c.count, locale)}</span>}
                    </button>
                ))}
            </div>
            {category.entries.length === 0 ? (
                <p className="mt-3 text-sm text-stone-500">{category.empty}</p>
            ) : (
                <ul className="mt-3 space-y-3 text-sm">
                    {category.entries.map((entry, index) => (
                        <li key={index} className={entry.kind === 'plan' ? 'rounded-md bg-stone-50 p-2' : ''}>
                            {!entry.kind && <p className="text-xs text-stone-500">{formatDate(entry.date, locale)}</p>}
                            <p className={`font-medium ${entry.warning ? 'text-red-700' : ''}`}>
                                <bdi>{entry.title}</bdi>
                            </p>
                            {entry.details.length > 0 && (
                                <ul className="mt-1 flex flex-wrap gap-1">
                                    {entry.details.map((detail, i) => (
                                        <li key={i} className="rounded bg-stone-100 px-1.5 py-0.5 text-xs text-stone-700">
                                            <bdi>{detail}</bdi>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {(entry.area || entry.by) && (
                                <p className="mt-0.5 text-xs text-stone-500">
                                    {entry.area && <bdi>{entry.area}</bdi>}
                                    {entry.area && entry.by && ' · '}
                                    {entry.by && <bdi>{entry.by}</bdi>}
                                </p>
                            )}
                            {entry.applications?.map((a, i) => (
                                <p key={i} className="mt-0.5 text-xs">
                                    {formatDate(a.date, locale)}: <bdi>{a.products || '—'}</bdi>
                                </p>
                            ))}
                            {entry.body && <p className="mt-0.5 whitespace-pre-line text-stone-600">{entry.body}</p>}
                        </li>
                    ))}
                </ul>
            )}
            {category.count > category.entries.length && (
                <p className="mt-3 text-xs text-stone-500">
                    {t('cases.history_more', { shown: formatNumber(category.entries.length, locale), count: formatNumber(category.count, locale) })}
                </p>
            )}
        </section>
    );
}
