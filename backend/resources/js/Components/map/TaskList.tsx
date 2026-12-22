import { useState } from 'react';
import { useTranslation } from '../../lib/i18n';
import type { MapTask } from '../../types/farm';
import TaskCard, { canFinishHere, taskPageLabel } from '../TaskCard';
import { Button, buttonClass } from '../ui';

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
    const { t } = useTranslation();
    const [confirmId, setConfirmId] = useState<string | null>(null);

    return (
        <section className="border-b border-stone-200 px-4 py-3">
            <div className="mb-2 flex items-center justify-between">
                <h2 className="text-sm font-semibold">{t('tasks.title')}</h2>
                {onAdd && <Button onClick={onAdd}>{t('tasks.add')}</Button>}
            </div>
            {tasks.length === 0 && <p className="text-sm text-stone-500">{t('tasks.empty')}</p>}
            <ul className="space-y-2">
                {tasks.map((task) => {
                    const hasPage = task.action_url !== null && task.status === 'open';
                    return (
                        <TaskCard
                            key={task.id}
                            task={task}
                            place={
                                task.land_unit_id ? (
                                    <button type="button" onClick={() => onShowSection(task.land_unit_id!)} className="sf-link">
                                        {task.land_unit}
                                    </button>
                                ) : (
                                    <span>{t('tasks.whole_farm')}</span>
                                )
                            }
                        >
                            {(canFinishHere(task) || task.can_delete || hasPage) && (
                                <div className="mt-2 flex flex-wrap items-center gap-2">
                                    {hasPage && (
                                        <a href={task.action_url!} className={buttonClass('primary')}>
                                            {taskPageLabel(task, t)}
                                        </a>
                                    )}
                                    {canFinishHere(task) && (
                                        <Button variant="primary" disabled={busyId === task.id} onClick={() => onComplete(task)}>
                                            {task.kind === 'fertilizer' ? t('tasks.record_fertilizer') : task.kind === 'irrigation' ? t('tasks.record_watering') : t('tasks.mark_done')}
                                        </Button>
                                    )}
                                    {task.can_delete && (
                                        <Button variant="danger-ghost" disabled={busyId === task.id} onClick={() => setConfirmId(task.id)}>
                                            {t('tasks.delete')}
                                        </Button>
                                    )}
                                </div>
                            )}
                            {confirmId === task.id && (
                                <div className="mt-2 rounded border border-red-200 bg-red-50 p-2 text-sm text-red-800">
                                    <p>{t('tasks.confirm_delete')}</p>
                                    <div className="mt-1.5 flex gap-2">
                                        <Button
                                            variant="danger"
                                            onClick={() => {
                                                setConfirmId(null);
                                                onDelete(task);
                                            }}
                                        >
                                            {t('tasks.delete')}
                                        </Button>
                                        <Button onClick={() => setConfirmId(null)}>{t('tasks.cancel')}</Button>
                                    </div>
                                </div>
                            )}
                        </TaskCard>
                    );
                })}
            </ul>
        </section>
    );
}
