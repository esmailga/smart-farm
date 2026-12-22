import { useState } from 'react';
import { formatDate, formatNumber } from '../../lib/format';
import { useTranslation } from '../../lib/i18n';
import type { MapTask } from '../../types/farm';

interface Props {
    tasks: MapTask[];
    busyId: string | null;
    onAdd: (() => void) | null;
    onComplete: (task: MapTask) => void;
    onDelete: (task: MapTask) => void;
    onShowSection: (landUnitId: string) => void;
}

/** Open (and recently finished) tasks: the worker's own, or all of the farm's for those who manage tasks. */
export default function TaskList({ tasks, busyId, onAdd, onComplete, onDelete, onShowSection }: Props) {
    const { t, locale } = useTranslation();
    const [confirmId, setConfirmId] = useState<string | null>(null);

    return (
        <section className="border-b border-stone-200 px-4 py-3">
            <div className="mb-2 flex items-center justify-between">
                <h2 className="text-sm font-semibold">{t('tasks.title')}</h2>
                {onAdd && (
                    <button type="button" onClick={onAdd} className="text-xs font-medium text-green-700 hover:underline">
                        {t('tasks.add')}
                    </button>
                )}
            </div>
            {tasks.length === 0 && <p className="text-xs text-stone-500">{t('tasks.empty')}</p>}
            <ul className="space-y-2">
                {tasks.map((task) => {
                    const done = task.status !== 'open' || task.my_part === 'done';
                    const finished = task.assignees.filter((a) => a.done).length;
                    return (
                        <li key={task.id} className={`rounded-md border px-3 py-2 text-sm ${done ? 'border-stone-100 bg-stone-50 text-stone-500' : 'border-stone-200'}`}>
                            <div className="flex items-start justify-between gap-2">
                                <p className={`font-medium leading-snug ${done ? 'line-through' : ''}`}>{task.title}</p>
                                <span className="shrink-0 rounded bg-stone-100 px-1.5 py-0.5 text-[11px] text-stone-600">{task.kind_label}</span>
                            </div>
                            <p className="mt-0.5 flex flex-wrap gap-x-2 text-xs text-stone-500">
                                {task.land_unit_id ? (
                                    <button type="button" onClick={() => onShowSection(task.land_unit_id!)} className="text-green-700 hover:underline">
                                        {task.land_unit}
                                    </button>
                                ) : (
                                    <span>{t('tasks.whole_farm')}</span>
                                )}
                                {task.due_on && (
                                    <span className={task.overdue ? 'font-medium text-red-700' : ''}>
                                        {task.overdue ? `${t('tasks.overdue')} · ` : ''}
                                        {t('tasks.due_on', {
                                            date: formatDate(task.due_on, locale),
                                        })}
                                    </span>
                                )}
                            </p>
                            {task.no_entry && <p className="mt-1 rounded bg-amber-50 px-2 py-1 text-xs font-medium text-amber-800">⚠ {task.no_entry}</p>}
                            {task.description && <p className="mt-1 whitespace-pre-line text-xs text-stone-600">{task.description}</p>}
                            {task.assignees.length > 0 && (
                                <p className="mt-1 text-xs text-stone-500">
                                    {task.assignees.map((a) => `${a.done ? '✓ ' : ''}${a.name ?? ''}`).join(locale === 'ar' ? '، ' : ', ')}
                                    {task.assignees.length > 1 &&
                                        ` · ${t('tasks.progress', { done: formatNumber(finished, locale), total: formatNumber(task.assignees.length, locale) })}`}
                                </p>
                            )}
                            {task.my_part === 'done' && task.status === 'open' && <p className="mt-1 text-xs text-green-700">{t('tasks.my_part_done')}</p>}
                            {(task.can_complete && task.my_part !== 'done') || task.can_delete || (task.action_url && task.status === 'open') ? (
                                <div className="mt-2 flex items-center gap-3">
                                    {task.action_url && task.status === 'open' && (
                                        <a href={task.action_url} className="rounded bg-green-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-green-800">
                                            {task.kind === 'treatment' ? t('tasks.record_treatment') : task.kind === 'sampling' ? t('tasks.record_sample') : t('tasks.open_case')}
                                        </a>
                                    )}
                                    {task.can_complete && task.my_part !== 'done' && task.kind !== 'treatment' && !(task.kind === 'sampling' && task.action_url) && (
                                        <button
                                            type="button"
                                            disabled={busyId === task.id}
                                            onClick={() => onComplete(task)}
                                            className="rounded bg-green-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-green-800 disabled:opacity-50"
                                        >
                                            {task.kind === 'fertilizer' ? t('tasks.record_fertilizer') : task.kind === 'irrigation' ? t('tasks.record_watering') : t('tasks.mark_done')}
                                        </button>
                                    )}
                                    {task.can_delete && (
                                        <button
                                            type="button"
                                            disabled={busyId === task.id}
                                            onClick={() => setConfirmId(task.id)}
                                            className="text-xs text-red-700 hover:underline disabled:opacity-50"
                                        >
                                            {t('tasks.delete')}
                                        </button>
                                    )}
                                </div>
                            ) : null}
                            {confirmId === task.id && (
                                <div className="mt-2 rounded border border-red-200 bg-red-50 p-2 text-xs text-red-800">
                                    <p>{t('tasks.confirm_delete')}</p>
                                    <div className="mt-1.5 flex gap-3">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setConfirmId(null);
                                                onDelete(task);
                                            }}
                                            className="font-medium hover:underline"
                                        >
                                            {t('tasks.delete')}
                                        </button>
                                        <button type="button" onClick={() => setConfirmId(null)} className="hover:underline">
                                            {t('tasks.cancel')}
                                        </button>
                                    </div>
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
