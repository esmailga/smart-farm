import { usePage } from '@inertiajs/react';
import type { CSSProperties, PropsWithChildren, ReactNode } from 'react';
import { formatDate, formatNumber } from '../lib/format';
import { useTranslation } from '../lib/i18n';
import type { SharedProps } from '../types';
import type { MapTask } from '../types/farm';

/** Each kind of task takes the colour of the area it belongs to, as in the panels. */
const AREAS: Record<string, string> = {
    general: 'tasks',
    fertilizer: 'fertilizer',
    maintenance: 'equipment',
    treatment: 'health',
    follow_up: 'health',
    irrigation: 'water',
    sampling: 'soil',
    harvest: 'harvest',
    desuckering: 'crops',
};

/** Area colour key for a task kind, shared by task cards and category subheadings. */
export function taskArea(kind: string): string {
    return AREAS[kind] ?? 'tasks';
}

/** One task: what, where, when and who. Its buttons are passed in, as they differ by page. */
export default function TaskCard({ task, place, showKind = true, children }: PropsWithChildren<{ task: MapTask; place: ReactNode; showKind?: boolean }>) {
    const { areaColors } = usePage<SharedProps>().props;
    const { t, locale } = useTranslation();
    const done = task.status !== 'open' || task.my_part === 'done';
    const finished = task.assignees.filter((a) => a.done).length;

    return (
        <li
            style={{ '--area': areaColors[taskArea(task.kind)] } as CSSProperties}
            className={`rounded-lg border border-s-4 px-3 py-2.5 text-sm ${done ? 'border-stone-200 bg-stone-50 text-stone-500' : 'border-stone-200 border-s-(--area) bg-white'}`}
        >
            <div className="flex items-start justify-between gap-2">
                <p className={`font-semibold leading-snug ${done ? 'line-through' : ''}`}><bdi>{task.title}</bdi></p>
                {showKind && <span className="sf-chip shrink-0 rounded-full px-2 py-0.5 text-xs font-medium">{task.kind_label}</span>}
            </div>
            <div className="mt-0.5 flex flex-wrap items-center gap-x-3 text-sm text-stone-600">
                {place}
                {task.due_on && (
                    <span className={task.overdue ? 'font-medium text-red-700' : ''}>
                        {task.overdue ? `${t('tasks.overdue')} · ` : ''}
                        {t('tasks.due_on', { date: formatDate(task.due_on, locale) })}
                    </span>
                )}
            </div>
            {task.no_entry && <p className="mt-1 rounded bg-amber-50 px-2 py-1 text-sm font-medium text-amber-800">⚠ {task.no_entry}</p>}
            {task.description && <p className="mt-1 whitespace-pre-line text-sm text-stone-600">{task.description}</p>}
            {task.assignees.length > 0 && (
                <p className="mt-1 text-xs text-stone-500">
                    <bdi>{task.assignees.map((a) => `${a.done ? '✓ ' : ''}${a.name ?? ''}`).join(locale === 'ar' ? '، ' : ', ')}</bdi>
                    {task.assignees.length > 1 && ` · ${t('tasks.progress', { done: formatNumber(finished, locale), total: formatNumber(task.assignees.length, locale) })}`}
                </p>
            )}
            {task.my_part === 'done' && task.status === 'open' && <p className="mt-1 text-xs text-green-700">{t('tasks.my_part_done')}</p>}
            {children}
        </li>
    );
}

/** What the button says for a task done on its own page. */
export function taskPageLabel(task: MapTask, t: (key: string) => string): string {
    return task.kind === 'treatment' ? t('tasks.record_treatment') : task.kind === 'sampling' ? t('tasks.record_sample') : t('tasks.open_case');
}

/** Whether ticking the task off is enough, rather than recording something on its own page. */
export function canFinishHere(task: MapTask): boolean {
    return task.can_complete && task.my_part !== 'done' && task.kind !== 'treatment' && !(task.kind === 'sampling' && task.action_url !== null);
}
